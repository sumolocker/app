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

            ; Force this root-based Account Schema for consistency.
            account assets       ; type: A
            account liabilities  ; type: L
            account equity       ; type: E
            account income       ; type: R
            account expenses     ; type: X

            ; SumoLockers is strict with account names.
            ; Lowercase letters, numbers, and hyphens only. No other characters.
            ; Example: assets:bank-account
            JOURNAL;
    }
}
