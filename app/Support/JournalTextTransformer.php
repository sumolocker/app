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
}
