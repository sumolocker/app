<?php

namespace App\Services\Hledger;

use Symfony\Component\Process\Process;

class HledgerRunner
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
    public function run(array $args): array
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
}
