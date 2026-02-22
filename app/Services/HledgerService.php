<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class HledgerService
{
    private const LOCALE_ENV = [
        'LANG' => 'C.UTF-8',
        'LC_ALL' => 'C.UTF-8',
    ];

    /**
     * Run an hledger command and return its result.
     *
     * @return array{ok: bool, stdout: string, stderr: string, exitCode: int}
     */
    private function runHledger(array $args): array
    {
        $process = new Process($args, env: self::LOCALE_ENV);
        $process->setTimeout(30);
        $process->run();

        return [
            'ok' => $process->isSuccessful(),
            'stdout' => $process->getOutput(),
            'stderr' => self::sanitizeStderr($process->getErrorOutput()),
            'exitCode' => $process->getExitCode(),
        ];
    }

    /**
     * Strip absolute file paths from stderr to avoid leaking server internals.
     */
    private static function sanitizeStderr(string $stderr): string
    {
        return preg_replace('#/[^\s:]+\.journal\b#', 'journal', $stderr);
    }

    /**
     * Validate a journal file using `hledger check`.
     *
     * @return array{ok: bool, exitCode: int, stderr: string}
     */
    public function validate(string $path): array
    {
        $run = $this->runHledger(['hledger', '-f', $path, 'check']);

        return [
            'ok' => $run['ok'],
            'exitCode' => $run['exitCode'],
            'stderr' => $run['stderr'],
        ];
    }

    /**
     * Retrieve flat list of all account names known to the journal.
     *
     * @return array{ok: bool, accounts: list<string>, stderr: string}
     */
    public function getAccounts(string $path): array
    {
        $run = $this->runHledger(['hledger', '-f', $path, 'accounts']);

        if (! $run['ok']) {
            return [
                'ok' => false,
                'accounts' => [],
                'stderr' => $run['stderr'],
            ];
        }

        $lines = array_filter(
            array_map('trim', explode("\n", $run['stdout'])),
            fn (string $line) => $line !== '',
        );

        return [
            'ok' => true,
            'accounts' => array_values($lines),
            'stderr' => '',
        ];
    }

    /**
     * Retrieve balances as a stable normalized array of {account, amount} strings.
     *
     * Strategy:
     *  1. Try JSON output — parse the known hledger structure defensively.
     *  2. If JSON fails or yields nothing useful, fall back to CSV output.
     *  3. On any hledger failure, return stderr and an empty balances array.
     *
     * @return array{ok: bool, balances: list<array{account: string, amount: string}>, stderr: string}
     */
    public function getBalances(string $path): array
    {
        $balances = $this->parseJsonBalances($path);

        if ($balances !== null) {
            return ['ok' => true, 'balances' => $balances, 'stderr' => ''];
        }

        return $this->parseCsvBalances($path);
    }

    /**
     * @return list<array{account: string, amount: string}>|null null = could not parse
     */
    private function parseJsonBalances(string $path): ?array
    {
        $run = $this->runHledger(['hledger', '-f', $path, 'balance', '--output-format=json']);

        if (! $run['ok']) {
            return null;
        }

        $decoded = json_decode($run['stdout'], true);
        if (! is_array($decoded)) {
            return null;
        }

        return $this->normalizeJson($decoded);
    }

    /**
     * Normalize hledger balance JSON into [{account, amount}].
     *
     * Known shapes:
     *   hledger ≥1.30: [rows[], totalAmounts[]]
     *     row: [fullName, displayName, depth, amounts[]]
     *     amount: {acommodity, aquantity: {floatingPoint, decimalMantissa, decimalPlaces}, astyle}
     */
    private function normalizeJson(array $decoded): ?array
    {
        // Top-level must be [rows, totals]
        if (count($decoded) < 2 || ! is_array($decoded[0])) {
            return null;
        }

        [$rows, $totals] = $decoded;
        $result = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                return null;
            }

            $account = $this->extractAccountName($row);
            $amount = $this->extractAmountString($row);

            if ($account === null) {
                return null;
            }

            $result[] = ['account' => $account, 'amount' => $amount];
        }

        if (is_array($totals) && count($totals) > 0) {
            $result[] = [
                'account' => 'Total',
                'amount' => $this->formatAmountObjects($totals),
            ];
        }

        return $result;
    }

    private function extractAccountName(array $row): ?string
    {
        // [fullName, displayName, depth, amounts]
        $displayName = $row[1] ?? null;
        if (is_string($displayName) && $displayName !== '') {
            return $displayName;
        }

        $fullName = $row[0] ?? null;

        return is_string($fullName) ? $fullName : null;
    }

    private function extractAmountString(array $row): string
    {
        // amounts are at index 3
        $amounts = $row[3] ?? [];

        return is_array($amounts) ? $this->formatAmountObjects($amounts) : '';
    }

    /**
     * Turn an array of hledger amount objects into a human-readable string.
     */
    private function formatAmountObjects(array $amounts): string
    {
        $parts = [];

        foreach ($amounts as $a) {
            if (! is_array($a)) {
                continue;
            }

            $commodity = is_string($a['acommodity'] ?? null) ? $a['acommodity'] : '';
            $q = $a['aquantity'] ?? null;

            if (! is_array($q)) {
                continue;
            }

            $value = $this->formatQuantity($q);
            $side = $a['astyle']['ascommodityside'] ?? 'L';
            $space = ! empty($a['astyle']['ascommodityspaced']) ? ' ' : '';

            $parts[] = $side === 'L'
                ? $commodity.$space.$value
                : $value.$space.$commodity;
        }

        return implode(', ', $parts);
    }

    private function formatQuantity(array $q): string
    {
        $places = is_int($q['decimalPlaces'] ?? null) ? $q['decimalPlaces'] : 2;

        if (isset($q['floatingPoint']) && is_numeric($q['floatingPoint'])) {
            return number_format((float) $q['floatingPoint'], $places, '.', ',');
        }

        $mantissa = is_int($q['decimalMantissa'] ?? null) ? $q['decimalMantissa'] : 0;

        return $places > 0
            ? number_format($mantissa / pow(10, $places), $places, '.', ',')
            : (string) $mantissa;
    }

    // -------------------------------------------------------------------------
    //  Compound Balance Reports (Balance Sheet, P&L)
    // -------------------------------------------------------------------------

    /**
     * Balance Sheet with Equity (3 sections: Assets, Liabilities, Equity).
     *
     * @param  string  $path  Absolute path to plaintext journal
     * @param  string|null  $end  Exclusive end date for --end (literal, no transformation)
     * @return array{ok: bool, sections: list<array>, netTotal: string, netTotalLabel: string, netTotalValue: float, netTotalCommodity: string, stderr: string}
     */
    public function getBalanceSheet(string $path, ?string $end = null): array
    {
        $dateArgs = [];
        if ($end !== null) {
            $dateArgs = ['--end', $end];
        }

        return $this->parseCompoundReport('balancesheetequity', $path, dateArgs: $dateArgs);
    }

    /**
     * Income Statement (2 sections: Revenues/Income, Expenses).
     *
     * @param  string  $path  Absolute path to plaintext journal
     * @param  string|null  $begin  Inclusive begin date for --begin (literal)
     * @param  string|null  $end  Exclusive end date for --end (literal)
     * @return array{ok: bool, sections: list<array>, netTotal: string, netTotalLabel: string, netTotalValue: float, netTotalCommodity: string, stderr: string}
     */
    public function getProfitAndLoss(string $path, ?string $begin = null, ?string $end = null): array
    {
        $dateArgs = [];
        if ($begin !== null) {
            array_push($dateArgs, '--begin', $begin);
        }
        if ($end !== null) {
            array_push($dateArgs, '--end', $end);
        }

        return $this->parseCompoundReport('incomestatement', $path, titleMap: ['Revenues' => 'Income'], dateArgs: $dateArgs);
    }

    /**
     * Empty compound-report structure for use when the journal is empty or a command fails.
     *
     * @return array{ok: bool, sections: list<array>, netTotal: string, netTotalLabel: string, netTotalValue: float, netTotalCommodity: string, stderr: string}
     */
    public function emptyReport(string $stderr = ''): array
    {
        return [
            'ok' => $stderr === '',
            'sections' => [],
            'netTotal' => '',
            'netTotalLabel' => '',
            'netTotalValue' => 0.0,
            'netTotalCommodity' => '',
            'netTotalSide' => 'R',
            'netTotalSpaced' => true,
            'netTotalDecimals' => 2,
            'stderr' => $stderr,
        ];
    }

    /**
     * Shared engine for hledger compound balance reports (balancesheetequity, incomestatement).
     * Tries JSON first, falls back to CSV.
     *
     * @param  array<string, string>  $titleMap  Rename section titles for the UI (e.g. "Revenues" -> "Income")
     */
    /**
     * @param  array<string, string>  $titleMap  Rename section titles for the UI
     * @param  list<string>  $dateArgs  Literal hledger date flags (e.g. ['--begin', '2026-01-01', '--end', '2026-02-01'])
     */
    private function parseCompoundReport(string $command, string $path, array $titleMap = [], array $dateArgs = []): array
    {
        $result = $this->parseCompoundJson($command, $path, $titleMap, $dateArgs);

        if ($result !== null) {
            return $result;
        }

        return $this->parseCompoundCsv($command, $path, $titleMap, $dateArgs);
    }

    private function parseCompoundJson(string $command, string $path, array $titleMap, array $dateArgs = []): ?array
    {
        $run = $this->runHledger(['hledger', '-f', $path, $command, ...$dateArgs, '-O', 'json']);

        if (! $run['ok']) {
            return null;
        }

        $decoded = json_decode($run['stdout'], true);

        if (! is_array($decoded) || ! isset($decoded['cbrSubreports']) || ! is_array($decoded['cbrSubreports'])) {
            return null;
        }

        $sections = [];

        foreach ($decoded['cbrSubreports'] as $sub) {
            if (! is_array($sub) || count($sub) < 2) {
                return null;
            }

            $rawTitle = is_string($sub[0]) ? $sub[0] : '';
            $title = $titleMap[$rawTitle] ?? $rawTitle;
            $report = $sub[1] ?? [];

            if (! is_array($report)) {
                return null;
            }

            $rows = [];
            foreach (($report['prRows'] ?? []) as $prRow) {
                if (! is_array($prRow)) {
                    continue;
                }

                $account = is_string($prRow['prrName'] ?? null) ? $this->cleanAccountName($prRow['prrName']) : '';
                $amounts = $prRow['prrTotal'] ?? [];
                $parsed = $this->extractAmountDetail(is_array($amounts) ? $amounts : []);

                $rows[] = [
                    'account' => $account,
                    'amount' => $parsed['amount'],
                    'amountValue' => $parsed['amountValue'],
                    'commodity' => $parsed['commodity'],
                    'depth' => substr_count($account, ':'),
                ];
            }

            $sectionTotalAmounts = $report['prTotals']['prrTotal'] ?? [];
            $sectionParsed = $this->extractAmountDetail(is_array($sectionTotalAmounts) ? $sectionTotalAmounts : []);

            $sections[] = [
                'title' => $title,
                'rows' => $rows,
                'total' => $sectionParsed['amount'],
                'totalValue' => $sectionParsed['amountValue'],
                'totalCommodity' => $sectionParsed['commodity'],
                'totalSide' => $sectionParsed['side'],
                'totalSpaced' => $sectionParsed['spaced'],
                'totalDecimals' => $sectionParsed['decimals'],
            ];
        }

        $netAmounts = $decoded['cbrTotals']['prrTotal'] ?? [];
        $netParsed = $this->extractAmountDetail(is_array($netAmounts) ? $netAmounts : []);
        $netLabel = $this->inferNetLabel($command);

        return [
            'ok' => true,
            'sections' => $sections,
            'netTotal' => $netParsed['amount'],
            'netTotalLabel' => $netLabel,
            'netTotalValue' => $netParsed['amountValue'],
            'netTotalCommodity' => $netParsed['commodity'],
            'netTotalSide' => $netParsed['side'],
            'netTotalSpaced' => $netParsed['spaced'],
            'netTotalDecimals' => $netParsed['decimals'],
            'stderr' => '',
        ];
    }

    private function parseCompoundCsv(string $command, string $path, array $titleMap, array $dateArgs = []): array
    {
        $run = $this->runHledger(['hledger', '-f', $path, $command, ...$dateArgs, '-O', 'csv']);

        if (! $run['ok']) {
            return $this->emptyReport($run['stderr']);
        }

        $lines = self::parseCsvString($run['stdout']);
        $sections = [];
        $current = null;
        $netTotal = '';

        // CSV format observed: title row, header row, then section names as
        // rows with empty amounts, account rows with amounts, "Total:" rows,
        // and a final "Net:" row.
        $headerSkipped = false;

        foreach ($lines as $fields) {
            $col0 = trim($fields[0] ?? '');
            $col1 = trim($fields[1] ?? '');

            if (! $headerSkipped) {
                // Skip the title row and the "Account","date" header row
                if ($col0 === 'Account' || str_contains($col0, 'Balance Sheet') || str_contains($col0, 'Income Statement')) {
                    $headerSkipped = true;

                    continue;
                }
                $headerSkipped = true;
            }

            if (str_starts_with($col0, 'Net:') || str_starts_with($col0, 'Net')) {
                $netTotal = $col1 !== '' ? $col1 : $col0;

                continue;
            }

            if (str_starts_with($col0, 'Total:')) {
                if ($current !== null) {
                    $current['total'] = $col1;
                    $current['totalValue'] = $this->parseAmountValue($col1);
                    $current['totalCommodity'] = $this->parseAmountCommodity($col1);
                }

                continue;
            }

            // A row with a name but no amount = section header
            if ($col1 === '' && $col0 !== '') {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $title = $titleMap[$col0] ?? $col0;
                $current = [
                    'title' => $title,
                    'rows' => [],
                    'total' => '',
                    'totalValue' => 0.0,
                    'totalCommodity' => '',
                    'totalSide' => 'R',
                    'totalSpaced' => true,
                    'totalDecimals' => 2,
                ];

                continue;
            }

            // Account row
            if ($col0 !== '' && $current !== null) {
                $current['rows'][] = [
                    'account' => $this->cleanAccountName($col0),
                    'amount' => $col1,
                    'amountValue' => $this->parseAmountValue($col1),
                    'commodity' => $this->parseAmountCommodity($col1),
                    'depth' => substr_count($col0, ':'),
                ];
            }
        }

        if ($current !== null) {
            $sections[] = $current;
        }

        return [
            'ok' => true,
            'sections' => $sections,
            'netTotal' => $netTotal,
            'netTotalLabel' => $this->inferNetLabel($command),
            'netTotalValue' => $this->parseAmountValue($netTotal),
            'netTotalCommodity' => $this->parseAmountCommodity($netTotal),
            'netTotalSide' => 'R',
            'netTotalSpaced' => true,
            'netTotalDecimals' => 2,
            'stderr' => '',
        ];
    }

    /**
     * Format a scalar numeric amount with commodity, respecting side/spacing/decimals.
     */
    public function formatScalarAmount(
        float $value,
        string $commodity,
        string $side = 'R',
        bool $spaced = true,
        int $decimals = 2,
    ): string {
        $number = number_format($value, $decimals, '.', ',');

        if ($commodity === '') {
            return $number;
        }

        $gap = $spaced ? ' ' : '';

        return $side === 'L'
            ? $commodity.$gap.$number
            : $number.$gap.$commodity;
    }

    /**
     * Extract formatted amount string, numeric value, commodity, and style
     * metadata from an array of hledger amount objects.
     *
     * Uses the FIRST amount object's style for side/spaced/decimals
     * (multi-commodity totals are out of scope).
     *
     * @return array{amount: string, amountValue: float, commodity: string, side: string, spaced: bool, decimals: int}
     */
    public function extractAmountDetail(array $amounts): array
    {
        $formatted = $this->formatAmountObjects($amounts);
        $first = $amounts[0] ?? null;

        if (! is_array($first)) {
            return ['amount' => $formatted, 'amountValue' => 0.0, 'commodity' => '', 'side' => 'R', 'spaced' => true, 'decimals' => 2];
        }

        $commodity = is_string($first['acommodity'] ?? null) ? $first['acommodity'] : '';
        $q = $first['aquantity'] ?? null;
        $value = 0.0;
        $decimals = 2;

        if (is_array($q)) {
            $decimals = is_int($q['decimalPlaces'] ?? null) ? $q['decimalPlaces'] : 2;

            if (isset($q['floatingPoint']) && is_numeric($q['floatingPoint'])) {
                $value = (float) $q['floatingPoint'];
            } elseif (is_int($q['decimalMantissa'] ?? null)) {
                $value = $decimals > 0 ? $q['decimalMantissa'] / pow(10, $decimals) : (float) $q['decimalMantissa'];
            }
        }

        $style = is_array($first['astyle'] ?? null) ? $first['astyle'] : [];
        $side = ($style['ascommodityside'] ?? 'R');
        $spaced = ! empty($style['ascommodityspaced']);

        return [
            'amount' => $formatted,
            'amountValue' => $value,
            'commodity' => $commodity,
            'side' => $side,
            'spaced' => $spaced,
            'decimals' => $decimals,
        ];
    }

    /**
     * Strip any trailing amount/commodity that hledger may embed in an account name.
     * e.g. "equity:opening-balances -1000.00 GBP" → "equity:opening-balances"
     */
    private function cleanAccountName(string $name): string
    {
        $cleaned = preg_replace('/\s+[-\d][\d,.]*\s*[A-Za-z£€$¥]*\s*$/', '', $name);

        return $cleaned !== null ? trim($cleaned) : trim($name);
    }

    private function inferNetLabel(string $command): string
    {
        return match ($command) {
            'balancesheetequity', 'balancesheet' => 'Net Worth',
            'incomestatement' => 'Net Income',
            default => 'Net',
        };
    }

    /**
     * Parse a CSV string into an array of rows (each row an array of fields).
     *
     * @return list<list<string>>
     */
    private static function parseCsvString(string $csv): array
    {
        $rows = [];
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        while (($fields = fgetcsv($stream)) !== false) {
            $rows[] = $fields;
        }

        fclose($stream);

        return $rows;
    }

    /**
     * Parse a numeric value from a CSV amount string like "-205993.58 GBP".
     */
    private function parseAmountValue(string $amount): float
    {
        if (preg_match('/(-?[\d,]+\.?\d*)/', $amount, $m)) {
            return (float) str_replace(',', '', $m[1]);
        }

        return 0.0;
    }

    /**
     * Extract the commodity code from a CSV amount string like "-205993.58 GBP".
     */
    private function parseAmountCommodity(string $amount): string
    {
        if (preg_match('/[A-Za-z£€$¥]+/', $amount, $m)) {
            return $m[0];
        }

        return '';
    }

    // -------------------------------------------------------------------------
    //  Simple balance (existing, unchanged)
    // -------------------------------------------------------------------------

    /**
     * Fallback: parse hledger CSV balance output.
     *
     * @return array{ok: bool, balances: list<array{account: string, amount: string}>, stderr: string}
     */
    private function parseCsvBalances(string $path): array
    {
        $run = $this->runHledger(['hledger', '-f', $path, 'balance', '--output-format=csv']);

        if (! $run['ok']) {
            return [
                'ok' => false,
                'balances' => [],
                'stderr' => $run['stderr'],
            ];
        }

        $output = $run['stdout'];
        $lines = self::parseCsvString($output);
        $result = [];
        $headers = null;

        foreach ($lines as $fields) {
            if ($headers === null) {
                $headers = $fields;

                continue;
            }

            $account = trim($fields[0] ?? '');
            $amount = trim($fields[1] ?? '');

            if ($account === '' && $amount === '') {
                continue;
            }

            $result[] = [
                'account' => $account !== '' ? $account : 'Total',
                'amount' => $amount,
            ];
        }

        return ['ok' => true, 'balances' => $result, 'stderr' => ''];
    }

    // -------------------------------------------------------------------------
    //  Transaction Listing (hledger print)
    // -------------------------------------------------------------------------

    /**
     * List transactions using `hledger print -O json`.
     *
     * @return array{ok: bool, transactions: list<array>, stderr: string}
     */
    public function getTransactions(string $path, ?string $begin = null, ?string $end = null, ?string $query = null): array
    {
        $args = ['hledger', '-f', $path, 'print', '-O', 'json'];

        if ($begin !== null) {
            array_push($args, '--begin', $begin);
        }
        if ($end !== null) {
            array_push($args, '--end', $end);
        }
        if ($query !== null && $query !== '') {
            $args[] = 'desc:'.$query;
        }

        $run = $this->runHledger($args);

        if (! $run['ok']) {
            return ['ok' => false, 'transactions' => [], 'stderr' => $run['stderr']];
        }

        $decoded = json_decode($run['stdout'], true);

        if (! is_array($decoded)) {
            return ['ok' => false, 'transactions' => [], 'stderr' => 'Failed to parse hledger print output.'];
        }

        $transactions = [];
        foreach ($decoded as $t) {
            if (is_array($t)) {
                $transactions[] = $this->normalizeTransaction($t);
            }
        }

        return ['ok' => true, 'transactions' => $transactions, 'stderr' => ''];
    }

    /**
     * Normalize a single hledger print JSON transaction object.
     *
     * Reuses extractAmountDetail() for all amount formatting.
     * Synthetic IDs (prefixed with _) are generated for transactions
     * without a tx-id comment — display-only, never written back.
     */
    private function normalizeTransaction(array $t): array
    {
        $hasTxId = false;
        $txId = null;

        $allComments = ($t['tcomment'] ?? '');
        foreach ($t['tpostings'] ?? [] as $p) {
            $allComments .= "\n".($p['pcomment'] ?? '');
        }

        if (preg_match('/tx-id:\s*(\S+)/', $allComments, $m)) {
            $txId = $m[1];
            $hasTxId = true;
        } else {
            $txId = '_'.sha1(json_encode($t));
        }

        $postings = [];
        foreach ($t['tpostings'] ?? [] as $p) {
            if (! is_array($p)) {
                continue;
            }
            $detail = $this->extractAmountDetail($p['pamount'] ?? []);
            $postings[] = [
                'account' => $p['paccount'] ?? '',
                'amount' => $detail['amount'],
                'amountValue' => $detail['amountValue'],
                'commodity' => $detail['commodity'],
            ];
        }

        return [
            'txId' => $txId,
            'synthetic' => ! $hasTxId,
            'date' => $t['tdate'] ?? '',
            'description' => $t['tdescription'] ?? '',
            'postings' => $postings,
        ];
    }
}
