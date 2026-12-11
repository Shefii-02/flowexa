<?php

namespace App\Support;

use App\Models\Company;

/**
 * A company's security settings (stored on companies.security_policy): minimum password length / complexity, an optional IP allowlist and an idle
 * session limit. "Require 2FA for admins" is stored for when two-factor sign-in exists — nothing enforces it yet.
 */
class SecurityPolicy
{
    public const DEFAULTS = ['require_2fa_admins' => false, 'min_password_length' => 8, 'require_password_complexity' => false, 'session_timeout_minutes' => null, 'ip_allowlist' => []];

    private static array $memo = [];

    public static function forCompany(Company|int|null $company): array
    {
        if (!$company) { return self::DEFAULTS; }
        $id = $company instanceof Company ? (int) $company->id : (int) $company;
        if (isset(self::$memo[$id])) { return self::$memo[$id]; }
        $raw = $company instanceof Company ? $company->security_policy : Company::whereKey($id)->value('security_policy');
        $raw = is_string($raw) ? json_decode($raw, true) : $raw;
        return self::$memo[$id] = array_merge(self::DEFAULTS, array_intersect_key((array) $raw, self::DEFAULTS));
    }

    public static function forget(): void { self::$memo = []; }

    /** Why this password is too weak under the company's policy, or null when it is fine. */
    public static function passwordProblem(Company|int|null $company, string $password): ?string
    {
        $p = self::forCompany($company);
        if (mb_strlen($password) < (int) $p['min_password_length']) { return "Password must be at least {$p['min_password_length']} characters."; }
        if ($p['require_password_complexity'] && !(preg_match('/[a-z]/', $password) && preg_match('/[A-Z]/', $password) && preg_match('/\d/', $password) && preg_match('/[^A-Za-z0-9]/', $password))) {
            return 'Password needs an upper-case letter, a lower-case letter, a number and a symbol.';
        }
        return null;
    }

    /** True when the allowlist is empty or the IP matches an entry (exact IPv4/IPv6, or an IPv4 CIDR like 203.0.113.0/24). */
    public static function ipAllowed(Company|int|null $company, ?string $ip): bool
    {
        $list = (array) (self::forCompany($company)['ip_allowlist'] ?? []);
        if (!$list) { return true; }
        if (!$ip) { return false; }
        foreach ($list as $entry) {
            $entry = trim((string) $entry);
            if ($entry === $ip) { return true; }
            if (str_contains($entry, '/') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                [$net, $bits] = explode('/', $entry, 2); $bits = (int) $bits;
                if ($bits >= 0 && $bits <= 32 && filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
                    if ((ip2long($ip) & $mask) === (ip2long($net) & $mask)) { return true; }
                }
            }
        }
        return false;
    }
}
