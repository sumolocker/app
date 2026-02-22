<?php

namespace App\Services;

use App\Models\JournalFile;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class JournalService
{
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
    private function withJournalLock(JournalFile $journalFile, callable $callback): array
    {
        $lockPath = storage_path('app/locks/'.$journalFile->id.'.lock');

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

            $targetDir = dirname(Storage::path($journalFile->encrypted_path));
            if (! is_dir($targetDir)) {
                mkdir($targetDir, 0700, true);
            }

            rename(Storage::path($encTmpRelPath), Storage::path($journalFile->encrypted_path));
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

        if (Storage::exists($journalFile->encrypted_path)) {
            Storage::delete($journalFile->encrypted_path);
        }

        $lockPath = storage_path('app/locks/'.$journalFile->id.'.lock');
        if (file_exists($lockPath)) {
            unlink($lockPath);
        }

        $journalFile->delete();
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
        $amountString = number_format($netValue, 2, '.', '').($commodity ? ' '.$commodity : '');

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
            $section['total'] = number_format($section['totalValue'], 2, '.', '')
                .($section['totalCommodity'] ? ' '.$section['totalCommodity'] : '');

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

        $newName = self::computeRenamedFull($old, $newLeaf);

        return $this->withJournalLock($journalFile, function () use ($journalFile, $old, $newName) {
            $plainText = $this->read($journalFile);

            if ($plainText === '') {
                return ['ok' => false, 'stderr' => 'Journal is empty.'];
            }

            $collision = $this->detectCollision($plainText, $old, $newName);
            if ($collision !== null) {
                return ['ok' => false, 'stderr' => "Account '{$collision}' already exists."];
            }

            $transform = $this->renameAccountLeafSubtree($plainText, $old, $newName);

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

        $newName = self::computeRenamedFull($old, $newLeaf);
        $collision = $this->detectCollision($plainText, $old, $newName);

        if ($collision !== null) {
            return ['ok' => false, 'collision' => $collision, 'directivesChanged' => 0, 'postingsChanged' => 0];
        }

        $transform = $this->renameAccountLeafSubtree($plainText, $old, $newName);

        return [
            'ok' => true,
            'directivesChanged' => $transform['directivesChanged'],
            'postingsChanged' => $transform['postingsChanged'],
        ];
    }

    /**
     * Replace the last segment of a full account name with a new leaf.
     */
    private static function computeRenamedFull(string $old, string $newLeaf): string
    {
        $segments = explode(':', $old);
        $segments[count($segments) - 1] = $newLeaf;

        return implode(':', $segments);
    }

    /**
     * Check whether renaming would collide with an existing account.
     * Returns the colliding account name, or null if safe.
     */
    private function detectCollision(string $plainText, string $old, string $newName): ?string
    {
        $tmpPath = Storage::path('tmp/'.Str::uuid().'.journal');

        try {
            file_put_contents($tmpPath, $plainText);
            chmod($tmpPath, 0600);
            $existing = $this->hledger->getAccounts($tmpPath);
        } finally {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
        }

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
     * Pure text transform: rename an account and its subtree in journal text.
     *
     * Replaces account names in `account` directives and posting lines only.
     * Does not touch comments, descriptions, or amount fields.
     *
     * @return array{text: string, directivesChanged: int, postingsChanged: int}
     */
    private function renameAccountLeafSubtree(string $text, string $old, string $newName): array
    {
        $oldColon = $old.':';
        $lines = explode("\n", $text);
        $directivesChanged = 0;
        $postingsChanged = 0;

        foreach ($lines as &$line) {
            $trimmed = ltrim($line);

            if ($trimmed === '' || str_starts_with($trimmed, ';') || str_starts_with($trimmed, '#')) {
                continue;
            }

            // Account directive: account <name> [; optional comment]
            if (preg_match('/^(\s*account\s+)(\S+)(.*)$/', $line, $m)) {
                $replaced = self::applyAccountRename($m[2], $old, $oldColon, $newName);
                if ($replaced !== null) {
                    $line = $m[1].$replaced.$m[3];
                    $directivesChanged++;
                }

                continue;
            }

            // Posting line: indented, optional status marker, then account name
            if (preg_match('/^(\s+)([!*]\s*)?([a-z][a-z0-9:-]*)(\s{2,}.*|\s*$)/', $line, $m)) {
                $replaced = self::applyAccountRename($m[3], $old, $oldColon, $newName);
                if ($replaced !== null) {
                    $line = $m[1].($m[2] ?? '').$replaced.$m[4];
                    $postingsChanged++;
                }
            }
        }
        unset($line);

        return [
            'text' => implode("\n", $lines),
            'directivesChanged' => $directivesChanged,
            'postingsChanged' => $postingsChanged,
        ];
    }

    /**
     * If $account matches $old exactly or is a child of $old, return the renamed version.
     */
    private static function applyAccountRename(string $account, string $old, string $oldColon, string $newName): ?string
    {
        if ($account === $old) {
            return $newName;
        }

        if (str_starts_with($account, $oldColon)) {
            return $newName.substr($account, strlen($old));
        }

        return null;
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

            // Duplicate check via hledger (uses a temp file under the lock)
            $tmpPath = Storage::path('tmp/'.Str::uuid().'.journal');
            try {
                file_put_contents($tmpPath, $plainText);
                chmod($tmpPath, 0600);
                $existing = $this->hledger->getAccounts($tmpPath);
            } finally {
                if (file_exists($tmpPath)) {
                    unlink($tmpPath);
                }
            }

            if ($existing['ok'] && in_array($fullName, $existing['accounts'], true)) {
                return ['ok' => true, 'account' => $fullName, 'message' => 'Already exists'];
            }

            $modified = $this->insertAccountLine($plainText, $fullName);
            $result = $this->commitWrite($journalFile, $modified);

            if (! $result['ok']) {
                return ['ok' => false, 'stderr' => $result['stderr']];
            }

            return ['ok' => true, 'account' => $fullName];
        });
    }

    /**
     * Insert an `account` directive line into journal text.
     * Places it inside a `; Accounts` section (created if missing),
     * after the header block (commodity/D lines).
     */
    private function insertAccountLine(string $plainText, string $fullName): string
    {
        $newLine = 'account '.$fullName;
        $lines = explode("\n", $plainText);

        $insertAfter = -1;
        $accountsSectionAt = -1;
        $accountsSectionEnd = -1;

        foreach ($lines as $i => $line) {
            $trimmed = ltrim($line);

            if (str_starts_with($trimmed, 'commodity ') || str_starts_with($trimmed, 'D ')) {
                $insertAfter = $i;
            }

            if ($trimmed === '; Accounts') {
                $accountsSectionAt = $i;
            }

            if ($accountsSectionAt >= 0 && $i > $accountsSectionAt) {
                if (str_starts_with($trimmed, 'account ')) {
                    $accountsSectionEnd = $i;
                } elseif ($trimmed !== '' && ! str_starts_with($trimmed, 'account ')) {
                    break;
                }
            }
        }

        if ($accountsSectionAt >= 0) {
            $pos = $accountsSectionEnd >= 0 ? $accountsSectionEnd + 1 : $accountsSectionAt + 1;
            array_splice($lines, $pos, 0, [$newLine]);
        } else {
            $pos = $insertAfter + 1;
            array_splice($lines, $pos, 0, ['', '; Accounts', $newLine]);
        }

        return implode("\n", $lines);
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

        $tmpPath = Storage::path('tmp/'.Str::uuid().'.journal');

        try {
            file_put_contents($tmpPath, $plainText);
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
