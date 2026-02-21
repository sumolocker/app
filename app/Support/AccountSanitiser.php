<?php

namespace App\Support;

use InvalidArgumentException;

class AccountSanitiser
{
    public const VALID_TYPES = ['assets', 'liabilities', 'equity', 'income', 'expenses'];

    public const FULL_NAME_PATTERN = '/^(assets|liabilities|equity|income|expenses):[a-z0-9-]+(:[a-z0-9-]+)*$/';

    public static function sanitise(string $input): string
    {
        $s = mb_strtolower(trim($input));
        $s = preg_replace('/\s+/', '-', $s);
        $s = preg_replace('/[^a-z0-9:\-]/', '', $s);
        $s = preg_replace('/:{2,}/', ':', $s);
        $s = trim($s, ':');

        return $s;
    }

    public static function buildFullName(string $type, string $path): string
    {
        if (! in_array($type, self::VALID_TYPES, true)) {
            throw new InvalidArgumentException("Invalid account type: {$type}");
        }

        $sanitised = self::sanitise($path);

        if ($sanitised === '') {
            throw new InvalidArgumentException('Account path is empty after sanitising.');
        }

        $fullName = $type . ':' . $sanitised;

        if (! preg_match(self::FULL_NAME_PATTERN, $fullName)) {
            throw new InvalidArgumentException("Invalid account name: {$fullName}");
        }

        return $fullName;
    }
}
