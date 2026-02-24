<?php

namespace App\Services;

use App\Models\JournalFile;
use App\Support\JournalDefaults;
use App\Support\JournalNormaliser;
use App\Support\JournalTextTransformer;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class JournalService
{
    private const TRANSACTIONS_PER_PAGE = 25;

    public function __construct(private readonly HledgerService $hledger) {}

    /**
     * Decrypt and return the plaintext content of a journal file.
     */
    public function read(JournalFile $journalFile): string
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        if (! Storage::exists($journalFile->encrypted_path)) {
            return '';
        }

        return Crypt::decryptString(Storage::get($journalFile->encrypted_path));
    }

    /**
     * Validate plaintext with hledger, then encrypt and atomically commit.
     *
     * When $baseHash is provided (editor save), the current journal hash is
     * checked inside the lock. If it doesn't match, a conflict result is
     * returned without writing. Other callers (import, replace, account ops)
     * pass null and skip the check.
     *
     * @return array{ok: bool, exitCode?: int, stderr?: string, conflict?: bool, contentHash?: string}
     */
    public function write(JournalFile $journalFile, string $plainText, ?string $baseHash = null): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $plainText, $baseHash) {
            if ($baseHash !== null) {
                $journalFile->refresh();
                $currentHash = $journalFile->content_hash;

                if ($currentHash === null) {
                    $currentHash = hash('sha256', $this->read($journalFile));
                }

                if ($baseHash !== $currentHash) {
                    return [
                        'ok' => false,
                        'conflict' => true,
                        'message' => 'Journal changed in another session.',
                        'latestHash' => $currentHash,
                    ];
                }
            }

            return $this->commitWrite($journalFile, $plainText);
        });
    }

    /**
     * Acquire the per-journal exclusive flock, run a callback, release.
     */
    private function withJournalLock(JournalFile $journalFile, callable $callback): mixed
    {
        $lockPath = config('app.lock_path', storage_path('app/locks')).'/'.$journalFile->id.'.lock';

        $lockHandle = fopen($lockPath, 'c');
        if ($lockHandle === false) {
            throw new RuntimeException('Could not open lock file: '.$lockPath);
        }

        if (! flock($lockHandle, LOCK_EX)) {
            fclose($lockHandle);
            throw new RuntimeException('Could not acquire lock: '.$lockPath);
        }

        try {
            return $callback();
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Inner write: validate, encrypt, and atomically replace. Caller must hold the lock.
     */
    private function commitWrite(JournalFile $journalFile, string $plainText): array
    {
        $plainText = self::normalizePlaintext($plainText);

        $tmpRelPath = 'tmp/'.Str::uuid().'.journal';
        $tmpAbsPath = Storage::path($tmpRelPath);
        $encTmpRelPath = null;

        try {
            file_put_contents($tmpAbsPath, $plainText);
            chmod($tmpAbsPath, 0600);

            $result = $this->hledger->validate($tmpAbsPath);

            if (! $result['ok']) {
                return $result;
            }

            $encryptedContent = Crypt::encryptString($plainText);
            $encTmpRelPath = 'tmp/'.Str::uuid().'.enc';
            Storage::put($encTmpRelPath, $encryptedContent);

            $encTmpAbsPath = Storage::path($encTmpRelPath);
            chmod($encTmpAbsPath, 0600);

            $targetDir = dirname(Storage::path($journalFile->encrypted_path));
            if (! is_dir($targetDir)) {
                mkdir($targetDir, 0700, true);
            }

            // Belt-and-suspenders: guarantee 0600 immediately before the
            // atomic rename so the final .journal.enc inherits it.
            chmod($encTmpAbsPath, 0600);
            rename($encTmpAbsPath, Storage::path($journalFile->encrypted_path));
            $encTmpRelPath = null;

            $newHash = hash('sha256', $plainText);
            $journalFile->update([
                'content_hash' => $newHash,
                'last_validated_at' => now(),
                'last_validation_exit_code' => 0,
            ]);

            return array_merge($result, ['contentHash' => $newHash]);
        } finally {
            if (file_exists($tmpAbsPath)) {
                unlink($tmpAbsPath);
            }
            if ($encTmpRelPath !== null && Storage::exists($encTmpRelPath)) {
                Storage::delete($encTmpRelPath);
            }
        }
    }

    /**
     * Delete the encrypted journal file and its metadata record.
     */
    public function delete(JournalFile $journalFile): void
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        $this->withJournalLock($journalFile, function () use ($journalFile) {
            if (Storage::exists($journalFile->encrypted_path)) {
                Storage::delete($journalFile->encrypted_path);
            }

            $journalFile->delete();

            return [];
        });

        $lockPath = config('app.lock_path', storage_path('app/locks')).'/'.$journalFile->id.'.lock';
        if (file_exists($lockPath)) {
            @unlink($lockPath);
        }
    }

    /**
     * Retrieve hledger balances as a normalized result.
     *
     * @return array{ok: bool, balances: list<array{account: string, amount: string}>, stderr: string}
     */
    public function getBalances(JournalFile $journalFile): array
    {
        return $this->withTempPlaintext($journalFile, function (string $tmpPath) {
            return $this->hledger->getBalances($tmpPath);
        }) ?? ['ok' => true, 'balances' => [], 'stderr' => ''];
    }

    /**
     * Balance Sheet with Equity (Assets, Liabilities, Equity).
     *
     * Runs both balancesheetequity and incomestatement against the same
     * temp file. If net income is non-zero, a synthetic "Retained Earnings"
     * row is injected into the Equity section so the balance sheet balances.
     *
     * @param  string|null  $asOf  Inclusive "as of" date (YYYY-MM-DD). Converted to exclusive --end here.
     * @return array{ok: bool, sections: list<array>, netTotal: string, netTotalLabel: string, netTotalValue: float, netTotalCommodity: string, stderr: string}
     */
    public function getBalanceSheet(JournalFile $journalFile, ?string $asOf = null): array
    {
        $endExclusive = $asOf !== null
            ? Carbon::createFromFormat('Y-m-d', $asOf)->addDay()->format('Y-m-d')
            : null;

        $result = $this->withTempPlaintext($journalFile, function (string $tmpPath) use ($endExclusive) {
            $bs = $this->hledger->getBalanceSheet($tmpPath, end: $endExclusive);

            if (! $bs['ok']) {
                return $bs;
            }

            $pl = $this->hledger->getProfitAndLoss($tmpPath, end: $endExclusive);

            if (! $pl['ok'] || abs($pl['netTotalValue']) < 0.005) {
                return $bs;
            }

            return $this->injectRetainedEarnings($bs, $pl);
        });

        return $result ?? $this->hledger->emptyReport();
    }

    /**
     * Append a synthetic "Retained Earnings" row to the Equity section
     * using the net income from the income statement.
     */
    private function injectRetainedEarnings(array $bs, array $pl): array
    {
        $netValue = $pl['netTotalValue'];
        $commodity = $pl['netTotalCommodity'];
        $side = $pl['netTotalSide'] ?? 'R';
        $spaced = $pl['netTotalSpaced'] ?? true;
        $decimals = $pl['netTotalDecimals'] ?? 2;

        $amountString = $this->hledger->formatScalarAmount($netValue, $commodity, $side, $spaced, $decimals);

        foreach ($bs['sections'] as &$section) {
            if ($section['title'] !== 'Equity') {
                continue;
            }

            $section['rows'][] = [
                'account' => 'equity:retained-earnings',
                'amount' => $amountString,
                'amountValue' => $netValue,
                'commodity' => $commodity,
                'depth' => 1,
            ];

            $section['totalValue'] += $netValue;
            $section['total'] = $this->hledger->formatScalarAmount(
                $section['totalValue'],
                $section['totalCommodity'],
                $section['totalSide'] ?? $side,
                $section['totalSpaced'] ?? $spaced,
                $section['totalDecimals'] ?? $decimals,
            );

            break;
        }
        unset($section);

        return $bs;
    }

    /**
     * Income Statement (Income, Expenses).
     *
     * @param  string|null  $from  Inclusive begin date (YYYY-MM-DD). Passed as literal --begin.
     * @param  string|null  $to  Inclusive end date (YYYY-MM-DD). Converted to exclusive --end here.
     * @return array{ok: bool, sections: list<array>, netTotal: string, netTotalLabel: string, netTotalValue: float, netTotalCommodity: string, stderr: string}
     */
    public function getProfitAndLoss(JournalFile $journalFile, ?string $from = null, ?string $to = null): array
    {
        $endExclusive = $to !== null
            ? Carbon::createFromFormat('Y-m-d', $to)->addDay()->format('Y-m-d')
            : null;

        return $this->withTempPlaintext($journalFile, function (string $tmpPath) use ($from, $endExclusive) {
            return $this->hledger->getProfitAndLoss($tmpPath, begin: $from, end: $endExclusive);
        }) ?? $this->hledger->emptyReport();
    }

    /**
     * Flat list of all accounts known to hledger (directives + postings).
     *
     * @return array{ok: bool, accounts: list<string>, stderr: string}
     */
    public function getAccounts(JournalFile $journalFile): array
    {
        return $this->withTempPlaintext($journalFile, function (string $tmpPath) {
            return $this->hledger->getAccounts($tmpPath);
        }) ?? ['ok' => true, 'accounts' => [], 'stderr' => ''];
    }

    /**
     * Rename the leaf segment of an account (and all its children) across the journal.
     *
     * Runs the entire read → collision-check → transform → hledger check → commit
     * inside a single per-journal flock.
     *
     * @return array{ok: bool, directivesChanged?: int, postingsChanged?: int, stderr?: string}
     */
    public function renameAccount(JournalFile $journalFile, string $old, string $newLeaf): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        $newName = JournalTextTransformer::computeRenamedFull($old, $newLeaf);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $old, $newName) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return ['ok' => false, 'stderr' => 'Journal is empty.'];
            }

            $collision = $this->detectCollision($plainText, $old, $newName);
            if ($collision !== null) {
                return ['ok' => false, 'stderr' => "Account '{$collision}' already exists."];
            }

            $transform = JournalTextTransformer::renameAccountLeafSubtree($plainText, $old, $newName);

            if ($transform['directivesChanged'] === 0 && $transform['postingsChanged'] === 0) {
                return ['ok' => false, 'stderr' => 'No occurrences found for account: '.$old];
            }

            $result = $this->commitWrite($journalFile, $transform['text']);

            if (! $result['ok']) {
                return ['ok' => false, 'stderr' => $result['stderr']];
            }

            return [
                'ok' => true,
                'directivesChanged' => $transform['directivesChanged'],
                'postingsChanged' => $transform['postingsChanged'],
            ];
        });
    }

    /**
     * Dry-run a rename: return counts of directives/postings that would change.
     *
     * @return array{ok: bool, directivesChanged: int, postingsChanged: int, collision?: string}
     */
    public function previewRenameAccount(JournalFile $journalFile, string $old, string $newLeaf): array
    {
        $plainText = $this->read($journalFile);

        if ($plainText === '') {
            return ['ok' => true, 'directivesChanged' => 0, 'postingsChanged' => 0];
        }

        $newName = JournalTextTransformer::computeRenamedFull($old, $newLeaf);
        $collision = $this->detectCollision($plainText, $old, $newName);

        if ($collision !== null) {
            return ['ok' => false, 'collision' => $collision, 'directivesChanged' => 0, 'postingsChanged' => 0];
        }

        $transform = JournalTextTransformer::renameAccountLeafSubtree($plainText, $old, $newName);

        return [
            'ok' => true,
            'directivesChanged' => $transform['directivesChanged'],
            'postingsChanged' => $transform['postingsChanged'],
        ];
    }

    /**
     * Check whether renaming would collide with an existing account.
     * Returns the colliding account name, or null if safe.
     */
    private function detectCollision(string $plainText, string $old, string $newName): ?string
    {
        $existing = $this->withTempFileFromString($plainText, function (string $tmpPath) {
            return $this->hledger->getAccounts($tmpPath);
        });

        if (! $existing['ok']) {
            return null;
        }

        $oldColon = $old.':';

        $oldSet = [];
        foreach ($existing['accounts'] as $acct) {
            if ($acct === $old || str_starts_with($acct, $oldColon)) {
                $oldSet[] = $acct;
            }
        }

        $newNames = [];
        foreach ($oldSet as $acct) {
            $newNames[] = ($acct === $old)
                ? $newName
                : $newName.substr($acct, strlen($old));
        }

        $unchanged = array_diff($existing['accounts'], $oldSet);

        foreach ($newNames as $nn) {
            if (in_array($nn, $unchanged, true)) {
                return $nn;
            }
        }

        return null;
    }

    /**
     * List transactions using hledger print, with optional date/text filters.
     *
     * @return array{ok: bool, transactions: list<array>, stderr: string}
     */
    public function listTransactions(
        JournalFile $journalFile,
        ?string $from = null,
        ?string $to = null,
        ?string $q = null,
        string $accountType = 'all',
        int $page = 1,
        int $perPage = self::TRANSACTIONS_PER_PAGE,
        ?string $path = null,
        array $query = [],
    ): array {
        $this->assertPathSafe($journalFile->encrypted_path);

        $begin = $from;
        $end = null;

        if ($to !== null) {
            $parsed = Carbon::createFromFormat('Y-m-d', $to);
            $end = $parsed ? $parsed->addDay()->format('Y-m-d') : null;
        }

        $result = $this->withTempPlaintext($journalFile, function (string $tmpPath) use ($begin, $end, $q) {
            return $this->hledger->getTransactions($tmpPath, $begin, $end, $q);
        });

        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $base = $result ?? ['ok' => true, 'transactions' => [], 'stderr' => ''];
        $transactions = is_array($base['transactions'] ?? null) ? array_values($base['transactions']) : [];
        $transactions = $this->filterTransactionsByAccountType($transactions, $accountType);

        $decorated = [];
        foreach ($transactions as $index => $transaction) {
            if (! is_array($transaction)) {
                continue;
            }
            $decorated[] = [
                'transaction' => $transaction,
                'date' => (string) ($transaction['date'] ?? ''),
                'stableKey' => $this->stableTransactionFingerprint($transaction),
                'index' => $index,
            ];
        }

        usort($decorated, function (array $a, array $b): int {
            $dateCompare = strcmp($b['date'], $a['date']);
            if ($dateCompare !== 0) {
                return $dateCompare;
            }

            $keyCompare = strcmp($a['stableKey'], $b['stableKey']);
            if ($keyCompare !== 0) {
                return $keyCompare;
            }

            return $a['index'] <=> $b['index'];
        });

        $sortedTransactions = array_map(fn (array $row) => $row['transaction'], $decorated);
        $total = count($sortedTransactions);
        $offset = ($page - 1) * $perPage;
        $items = array_slice($sortedTransactions, $offset, $perPage);

        $paginator = new LengthAwarePaginator($items, $total, $perPage, $page);
        if ($path !== null && $path !== '') {
            $paginator->withPath($path);
        }
        $paginator->appends($query);

        return [
            'ok' => $base['ok'] ?? true,
            'transactions' => $paginator,
            'stderr' => $base['stderr'] ?? '',
        ];
    }

    private function filterTransactionsByAccountType(array $transactions, string $accountType): array
    {
        if ($accountType === 'all') {
            return $transactions;
        }

        return array_values(array_filter($transactions, function ($transaction) use ($accountType): bool {
            if (! is_array($transaction)) {
                return false;
            }

            foreach (($transaction['postings'] ?? []) as $posting) {
                if (! is_array($posting)) {
                    continue;
                }

                $account = strtolower(trim((string) ($posting['account'] ?? '')));
                $prefix = explode(':', $account)[0] ?? '';
                if ($prefix === $accountType) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function stableTransactionFingerprint(array $transaction): string
    {
        $postings = [];
        foreach (($transaction['postings'] ?? []) as $posting) {
            if (! is_array($posting)) {
                continue;
            }

            $amountValue = $posting['amountValue'] ?? null;
            $amount = is_numeric($amountValue)
                ? number_format((float) $amountValue, 8, '.', '')
                : trim((string) ($posting['amount'] ?? ''));

            $postings[] = [
                'account' => strtolower(trim((string) ($posting['account'] ?? ''))),
                'amount' => $amount,
            ];
        }

        usort($postings, function (array $a, array $b): int {
            $accountCompare = strcmp($a['account'], $b['account']);
            if ($accountCompare !== 0) {
                return $accountCompare;
            }

            return strcmp($a['amount'], $b['amount']);
        });

        $payload = implode('|', [
            trim((string) ($transaction['date'] ?? '')),
            trim((string) ($transaction['description'] ?? '')),
            json_encode($postings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);

        return sha1($payload);
    }

    /**
     * Append a transaction to the journal.
     *
     * Runs under the per-journal lock. Seeds empty journals with defaults.
     * Validates that all posting accounts exist. Lets hledger enforce balance.
     *
     * @param  array{date: string, description: ?string, postings: list<array{account: string, amount: float|string}>}  $tx
     * @return array{ok: bool, contentHash?: string, txId?: string, stderr?: string}
     */
    public function appendTransaction(JournalFile $journalFile, array $tx): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $tx) {
            $txId = $tx['txId'] ?? (string) Str::uuid();

            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                $plainText = JournalDefaults::content($journalFile->name);
            }

            $style = JournalTextTransformer::parseDDirective($plainText);

            $existing = $this->withTempFileFromString($plainText, function (string $tmpPath) {
                return $this->hledger->getAccounts($tmpPath);
            });

            if ($existing['ok']) {
                foreach ($tx['postings'] as $posting) {
                    if (! in_array($posting['account'], $existing['accounts'], true)) {
                        return ['ok' => false, 'stderr' => 'Unknown account: '.$posting['account']];
                    }
                }
            }

            $block = JournalTextTransformer::renderTransaction(
                $tx,
                $style['commodity'],
                $style['side'],
                $style['spaced'],
                $txId,
            );

            $modified = rtrim($plainText)."\n\n".$block."\n";

            $result = $this->commitWrite($journalFile, $modified);

            return $result['ok'] ? array_merge($result, ['txId' => $txId]) : $result;
        });
    }

    /**
     * Remove a transaction block by its tx-id comment line.
     *
     * @return array{ok: bool, deleted?: bool, contentHash?: string, stderr?: string}
     */
    public function deleteTransaction(JournalFile $journalFile, string $txId): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $txId) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return ['ok' => false, 'stderr' => 'Journal is empty.'];
            }

            $result = JournalTextTransformer::removeTransactionByTxId($plainText, $txId);

            if (! $result['deleted']) {
                return ['ok' => false, 'stderr' => 'Transaction not found (tx-id missing). If this is an old transaction, run Tools → Backfill tx-id first.'];
            }

            $writeResult = $this->commitWrite($journalFile, $result['text']);

            if (! $writeResult['ok']) {
                return ['ok' => false, 'stderr' => $writeResult['stderr']];
            }

            return ['ok' => true, 'deleted' => true, 'contentHash' => $writeResult['contentHash'] ?? null];
        });
    }

    /**
     * Replace a transaction block by tx-id with a newly rendered block.
     *
     * @return array{ok: bool, contentHash?: string, stderr?: string}
     */
    public function updateTransaction(JournalFile $journalFile, string $txId, array $tx): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $txId, $tx) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return ['ok' => false, 'stderr' => 'Journal is empty.'];
            }

            $existing = $this->withTempFileFromString($plainText, function (string $tmpPath) {
                return $this->hledger->getAccounts($tmpPath);
            });

            if ($existing['ok']) {
                foreach ($tx['postings'] as $posting) {
                    if (! in_array($posting['account'], $existing['accounts'], true)) {
                        return ['ok' => false, 'stderr' => 'Unknown account: '.$posting['account']];
                    }
                }
            }

            $style = JournalTextTransformer::parseDDirective($plainText);

            $newBlock = JournalTextTransformer::renderTransaction(
                $tx,
                $style['commodity'],
                $style['side'],
                $style['spaced'],
                $txId,
            );

            $result = JournalTextTransformer::replaceTransactionByTxId($plainText, $txId, $newBlock);

            if (! $result['replaced']) {
                return ['ok' => false, 'stderr' => 'Transaction not found (tx-id missing). If this is an old transaction, run Tools → Backfill tx-id first.'];
            }

            $writeResult = $this->commitWrite($journalFile, $result['text']);

            if (! $writeResult['ok']) {
                return ['ok' => false, 'stderr' => $writeResult['stderr']];
            }

            return ['ok' => true, 'contentHash' => $writeResult['contentHash'] ?? null];
        });
    }

    /**
     * Insert an `account` directive into the journal if the account doesn't already exist.
     *
     * The entire read → duplicate-check → modify → write sequence runs under a
     * single per-journal flock so concurrent calls cannot lose updates.
     *
     * @return array{ok: bool, account?: string, message?: string, stderr?: string}
     */
    public function addAccountDirective(JournalFile $journalFile, string $fullName): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $fullName) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return ['ok' => false, 'stderr' => 'Journal is empty.'];
            }

            $existing = $this->withTempFileFromString($plainText, function (string $tmpPath) {
                return $this->hledger->getAccounts($tmpPath);
            });

            if ($existing['ok'] && in_array($fullName, $existing['accounts'], true)) {
                return ['ok' => true, 'account' => $fullName, 'message' => 'Already exists'];
            }

            $modified = JournalTextTransformer::insertAccountLine($plainText, $fullName);
            $result = $this->commitWrite($journalFile, $modified);

            if (! $result['ok']) {
                return ['ok' => false, 'stderr' => $result['stderr']];
            }

            return ['ok' => true, 'account' => $fullName];
        });
    }

    /**
     * Preview which transactions are missing tx-id comments.
     *
     * @return array{ok: bool, missingCount: int, preview: list<array{date: string, description: string}>, stderr?: string}
     */
    public function previewBackfillTxId(JournalFile $journalFile, int $limit = 10): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $limit) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return ['ok' => true, 'missingCount' => 0, 'preview' => []];
            }

            $result = $this->withTempFileFromString($plainText, function (string $tmpPath) {
                return $this->hledger->getTransactions($tmpPath);
            });

            if (! $result['ok']) {
                return ['ok' => false, 'missingCount' => 0, 'preview' => [], 'stderr' => $result['stderr']];
            }

            $missing = array_filter($result['transactions'], fn ($t) => $t['synthetic'] === true);
            $missing = array_values($missing);

            $preview = array_map(
                fn ($t) => ['date' => $t['date'], 'description' => $t['description']],
                array_slice($missing, 0, $limit),
            );

            return ['ok' => true, 'missingCount' => count($missing), 'preview' => $preview];
        });
    }

    /**
     * Insert tx-id comment lines into transaction blocks that lack them.
     *
     * @return array{ok: bool, changedCount: int, skipped: int, contentHash?: string, stderr?: string}
     */
    public function applyBackfillTxId(JournalFile $journalFile): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return ['ok' => true, 'changedCount' => 0, 'skipped' => 0];
            }

            $result = $this->withTempFileFromString($plainText, function (string $tmpPath) {
                return $this->hledger->getTransactions($tmpPath);
            });

            if (! $result['ok']) {
                return ['ok' => false, 'changedCount' => 0, 'skipped' => 0, 'stderr' => $result['stderr']];
            }

            $missing = array_values(array_filter(
                $result['transactions'],
                fn ($t) => $t['synthetic'] === true,
            ));

            if ($missing === []) {
                return ['ok' => true, 'changedCount' => 0, 'skipped' => 0, 'contentHash' => $journalFile->content_hash];
            }

            $entries = array_map(fn ($t) => [
                'date' => $t['date'],
                'description' => $t['description'],
                'txId' => (string) Str::uuid(),
            ], $missing);

            $patch = JournalTextTransformer::backfillTxIds($plainText, $entries);

            if ($patch['changed'] === 0) {
                return ['ok' => true, 'changedCount' => 0, 'skipped' => $patch['skipped'], 'contentHash' => $journalFile->content_hash];
            }

            $writeResult = $this->commitWrite($journalFile, $patch['text']);

            if (! $writeResult['ok']) {
                return ['ok' => false, 'changedCount' => 0, 'skipped' => 0, 'stderr' => $writeResult['stderr']];
            }

            return [
                'ok' => true,
                'changedCount' => $patch['changed'],
                'skipped' => $patch['skipped'],
                'contentHash' => $writeResult['contentHash'] ?? null,
            ];
        });
    }

    /**
     * Canonicalize account names in directives and posting account tokens.
     *
     * @return array{ok: bool, summary: array, contentHash?: string, stderr?: string}
     */
    public function normaliseJournalAccounts(JournalFile $journalFile): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        return $this->withJournalLock($journalFile, function () use ($journalFile) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return [
                    'ok' => true,
                    'summary' => [
                        'changed' => false,
                        'replacements' => 0,
                        'directivesChanged' => 0,
                        'postingsChanged' => 0,
                        'renames' => [],
                        'collisions' => [],
                        'skipped' => [],
                    ],
                    'contentHash' => $journalFile->content_hash,
                ];
            }

            $normalised = JournalNormaliser::normalise($plainText);
            $summary = $normalised['summary'];

            if (! ($summary['changed'] ?? false)) {
                return [
                    'ok' => true,
                    'summary' => $summary,
                    'contentHash' => $journalFile->content_hash,
                ];
            }

            $writeResult = $this->commitWrite($journalFile, $normalised['text']);
            if (! $writeResult['ok']) {
                return ['ok' => false, 'summary' => $summary, 'stderr' => $writeResult['stderr'] ?? 'Normalize failed.'];
            }

            return [
                'ok' => true,
                'summary' => $summary,
                'contentHash' => $writeResult['contentHash'] ?? null,
            ];
        });
    }

    /**
     * Decrypt journal to a temp file, run a callback, clean up.
     * Returns null if the journal is empty (no temp file created).
     */
    private function withTempPlaintext(JournalFile $journalFile, callable $callback): ?array
    {
        $plainText = $this->read($journalFile);

        if ($plainText === '') {
            return null;
        }

        return $this->withTempFileFromString($plainText, $callback);
    }

    /**
     * Write a string to a temp file (0600), run a callback with the path, clean up.
     */
    private function withTempFileFromString(string $text, callable $callback): mixed
    {
        $tmpPath = Storage::path('tmp/'.Str::uuid().'.journal');

        try {
            file_put_contents($tmpPath, $text);
            chmod($tmpPath, 0600);

            return $callback($tmpPath);
        } finally {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    /**
     * Guard against path traversal or unexpected storage locations.
     *
     * String-level checks reject obvious attacks before touching the filesystem.
     * The realpath containment check catches anything that resolves outside the
     * journals directory (symlinks, creative encoding, etc.).
     */
    private function assertPathSafe(string $path): void
    {
        if (
            ! str_starts_with($path, 'journals/')
            || str_contains($path, '..')
            || str_contains($path, '\\')
            || str_contains($path, '%2e')
            || str_contains($path, '%2E')
        ) {
            throw new RuntimeException('Invalid journal path: '.$path);
        }

        $base = realpath(Storage::path('journals'));

        // For files that may not exist yet, resolve the parent directory
        // and append the basename to construct the expected absolute path.
        $fullAbs = Storage::path($path);
        $dir = realpath(dirname($fullAbs));
        if ($dir === false) {
            // Parent directory doesn't exist yet — will be created by write().
            // Fall back to the string-level checks above which already passed.
            return;
        }

        $resolved = $dir.DIRECTORY_SEPARATOR.basename($fullAbs);

        if ($base === false || ! str_starts_with($resolved, $base.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Journal path escapes storage: '.$path);
        }
    }

    /**
     * Strip UTF-8 BOM and normalize line endings to LF.
     *
     * Applied in commitWrite() so all write paths (editor save, import,
     * replace, account ops) produce consistent content and hashes.
     */
    public static function normalizePlaintext(string $text): string
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        $text = str_replace("\r\n", "\n", $text);

        return str_replace("\r", "\n", $text);
    }
}
