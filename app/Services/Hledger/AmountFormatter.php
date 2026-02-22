<?php

namespace App\Services\Hledger;

class AmountFormatter
{
    public function formatQuantity(array $q): string
    {
        $places = is_int($q['decimalPlaces'] ?? null) ? $q['decimalPlaces'] : 2;

        if (isset($q['floatingPoint']) && is_numeric($q['floatingPoint'])) {
            return number_format((float) $q['floatingPoint'], $places, '.', ',');
        }

        $mantissa = is_int($q['decimalMantissa'] ?? null) ? $q['decimalMantissa'] : 0;

        return $places > 0
            ? number_format($mantissa / pow(10, $places), $places, '.', ',')
            : (string) $mantissa;
    }

    public function formatAmountObjects(array $amounts): string
    {
        $parts = [];

        foreach ($amounts as $a) {
            if (! is_array($a)) {
                continue;
            }

            $commodity = is_string($a['acommodity'] ?? null) ? $a['acommodity'] : '';
            $q = $a['aquantity'] ?? null;

            if (! is_array($q)) {
                continue;
            }

            $value = $this->formatQuantity($q);
            $side = $a['astyle']['ascommodityside'] ?? 'L';
            $space = ! empty($a['astyle']['ascommodityspaced']) ? ' ' : '';

            $parts[] = $side === 'L'
                ? $commodity.$space.$value
                : $value.$space.$commodity;
        }

        return implode(', ', $parts);
    }

    public function formatScalarAmount(
        float $value,
        string $commodity,
        string $side = 'R',
        bool $spaced = true,
        int $decimals = 2,
    ): string {
        $number = number_format($value, $decimals, '.', ',');

        if ($commodity === '') {
            return $number;
        }

        $gap = $spaced ? ' ' : '';

        return $side === 'L'
            ? $commodity.$gap.$number
            : $number.$gap.$commodity;
    }

    /**
     * @return array{amount: string, amountValue: float, commodity: string, side: string, spaced: bool, decimals: int}
     */
    public function extractAmountDetail(array $amounts): array
    {
        $formatted = $this->formatAmountObjects($amounts);
        $first = $amounts[0] ?? null;

        if (! is_array($first)) {
            return ['amount' => $formatted, 'amountValue' => 0.0, 'commodity' => '', 'side' => 'R', 'spaced' => true, 'decimals' => 2];
        }

        $commodity = is_string($first['acommodity'] ?? null) ? $first['acommodity'] : '';
        $q = $first['aquantity'] ?? null;
        $value = 0.0;
        $decimals = 2;

        if (is_array($q)) {
            $decimals = is_int($q['decimalPlaces'] ?? null) ? $q['decimalPlaces'] : 2;

            if (isset($q['floatingPoint']) && is_numeric($q['floatingPoint'])) {
                $value = (float) $q['floatingPoint'];
            } elseif (is_int($q['decimalMantissa'] ?? null)) {
                $value = $decimals > 0 ? $q['decimalMantissa'] / pow(10, $decimals) : (float) $q['decimalMantissa'];
            }
        }

        $style = is_array($first['astyle'] ?? null) ? $first['astyle'] : [];
        $side = ($style['ascommodityside'] ?? 'R');
        $spaced = ! empty($style['ascommodityspaced']);

        return [
            'amount' => $formatted,
            'amountValue' => $value,
            'commodity' => $commodity,
            'side' => $side,
            'spaced' => $spaced,
            'decimals' => $decimals,
        ];
    }

    public function parseAmountValue(string $amount): float
    {
        if (preg_match('/(-?[\d,]+\.?\d*)/', $amount, $m)) {
            return (float) str_replace(',', '', $m[1]);
        }

        return 0.0;
    }

    public function parseAmountCommodity(string $amount): string
    {
        if (preg_match('/[A-Za-z£€$¥]+/', $amount, $m)) {
            return $m[0];
        }

        return '';
    }

    public function cleanAccountName(string $name): string
    {
        $cleaned = preg_replace('/\s+[-\d][\d,.]*\s*[A-Za-z£€$¥]*\s*$/', '', $name);

        return $cleaned !== null ? trim($cleaned) : trim($name);
    }
}
