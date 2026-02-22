<?php

namespace App\Services\Hledger;

class BalancesParser
{
    public function __construct(
        private readonly HledgerRunner $runner,
        private readonly AmountFormatter $formatter,
    ) {}

    /**
     * @return list<array{account: string, amount: string}>|null null = could not parse
     */
    public function parseJson(string $path): ?array
    {
        $run = $this->runner->run(['hledger', '-f', $path, 'balance', '--output-format=json']);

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
     * Fallback: parse hledger CSV balance output.
     *
     * @return array{ok: bool, balances: list<array{account: string, amount: string}>, stderr: string}
     */
    public function parseCsv(string $path): array
    {
        $run = $this->runner->run(['hledger', '-f', $path, 'balance', '--output-format=csv']);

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

    /**
     * Normalize hledger balance JSON into [{account, amount}].
     *
     * Known shapes:
     *   hledger >= 1.30: [rows[], totalAmounts[]]
     *     row: [fullName, displayName, depth, amounts[]]
     *     amount: {acommodity, aquantity: {floatingPoint, decimalMantissa, decimalPlaces}, astyle}
     */
    private function normalizeJson(array $decoded): ?array
    {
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
                'amount' => $this->formatter->formatAmountObjects($totals),
            ];
        }

        return $result;
    }

    private function extractAccountName(array $row): ?string
    {
        $displayName = $row[1] ?? null;
        if (is_string($displayName) && $displayName !== '') {
            return $displayName;
        }

        $fullName = $row[0] ?? null;

        return is_string($fullName) ? $fullName : null;
    }

    private function extractAmountString(array $row): string
    {
        $amounts = $row[3] ?? [];

        return is_array($amounts) ? $this->formatter->formatAmountObjects($amounts) : '';
    }

    /**
     * @return list<list<string>>
     */
    public static function parseCsvString(string $csv): array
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
}
