<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class HledgerService
{
    private const LOCALE_ENV = [
        'LANG'   => 'C.UTF-8',
        'LC_ALL' => 'C.UTF-8',
    ];

    /**
     * Validate a journal file using `hledger check`.
     *
     * @return array{ok: bool, exitCode: int, stderr: string}
     */
    public function validate(string $path): array
    {
        $process = new Process(['hledger', '-f', $path, 'check'], env: self::LOCALE_ENV);
        $process->run();

        return [
            'ok'       => $process->isSuccessful(),
            'exitCode' => $process->getExitCode(),
            'stderr'   => $process->getErrorOutput(),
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
     * @return list<array{account: string, amount: string}>|null  null = could not parse
     */
    private function parseJsonBalances(string $path): ?array
    {
        $process = new Process(['hledger', '-f', $path, 'balance', '--output-format=json'], env: self::LOCALE_ENV);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $decoded = json_decode($process->getOutput(), true);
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
            $amount  = $this->extractAmountString($row);

            if ($account === null) {
                return null;
            }

            $result[] = ['account' => $account, 'amount' => $amount];
        }

        if (is_array($totals) && count($totals) > 0) {
            $result[] = [
                'account' => 'Total',
                'amount'  => $this->formatAmountObjects($totals),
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
            $q         = $a['aquantity'] ?? null;

            if (! is_array($q)) {
                continue;
            }

            $value = $this->formatQuantity($q);
            $side  = $a['astyle']['ascommodityside'] ?? 'L';
            $space = ! empty($a['astyle']['ascommodityspaced']) ? ' ' : '';

            $parts[] = $side === 'L'
                ? $commodity . $space . $value
                : $value . $space . $commodity;
        }

        return implode(', ', $parts);
    }

    private function formatQuantity(array $q): string
    {
        $places = is_int($q['decimalPlaces'] ?? null) ? $q['decimalPlaces'] : 2;

        if (isset($q['floatingPoint']) && is_numeric($q['floatingPoint'])) {
            return number_format((float) $q['floatingPoint'], $places, '.', '');
        }

        $mantissa = is_int($q['decimalMantissa'] ?? null) ? $q['decimalMantissa'] : 0;

        return $places > 0
            ? number_format($mantissa / pow(10, $places), $places, '.', '')
            : (string) $mantissa;
    }

    /**
     * Fallback: parse hledger CSV balance output.
     *
     * @return array{ok: bool, balances: list<array{account: string, amount: string}>, stderr: string}
     */
    private function parseCsvBalances(string $path): array
    {
        $process = new Process(['hledger', '-f', $path, 'balance', '--output-format=csv'], env: self::LOCALE_ENV);
        $process->run();

        if (! $process->isSuccessful()) {
            return [
                'ok'       => false,
                'balances' => [],
                'stderr'   => $process->getErrorOutput(),
            ];
        }

        $output  = $process->getOutput();
        $lines   = str_getcsv_lines($output);
        $result  = [];
        $headers = null;

        foreach ($lines as $fields) {
            if ($headers === null) {
                $headers = $fields;
                continue;
            }

            $account = trim($fields[0] ?? '');
            $amount  = trim($fields[1] ?? '');

            if ($account === '' && $amount === '') {
                continue;
            }

            $result[] = [
                'account' => $account !== '' ? $account : 'Total',
                'amount'  => $amount,
            ];
        }

        return ['ok' => true, 'balances' => $result, 'stderr' => ''];
    }
}

/**
 * Parse a CSV string into an array of rows (each row an array of fields).
 *
 * @return list<list<string>>
 */
function str_getcsv_lines(string $csv): array
{
    $rows   = [];
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $csv);
    rewind($stream);

    while (($fields = fgetcsv($stream)) !== false) {
        $rows[] = $fields;
    }

    fclose($stream);

    return $rows;
}
