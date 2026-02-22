<?php

namespace App\Services\Hledger;

class CompoundReportParser
{
    public function __construct(
        private readonly HledgerRunner $runner,
        private readonly AmountFormatter $formatter,
    ) {}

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
     * @param  array<string, string>  $titleMap  Rename section titles for the UI
     * @param  list<string>  $dateArgs  Literal hledger date flags
     */
    public function parse(string $command, string $path, array $titleMap = [], array $dateArgs = []): array
    {
        $result = $this->parseJson($command, $path, $titleMap, $dateArgs);

        if ($result !== null) {
            return $result;
        }

        return $this->parseCsv($command, $path, $titleMap, $dateArgs);
    }

    private function parseJson(string $command, string $path, array $titleMap, array $dateArgs = []): ?array
    {
        $run = $this->runner->run(['hledger', '-f', $path, $command, ...$dateArgs, '-O', 'json']);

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

                $account = is_string($prRow['prrName'] ?? null) ? $this->formatter->cleanAccountName($prRow['prrName']) : '';
                $amounts = $prRow['prrTotal'] ?? [];
                $parsed = $this->formatter->extractAmountDetail(is_array($amounts) ? $amounts : []);

                $rows[] = [
                    'account' => $account,
                    'amount' => $parsed['amount'],
                    'amountValue' => $parsed['amountValue'],
                    'commodity' => $parsed['commodity'],
                    'depth' => substr_count($account, ':'),
                ];
            }

            $sectionTotalAmounts = $report['prTotals']['prrTotal'] ?? [];
            $sectionParsed = $this->formatter->extractAmountDetail(is_array($sectionTotalAmounts) ? $sectionTotalAmounts : []);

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
        $netParsed = $this->formatter->extractAmountDetail(is_array($netAmounts) ? $netAmounts : []);
        $netLabel = self::inferNetLabel($command);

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

    private function parseCsv(string $command, string $path, array $titleMap, array $dateArgs = []): array
    {
        $run = $this->runner->run(['hledger', '-f', $path, $command, ...$dateArgs, '-O', 'csv']);

        if (! $run['ok']) {
            return $this->emptyReport($run['stderr']);
        }

        $lines = BalancesParser::parseCsvString($run['stdout']);
        $sections = [];
        $current = null;
        $netTotal = '';

        $headerSkipped = false;

        foreach ($lines as $fields) {
            $col0 = trim($fields[0] ?? '');
            $col1 = trim($fields[1] ?? '');

            if (! $headerSkipped) {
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
                    $current['totalValue'] = $this->formatter->parseAmountValue($col1);
                    $current['totalCommodity'] = $this->formatter->parseAmountCommodity($col1);
                }

                continue;
            }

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

            if ($col0 !== '' && $current !== null) {
                $current['rows'][] = [
                    'account' => $this->formatter->cleanAccountName($col0),
                    'amount' => $col1,
                    'amountValue' => $this->formatter->parseAmountValue($col1),
                    'commodity' => $this->formatter->parseAmountCommodity($col1),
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
            'netTotalLabel' => self::inferNetLabel($command),
            'netTotalValue' => $this->formatter->parseAmountValue($netTotal),
            'netTotalCommodity' => $this->formatter->parseAmountCommodity($netTotal),
            'netTotalSide' => 'R',
            'netTotalSpaced' => true,
            'netTotalDecimals' => 2,
            'stderr' => '',
        ];
    }

    public static function inferNetLabel(string $command): string
    {
        return match ($command) {
            'balancesheetequity', 'balancesheet' => 'Net Worth',
            'incomestatement' => 'Net Income',
            default => 'Net',
        };
    }
}
