<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

final class Money
{
    /**
     * "1.234,56" / "1234.56" / "500" (euros) → cents, or null if invalid.
     * With a comma present, dots are thousands separators.
     */
    public static function parseEuros(mixed $value): ?int
    {
        $s = trim((string) $value);
        $s = str_contains($s, ',') ? str_replace(['.', ','], ['', '.'], $s) : $s;
        $s = str_replace([' ', '€'], '', $s);

        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $s) !== 1) {
            return null;
        }

        return (int) round(((float) $s) * 100);
    }
}
