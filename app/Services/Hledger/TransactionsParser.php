<?php

namespace App\Services\Hledger;

class TransactionsParser
{
    public function __construct(
        private readonly HledgerRunner $runner,
        private readonly AmountFormatter $formatter,
    ) {}

    /**
     * List transactions using `hledger print -O json`.
     *
     * @return array{ok: bool, transactions: list<array>, stderr: string}
     */
    public function get(string $path, ?string $begin = null, ?string $end = null, ?string $query = null): array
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

        $run = $this->runner->run($args);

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
                $transactions[] = $this->normalize($t);
            }
        }

        return ['ok' => true, 'transactions' => $transactions, 'stderr' => ''];
    }

    /**
     * Normalize a single hledger print JSON transaction object.
     *
     * Reuses AmountFormatter::extractAmountDetail() for all amount formatting.
     * Synthetic IDs (prefixed with _) are generated for transactions
     * without a tx-id comment -- display-only, never written back.
     */
    private function normalize(array $t): array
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
            $detail = $this->formatter->extractAmountDetail($p['pamount'] ?? []);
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
