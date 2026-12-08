<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number as people type it: digits with an optional leading +, and spaces / dashes / dots / brackets for readability.
 * Letters or other symbols are an error (never silently stripped — "abc123" must not become "123"), and the digits must be a
 * plausible length (7–15, the E.164 maximum).
 */
class PhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $v = trim((string) $value);
        if (!preg_match('/^\+?[0-9\s().\-]+$/', $v)) {
            $fail('The phone number may contain only digits (and + - ( ) spaces).');
            return;
        }
        $len = strlen(preg_replace('/\D/', '', $v));
        if ($len < 7 || $len > 15) {
            $fail('The phone number must have 7 to 15 digits.');
        }
    }
}
