<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

final class Money
{
    /**
     * Euros as typed in Spain → cents, or null if invalid:
     * "500", "350,50", "1.200", "1.200,00", "1200.50".
     */
    public static function parseEuros(mixed $value): ?int
    {
        $s = str_replace([' ', "\u{00A0}", '€'], '', trim((string) $value));

        if (str_contains($s, ',')) {
            // Spanish: dots group thousands, the comma is the decimal mark.
            if (preg_match('/^\d{1,3}(\.\d{3})*,\d{1,2}$|^\d+,\d{1,2}$/', $s) !== 1) {
                return null;
            }
            $s = str_replace(['.', ','], ['', '.'], $s);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s) === 1) {
            // "1.200" / "12.345.678": dots as thousands, no decimals.
            $s = str_replace('.', '', $s);
        }

        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $s) !== 1) {
            return null;
        }

        return (int) round(((float) $s) * 100);
    }
}
