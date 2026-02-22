<?php

namespace App\Services;

use App\Services\Hledger\AmountFormatter;
use App\Services\Hledger\BalancesParser;
use App\Services\Hledger\CompoundReportParser;
use App\Services\Hledger\HledgerRunner;

class HledgerService
{
    private readonly BalancesParser $balancesParser;

    private readonly CompoundReportParser $compoundParser;

    public function __construct(
        private readonly HledgerRunner $runner = new HledgerRunner,
        private readonly AmountFormatter $formatter = new AmountFormatter,
    ) {
        $this->balancesParser = new BalancesParser($this->runner, $this->formatter);
        $this->compoundParser = new CompoundReportParser($this->runner, $this->formatter);
    }

    private function runHledger(array $args): array
    {
        return $this->runner->run($args);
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
        $balances = $this->balancesParser->parseJson($path);

        if ($balances !== null) {
            return ['ok' => true, 'balances' => $balances, 'stderr' => ''];
        }

        return $this->balancesParser->parseCsv($path);
    }

    // -------------------------------------------------------------------------
    //  Compound Balance Reports (Balance Sheet, P&L)
    // -------------------------------------------------------------------------

    /**
     * Balance Sheet with Equity (3 sections: Assets, Liabilities, Equity).
     *
     * @return array{ok: bool, sections: list<array>, netTotal: string, netTotalLabel: string, netTotalValue: float, netTotalCommodity: string, stderr: string}
     */
    public function getBalanceSheet(string $path, ?string $end = null): array
    {
        $dateArgs = [];
        if ($end !== null) {
            $dateArgs = ['--end', $end];
        }

        return $this->compoundParser->parse('balancesheetequity', $path, dateArgs: $dateArgs);
    }

    /**
     * Income Statement (2 sections: Revenues/Income, Expenses).
     *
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

        return $this->compoundParser->parse('incomestatement', $path, titleMap: ['Revenues' => 'Income'], dateArgs: $dateArgs);
    }

    /**
     * Empty compound-report structure for use when the journal is empty or a command fails.
     *
     * @return array{ok: bool, sections: list<array>, netTotal: string, netTotalLabel: string, netTotalValue: float, netTotalCommodity: string, stderr: string}
     */
    public function emptyReport(string $stderr = ''): array
    {
        return $this->compoundParser->emptyReport($stderr);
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
        return $this->formatter->formatScalarAmount($value, $commodity, $side, $spaced, $decimals);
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
        return $this->formatter->extractAmountDetail($amounts);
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
