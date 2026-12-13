<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Standard base64 (A–Z, a–z, 0–9, +, /, padding), as produced by the browser for
 * keys and encrypted data in messaging.
 */
class Base64String implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $value)
            || strlen($value) % 4 !== 0 || base64_decode($value, true) === false) {
            $fail('The :attribute must be base64 encoded.');
        }
    }
}
