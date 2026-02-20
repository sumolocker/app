<?php

namespace App\Support;

class JournalDefaults
{
    public static function content(string $name): string
    {
        return <<<JOURNAL
            ; {$name} - SumoLocker journal
            ; Amounts: 100.00 GBP
            ; Common top-level accounts (optional): assets:  liabilities:  equity:  income:  expenses:

            commodity GBP
            D 1,000.00 GBP

            JOURNAL;
    }
}
