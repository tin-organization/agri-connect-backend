<?php

namespace App\Support;

use RuntimeException;

/**
 * Helpers for national ID numbers (backend plan §1.2, BE-1.2.3).
 * The plain NID is never stored or returned; only the encrypted value, its hash and the last 4 digits.
 */
class Nid
{
    public const MASK_CHAR = '•';

    /** Digits only ("1234-567 890" → "1234567890"). */
    public static function normalize(?string $nid): string
    {
        return preg_replace('/\D/', '', (string) $nid);
    }

    /** True when the normalised NID has one of the allowed lengths (config profile.nid.lengths). */
    public static function isValid(?string $nid): bool
    {
        return in_array(strlen(static::normalize($nid)), config('profile.nid.lengths'), true);
    }

    /** HMAC-SHA256 of the normalised NID, used for uniqueness checks and lookups. */
    public static function hash(string $nid): string
    {
        return hash_hmac('sha256', static::normalize($nid), static::key());
    }

    public static function last4(string $nid): string
    {
        return substr(static::normalize($nid), -4);
    }

    /** "•••••••••1234". Null when there is no NID. */
    public static function mask(?string $last4): ?string
    {
        if ($last4 === null || $last4 === '') {
            return null;
        }

        return str_repeat(self::MASK_CHAR, 9) . $last4;
    }

    private static function key(): string
    {
        $key = (string) config('profile.nid.hash_key');

        if ($key === '') {
            throw new RuntimeException('NID_HASH_KEY is not set. Add it to .env (see .env.example).');
        }

        return str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
    }
}
