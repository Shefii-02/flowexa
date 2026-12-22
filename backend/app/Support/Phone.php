<?php

namespace App\Support;

/**
 * One phone format for every lead channel: digits only, country code first, no "+" ("919876543210" — shown as +91 98765 43210).
 * A bare 10-digit number (what a website form, the lead API or a Meta form usually gives) gets the default country code (91),
 * so "9876543210", "09876543210", "+91 98765-43210" and "919876543210" are all the SAME customer.
 */
class Phone
{
    public const DEFAULT_CC = '91';

    public static function normalize(?string $raw, ?string $cc = null): string
    {
        $cc = preg_replace('/\D+/', '', (string) $cc) ?: self::DEFAULT_CC;
        $d  = preg_replace('/\D+/', '', (string) $raw);
        if ($d === '') { return ''; }
        if (str_starts_with($d, '00')) { $d = substr($d, 2); }                       // 0091… dialled form
        if (strlen($d) === 11 && $d[0] === '0') { $d = substr($d, 1); }              // 09876543210 trunk zero
        if (strlen($d) === 10) { $d = $cc . $d; }                                    // national number → add country code
        return $d;
    }

    /** Every spelling this number may already be stored under (for matching older rows). */
    public static function variants(?string $raw, ?string $cc = null): array
    {
        $cc    = preg_replace('/\D+/', '', (string) $cc) ?: self::DEFAULT_CC;
        $canon = self::normalize($raw, $cc);
        if ($canon === '') { return []; }
        $out = [$canon, '+' . $canon, preg_replace('/\D+/', '', (string) $raw)];
        if (str_starts_with($canon, $cc) && strlen($canon) - strlen($cc) === 10) {
            $national = substr($canon, strlen($cc));
            array_push($out, $national, '0' . $national, '+' . $cc . ' ' . $national);
        }
        return array_values(array_unique(array_filter($out)));
    }
}
