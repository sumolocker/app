<?php

namespace App\Support;

class JournalNormaliser
{
    private const ROOTS = ['assets', 'liabilities', 'equity', 'income', 'expenses'];

    /**
     * @return array{
     *   text: string,
     *   summary: array{
     *     changed: bool,
     *     replacements: int,
     *     directivesChanged: int,
     *     postingsChanged: int,
     *     renames: list<array{from: string, to: string, count: int}>,
     *     collisions: list<array{canonical: string, originals: list<string>}>,
     *     skipped: list<array{line: int, type: string, value: string, reason: string}>
     *   }
     * }
     */
    public static function normalise(string $journalText): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $journalText);
        if (! is_array($lines)) {
            $lines = [$journalText];
        }

        $directiveCandidates = [];
        $canonicalToOriginals = [];

        foreach ($lines as $lineIndex => $line) {
            $directive = self::parseDirectiveLine((string) $line);
            if ($directive === null) {
                continue;
            }

            $canonical = self::canonicalizeAccountName($directive['account']);
            $lineNumber = $lineIndex + 1;
            $directiveCandidates[$lineIndex] = [
                'line' => $lineNumber,
                'original' => $directive['account'],
                'canonical' => $canonical,
            ];

            if ($canonical === null) {
                continue;
            }

            $canonicalToOriginals[$canonical] ??= [];
            $canonicalToOriginals[$canonical][$directive['account']] = true;
        }

        $collidingCanonicals = [];
        $collisions = [];
        foreach ($canonicalToOriginals as $canonical => $originalSet) {
            $originals = array_keys($originalSet);
            if (count($originals) <= 1) {
                continue;
            }
            sort($originals);
            $collidingCanonicals[$canonical] = true;
            $collisions[] = [
                'canonical' => $canonical,
                'originals' => $originals,
            ];
        }

        $replacements = 0;
        $directivesChanged = 0;
        $postingsChanged = 0;
        $renameCounts = [];
        $skipped = [];
        $rewrittenLines = [];

        foreach ($lines as $lineIndex => $line) {
            $line = (string) $line;

            $directive = self::parseDirectiveLine($line);
            if ($directive !== null) {
                $meta = $directiveCandidates[$lineIndex] ?? null;
                if ($meta === null) {
                    $rewrittenLines[] = $line;

                    continue;
                }

                if ($meta['canonical'] === null) {
                    $skipped[] = [
                        'line' => $meta['line'],
                        'type' => 'directive',
                        'value' => $meta['original'],
                        'reason' => 'invalid-canonical-name',
                    ];
                    $rewrittenLines[] = $line;

                    continue;
                }

                if (isset($collidingCanonicals[$meta['canonical']])) {
                    $skipped[] = [
                        'line' => $meta['line'],
                        'type' => 'directive',
                        'value' => $meta['original'],
                        'reason' => 'collision',
                    ];
                    $rewrittenLines[] = $line;

                    continue;
                }

                if ($meta['original'] !== $meta['canonical']) {
                    $rewrittenLines[] = $directive['prefix'].$meta['canonical'].$directive['suffix'];
                    $replacements++;
                    $directivesChanged++;
                    $renameCounts[$meta['original'].'->'.$meta['canonical']] ??= [
                        'from' => $meta['original'],
                        'to' => $meta['canonical'],
                        'count' => 0,
                    ];
                    $renameCounts[$meta['original'].'->'.$meta['canonical']]['count']++;

                    continue;
                }

                $rewrittenLines[] = $line;

                continue;
            }

            $posting = self::parsePostingLine($line);
            if ($posting === null) {
                $rewrittenLines[] = $line;

                continue;
            }

            $canonical = self::canonicalizeAccountName($posting['account']);
            if ($canonical === null) {
                $skipped[] = [
                    'line' => $lineIndex + 1,
                    'type' => 'posting',
                    'value' => $posting['account'],
                    'reason' => 'invalid-canonical-name',
                ];
                $rewrittenLines[] = $line;

                continue;
            }

            if ($canonical !== $posting['account']) {
                $rewrittenLines[] = $posting['indent'].$canonical.$posting['tail'];
                $replacements++;
                $postingsChanged++;
                $renameCounts[$posting['account'].'->'.$canonical] ??= [
                    'from' => $posting['account'],
                    'to' => $canonical,
                    'count' => 0,
                ];
                $renameCounts[$posting['account'].'->'.$canonical]['count']++;

                continue;
            }

            $rewrittenLines[] = $line;
        }

        $renames = array_values($renameCounts);
        usort($renames, fn (array $a, array $b): int => strcmp($a['from'], $b['from']));

        return [
            'text' => implode("\n", $rewrittenLines),
            'summary' => [
                'changed' => $replacements > 0,
                'replacements' => $replacements,
                'directivesChanged' => $directivesChanged,
                'postingsChanged' => $postingsChanged,
                'renames' => $renames,
                'collisions' => $collisions,
                'skipped' => $skipped,
            ],
        ];
    }

    private static function parseDirectiveLine(string $line): ?array
    {
        if (! preg_match('/^(\s*account\s+)(.+?)(\s*(?:[;#].*)?)$/', $line, $m)) {
            return null;
        }

        $account = trim($m[2]);
        if ($account === '') {
            return null;
        }

        return [
            'prefix' => $m[1],
            'account' => $account,
            'suffix' => $m[3] ?? '',
        ];
    }

    private static function parsePostingLine(string $line): ?array
    {
        if (! preg_match('/^(\s+)(\S.*)$/', $line, $m)) {
            return null;
        }

        $indent = $m[1];
        $body = $m[2];

        if (preg_match('/^(.*?)(\s{2,}.*)$/', $body, $split)) {
            $candidate = trim($split[1]);
            $tail = $split[2];
        } elseif (preg_match('/^(.*?)(\t+.*)$/', $body, $split)) {
            $candidate = trim($split[1]);
            $tail = $split[2];
        } else {
            $candidate = trim($body);
            $tail = '';
        }

        if ($candidate === '' || str_starts_with($candidate, ';') || str_starts_with($candidate, '#')) {
            return null;
        }

        return [
            'indent' => $indent,
            'account' => $candidate,
            'tail' => $tail,
        ];
    }

    private static function canonicalizeAccountName(string $name): ?string
    {
        $rawSegments = explode(':', trim($name));
        if ($rawSegments === []) {
            return null;
        }

        $segments = [];
        foreach ($rawSegments as $segment) {
            $normalized = strtolower(trim($segment));
            $normalized = str_replace([' ', '_'], '-', $normalized);
            $normalized = preg_replace('/[^a-z0-9-]+/', '-', $normalized) ?? '';
            $normalized = preg_replace('/-+/', '-', $normalized) ?? '';
            $normalized = trim($normalized, '-');

            if ($normalized === '') {
                return null;
            }

            $segments[] = $normalized;
        }

        if (! in_array($segments[0], self::ROOTS, true)) {
            return null;
        }

        return implode(':', $segments);
    }
}
