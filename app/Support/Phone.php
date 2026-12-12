<?php

namespace App\Support;

/**
 * Bangladeshi mobile numbers (backend plan §1.5). Stored as E.164: +8801XXXXXXXXX.
 */
class Phone
{
    /** The stored format: +880, then 1, an operator digit 3–9 and 8 more digits. */
    public const PATTERN = '/^\+8801[3-9]\d{8}$/';

    /**
     * Normalise the usual ways of writing a number to +8801XXXXXXXXX:
     * "01712-345678", "8801712345678", "+880 1712 345678", "1712345678".
     * Anything else is returned trimmed and unchanged, so validation can reject it.
     */
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $phone);

        return match (true) {
            strlen($digits) === 13 && str_starts_with($digits, '8801') => '+'.$digits,
            strlen($digits) === 11 && str_starts_with($digits, '01') => '+88'.$digits,
            strlen($digits) === 10 && str_starts_with($digits, '1') => '+880'.$digits,
            default => trim($phone),
        };
    }

    public static function isValid(?string $phone): bool
    {
        return $phone !== null && preg_match(self::PATTERN, $phone) === 1;
    }
}
