<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A GST rate that actually exists in India's slabs — 17 (or 4.3) is a typo, not a rate. */
class GstRate implements ValidationRule
{
    public const SLABS = [0, 0.1, 0.25, 1, 1.5, 3, 5, 6, 7.5, 12, 18, 28, 40];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') { return; }
        if (!is_numeric($value)) { $fail('The GST rate must be a number.'); return; }
        foreach (self::SLABS as $s) {
            if (abs((float) $value - $s) < 0.0001) { return; }
        }
        $fail('GST rate must be one of ' . implode('%, ', self::SLABS) . '%.');
    }
}
