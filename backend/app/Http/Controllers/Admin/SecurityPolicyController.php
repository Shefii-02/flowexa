<?php

namespace App\Http\Controllers\Admin;

use App\Support\AuditLog;
use App\Support\SecurityPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** GET / PUT /admin/security-policy — password rules, session timeout and an optional IP allowlist. Admins only. */
class SecurityPolicyController extends AdminController
{
    public function show(): JsonResponse
    {
        $this->admin();
        return response()->json(['data' => SecurityPolicy::forCompany(auth()->user()->company), 'your_ip' => request()->ip(), 'enforced' => ['require_2fa_admins' => false]]);
    }

    public function update(Request $r): JsonResponse
    {
        $this->admin();
        $d = $r->validate([
            'require_2fa_admins' => 'boolean', 'min_password_length' => 'integer|min:8|max:64', 'require_password_complexity' => 'boolean',
            'session_timeout_minutes' => 'nullable|integer|min:15|max:43200', 'ip_allowlist' => 'nullable|array|max:50', 'ip_allowlist.*' => ['string', 'max:50', 'regex:/^[0-9a-fA-F:.]+(\/\d{1,2})?$/'],
        ], ['ip_allowlist.*.regex' => 'Enter an IP address (203.0.113.7) or a range (203.0.113.0/24).']);
        $d['ip_allowlist'] = array_values(array_unique(array_map('trim', (array) ($d['ip_allowlist'] ?? []))));

        // never lock the person saving this out: their own address must be allowed
        $company = auth()->user()->company;
        if ($d['ip_allowlist']) {
            $company->security_policy = array_merge(SecurityPolicy::DEFAULTS, ['ip_allowlist' => $d['ip_allowlist']]); SecurityPolicy::forget();
            $ok = SecurityPolicy::ipAllowed($company, $r->ip());
            SecurityPolicy::forget();
            if (!$ok) { throw ValidationException::withMessages(['ip_allowlist' => 'Your own address (' . $r->ip() . ') is not in this list — you would be locked out. Add it first.']); }
        }

        $company = auth()->user()->company()->first();
        $before = SecurityPolicy::forCompany($company);
        $company->update(['security_policy' => $d]);
        SecurityPolicy::forget();
        $changed = array_keys(array_filter($d, fn ($v, $k) => ($before[$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH));
        AuditLog::record('security', 'updated', 'Security policy changed' . ($changed ? ': ' . implode(', ', $changed) : ''), ['changed' => $changed]);
        return response()->json(['data' => SecurityPolicy::forCompany($company), 'message' => 'Security policy saved.']);
    }
}
