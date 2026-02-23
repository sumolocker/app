<?php

namespace App\Support;

/**
 * Pure string-in / string-out transforms for journal text.
 *
 * No Storage, Crypt, locks, or I/O — only text manipulation.
 */
class JournalTextTransformer
{
    /**
     * Replace the last segment of a full account name with a new leaf.
     */
    public static function computeRenamedFull(string $old, string $newLeaf): string
    {
        $segments = explode(':', $old);
        $segments[count($segments) - 1] = $newLeaf;

        return implode(':', $segments);
    }

    /**
     * If $account matches $old exactly or is a child of $old, return the renamed version.
     */
    public static function applyAccountRename(string $account, string $old, string $oldColon, string $newName): ?string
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
     * Pure text transform: rename an account and its subtree in journal text.
     *
     * Replaces account names in `account` directives and posting lines only.
     * Does not touch comments, descriptions, or amount fields.
     *
     * @return array{text: string, directivesChanged: int, postingsChanged: int}
     */
    public static function renameAccountLeafSubtree(string $text, string $old, string $newName): array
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

            if (preg_match('/^(\s*account\s+)(\S+)(.*)$/', $line, $m)) {
                $replaced = self::applyAccountRename($m[2], $old, $oldColon, $newName);
                if ($replaced !== null) {
                    $line = $m[1].$replaced.$m[3];
                    $directivesChanged++;
                }

                continue;
            }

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
     * Insert an `account` directive line into journal text.
     * Places it inside a `; Accounts` section (created if missing),
     * after the header block (commodity/D lines).
     */
    public static function insertAccountLine(string $plainText, string $fullName): string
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
     * Parse the D directive from journal text to extract commodity style.
     *
     * Uses explicit regex matching against the first column-0 `D` line.
     * Returns commodity name, side (L/R), and spacing from the directive.
     *
     * @return array{commodity: string, side: string, spaced: bool}
     */
    public static function parseDDirective(string $text): array
    {
        $fallback = ['commodity' => '', 'side' => 'R', 'spaced' => true];

        foreach (explode("\n", $text) as $line) {
            $trimmed = ltrim($line);

            if ($trimmed === '' || str_starts_with($trimmed, ';') || str_starts_with($trimmed, '#')) {
                continue;
            }

            if ($line !== $trimmed) {
                continue;
            }

            if (! str_starts_with($line, 'D ')) {
                continue;
            }

            if (preg_match('/^D\s+([^\d\s]+)(\s*)-?\d[\d,]*(?:\.\d+)?\s*$/', $line, $m)) {
                return [
                    'commodity' => $m[1],
                    'side' => 'L',
                    'spaced' => strlen($m[2]) > 0,
                ];
            }

            if (preg_match('/^D\s+-?\d[\d,]*(?:\.\d+)?\s+([^\d\s]+)\s*$/', $line, $m)) {
                return [
                    'commodity' => $m[1],
                    'side' => 'R',
                    'spaced' => true,
                ];
            }

            return $fallback;
        }

        return $fallback;
    }

    /**
     * Render a transaction as hledger journal text.
     *
     * @param  array{date: string, description: ?string, postings: list<array{account: string, amount: float|string}>}  $tx
     * @return string  Plain hledger transaction block (no trailing newline)
     */
    public static function renderTransaction(array $tx, string $commodity = '', string $side = 'R', bool $spaced = true, string $txId = ''): string
    {
        $desc = trim($tx['description'] ?? '');
        $header = $tx['date'].($desc !== '' ? ' '.$desc : '');

        $lines = [$header];
        $gap = $spaced ? ' ' : '';

        foreach ($tx['postings'] as $posting) {
            $number = number_format((float) $posting['amount'], 2, '.', ',');

            if ($commodity === '') {
                $amountStr = $number;
            } elseif ($side === 'L') {
                $amountStr = $commodity.$gap.$number;
            } else {
                $amountStr = $number.$gap.$commodity;
            }

            $lines[] = '    '.$posting['account'].'  '.$amountStr;
        }

        if ($txId !== '') {
            $lines[] = '    ; tx-id: '.$txId;
        }

        return implode("\n", $lines);
    }

