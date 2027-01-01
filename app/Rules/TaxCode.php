<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Controllo formale del codice fiscale italiano: dice se è scritto bene, non se esiste. */
class TaxCode implements ValidationRule
{
    // Valori dei caratteri in posizione dispari, da 0-9 e A-Z (D.M. 23 dicembre 1976).
    private const ODD = [
        '0' => 1, '1' => 0, '2' => 5, '3' => 7, '4' => 9, '5' => 13, '6' => 15, '7' => 17, '8' => 19, '9' => 21,
        'A' => 1, 'B' => 0, 'C' => 5, 'D' => 7, 'E' => 9, 'F' => 13, 'G' => 15, 'H' => 17, 'I' => 19, 'J' => 21,
        'K' => 2, 'L' => 4, 'M' => 18, 'N' => 20, 'O' => 11, 'P' => 3, 'Q' => 6, 'R' => 8, 'S' => 12, 'T' => 14,
        'U' => 16, 'V' => 10, 'W' => 22, 'X' => 25, 'Y' => 24, 'Z' => 23,
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! (self::isPerson($value) || self::isNumeric($value))) {
            $fail('Il codice fiscale non è corretto.');
        }
    }

    private static function isPerson(string $code): bool
    {
        // Le lettere L-V al posto delle cifre distinguono due persone con lo stesso codice.
        $digit = '[0-9LMNPQRSTUV]';

        if (! preg_match("/^[A-Z]{6}$digit{2}[A-Z]$digit{2}[A-Z]$digit{3}[A-Z]$/D", $code)) {
            return false;
        }

        $sum = 0;

        foreach (str_split(substr($code, 0, 15)) as $i => $char) {
            $sum += $i % 2 === 0 ? self::ODD[$char] : (is_numeric($char) ? (int) $char : ord($char) - 65);
        }

        return $code[15] === chr(65 + $sum % 26);
    }

    /** Enti e aziende: undici cifre, come la partita IVA. */
    private static function isNumeric(string $code): bool
    {
        if (! preg_match('/^\d{11}$/D', $code)) {
            return false;
        }

        $sum = 0;

        foreach (str_split($code) as $i => $digit) {
            $double = (int) $digit * ($i % 2 + 1);
            $sum += $double > 9 ? $double - 9 : $double;
        }

        return $sum % 10 === 0;
    }
}
