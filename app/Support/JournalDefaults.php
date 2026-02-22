<?php

namespace App\Support;

class JournalDefaults
{
    public static function content(string $name): string
    {
        $safe = preg_replace('/[\r\n\x00-\x1f\x7f]/', '', $name);

        return <<<JOURNAL
            ; {$safe} - SumoLocker journal
            ; Amounts: 100.00 GBP

            commodity GBP
            D 1,000.00 GBP

            ; Accounts
            account assets
            account liabilities
            account equity
            account income
            account expenses

            JOURNAL;
    }
}