    /**
     * Insert `; tx-id: <uuid>` into transaction blocks that lack one.
     *
     * Locates blocks by matching the header line (date + description) at column 0
     * in the order provided by $missing. Handles duplicate date+description pairs
     * via an occurrence counter. Idempotent: blocks already containing tx-id are skipped.
     *
     * @param  list<array{date: string, description: string, txId: string}>  $missing
     * @return array{text: string, changed: int, skipped: int}
     */
    public static function backfillTxIds(string $text, array $missing): array
    {
        if ($missing === []) {
            return ['text' => $text, 'changed' => 0, 'skipped' => 0];
        }

        $lines = explode("\n", $text);
        $changed = 0;
        $skipped = 0;
        $seen = [];

        foreach ($missing as $entry) {
            $date = $entry['date'];
            $desc = trim($entry['description'] ?? '');
            $txId = $entry['txId'];

            $key = $date.'|'.$desc;
            $occurrence = ($seen[$key] ?? 0);
            $seen[$key] = $occurrence + 1;

            if ($desc === '') {
                $headerPattern = '/^'.preg_quote($date, '/').'\s*$/';
            } else {
                $headerPattern = '/^'.preg_quote($date, '/').'\s+'.preg_quote($desc, '/').'\s*$/';
            }

            $found = false;
            $current = 0;

            for ($i = 0, $count = count($lines); $i < $count; $i++) {
                if (! preg_match($headerPattern, $lines[$i])) {
                    continue;
                }

                if ($current < $occurrence) {
                    $current++;
                    continue;
                }

                $blockStart = $i;
                $blockEnd = $i;
                for ($j = $i + 1; $j < $count; $j++) {
                    if (trim($lines[$j]) === '') {
                        break;
                    }
                    $blockEnd = $j;
                }

                $hasTxId = false;
                for ($k = $blockStart; $k <= $blockEnd; $k++) {
                    if (preg_match('/\btx-id:\s*\S+/', $lines[$k])) {
                        $hasTxId = true;
                        break;
                    }
                }

                if ($hasTxId) {
                    $found = true;
                    break;
                }

                array_splice($lines, $blockEnd + 1, 0, ['    ; tx-id: '.$txId]);
                $count++;
                $changed++;
                $found = true;
                break;
            }

            if (! $found) {
                $skipped++;
            }
        }

        return ['text' => implode("\n", $lines), 'changed' => $changed, 'skipped' => $skipped];
    }

    /**
     * Remove a transaction block identified by its tx-id comment line.
     *
     * A block starts at a date header at column 0 and includes all subsequent
     * non-blank lines. One trailing blank separator is also removed to avoid
     * leaving double blank lines.
     *
     * @return array{text: string, deleted: bool}
     */
    public static function removeTransactionByTxId(string $text, string $txId): array
    {
        $lines = explode("\n", $text);
        $count = count($lines);
        $txIdPattern = '/^\s*;\s*tx-id:\s*'.preg_quote($txId, '/').'\s*$/';
        $headerPattern = '/^\d{4}[-\/.]\d{2}[-\/.]\d{2}\b/';

        $blocks = [];
        $blockStart = null;

        for ($i = 0; $i < $count; $i++) {
            if (preg_match($headerPattern, $lines[$i])) {
                $blockStart = $i;
            } elseif ($blockStart !== null && trim($lines[$i]) === '') {
                $blocks[] = [$blockStart, $i - 1, $i];
                $blockStart = null;
            }
        }
        if ($blockStart !== null) {
            $blocks[] = [$blockStart, $count - 1, null];
        }

        foreach ($blocks as [$start, $end, $blankLine]) {
            for ($k = $start; $k <= $end; $k++) {
                if (preg_match($txIdPattern, $lines[$k])) {
                    $removeFrom = $start;
                    $removeTo = $blankLine !== null ? $blankLine : $end;

                    array_splice($lines, $removeFrom, $removeTo - $removeFrom + 1);

                    $result = implode("\n", $lines);
                    $result = preg_replace('/\n{3,}/', "\n\n", $result);

                    return ['text' => $result, 'deleted' => true];
                }
            }
        }

        return ['text' => $text, 'deleted' => false];
    }

    /**
     * Replace a transaction block identified by its tx-id with a new block.
     *
     * The trailing blank separator is preserved (not consumed or doubled).
     *
     * @return array{text: string, replaced: bool}
     */
    public static function replaceTransactionByTxId(string $text, string $txId, string $newBlock): array
    {
        $lines = explode("\n", $text);
        $count = count($lines);
        $txIdPattern = '/^\s*;\s*tx-id:\s*'.preg_quote($txId, '/').'\s*$/';
        $headerPattern = '/^\d{4}[-\/.]\d{2}[-\/.]\d{2}\b/';

        $blocks = [];
        $blockStart = null;

        for ($i = 0; $i < $count; $i++) {
            if (preg_match($headerPattern, $lines[$i])) {
                $blockStart = $i;
            } elseif ($blockStart !== null && trim($lines[$i]) === '') {
                $blocks[] = [$blockStart, $i - 1];
                $blockStart = null;
            }
        }
        if ($blockStart !== null) {
            $blocks[] = [$blockStart, $count - 1];
        }

        foreach ($blocks as [$start, $end]) {
            for ($k = $start; $k <= $end; $k++) {
                if (preg_match($txIdPattern, $lines[$k])) {
                    $newLines = explode("\n", $newBlock);
                    array_splice($lines, $start, $end - $start + 1, $newLines);

                    return ['text' => implode("\n", $lines), 'replaced' => true];
                }
            }
        }

        return ['text' => $text, 'replaced' => false];
    }
}
