<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\MarketingAccessAudit;
use App\Models\Wallet;
use App\Support\PlanLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /admin/overview — the Admin Home in one call: plan / seats / wallet / channel health, user KPIs, a "needs attention" list (each item says where to fix it),
 * who signed in lately, seat and licence usage, roles (with a warning on over-powered ones), integration status, recent audit events, a 30-day logins chart and billing.
 * Every block runs on its own — a missing table leaves that block empty instead of breaking the page.
 */
class AdminOverviewController extends AdminController
{
    private function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    private function has(string $t): bool { try { return Schema::hasTable($t); } catch (\Throwable) { return false; } }

    public function __invoke(): JsonResponse
    {
        $this->admin();
        $u = auth()->user(); $cid = $this->cid();
        $company = $u->company()->with('plan')->first(); $plan = $company?->plan;
        $today = Carbon::today(); $now = now();

        $users = DB::table('users')->where('company_id', $cid);
        $total = (int) (clone $users)->where('is_active', true)->count();
        $usage = $this->safe(fn () => PlanLimits::usage($cid, $plan), []);
        $lim = fn (string $k) => isset($usage[$k]) ? ['used' => $usage[$k]['used'], 'limit' => $usage[$k]['limit'], 'percent' => $usage[$k]['percent']] : ['used' => 0, 'limit' => null, 'percent' => null];

        // ── health strip ──
        $daysLeft = $company?->plan_expires_at ? (int) $today->diffInDays(Carbon::parse($company->plan_expires_at), false) : null;
        $storageUsed = (int) ($company->storage_used_bytes ?? 0); $storageLimit = (int) ($company->storage_limit_bytes ?? 0) ?: ($plan?->max_media_storage_mb ? (int) $plan->max_media_storage_mb * 1048576 : 0);
        $wallet = $this->safe(fn () => Wallet::where('company_id', $cid)->first(), null);
        $sess = $this->has('openwa_sessions') ? $this->safe(fn () => DB::table('openwa_sessions')->where('company_id', $cid)->selectRaw("COUNT(*) t, SUM(LOWER(status) = 'ready') r")->first(), null) : null;
        $nums = $this->has('wa_phone_numbers') ? $this->safe(fn () => DB::table('wa_phone_numbers')->where('company_id', $cid)->selectRaw('COUNT(*) t, SUM(is_active = 1 AND last_error IS NULL) r')->first(), null) : null;
        $social = $this->has('instagram_accounts') ? $this->safe(fn () => DB::table('instagram_accounts')->where('company_id', $cid)->whereNull('deleted_at')->selectRaw("COUNT(*) t, SUM(is_active = 1 AND (token_expires_at IS NULL OR token_expires_at > NOW())) r")->first(), null) : null;
        $health = [
            'plan' => ['name' => $plan?->name, 'ends_in_days' => $daysLeft, 'ends_on' => $company?->plan_expires_at ? Carbon::parse($company->plan_expires_at)->toDateString() : null],
            'seats' => $lim('users'), 'roles' => $lim('roles'),
            'storage' => ['used_bytes' => $storageUsed, 'limit_bytes' => $storageLimit ?: null],
            'wallet' => (float) ($wallet->balance ?? 0),
            'channels' => ['wa_chat' => ['total' => (int) ($sess->t ?? 0), 'ready' => (int) ($sess->r ?? 0)], 'wa_cloud' => ['total' => (int) ($nums->t ?? 0), 'ready' => (int) ($nums->r ?? 0)], 'social' => ['total' => (int) ($social->t ?? 0), 'ready' => (int) ($social->r ?? 0)]],
        ];

        // ── KPIs ──
        $loginToday = $this->has('login_events') ? (int) $this->safe(fn () => DB::table('login_events')->where('company_id', $cid)->where('success', true)->whereDate('created_at', $today)->distinct()->count('user_id'), 0) : 0;
        $failed24 = $this->has('login_events') ? (int) $this->safe(fn () => DB::table('login_events')->where('company_id', $cid)->where('success', false)->where('created_at', '>=', $now->copy()->subDay())->count(), 0) : 0;
        $noLogin7 = (int) (clone $users)->where('is_active', true)->where(fn ($q) => $q->whereNull('last_login_at')->orWhere('last_login_at', '<', $now->copy()->subDays(7)))->count();
        $maxDev = (int) ($company->max_devices_per_user ?? 0);
        $devices = $this->has('user_devices') ? (int) $this->safe(fn () => DB::table('user_devices')->where('company_id', $cid)->whereNull('revoked_at')->count(), 0) : 0;
        $atLimit = ($this->has('user_devices') && $maxDev > 0) ? (int) $this->safe(fn () => DB::table('user_devices')->where('company_id', $cid)->whereNull('revoked_at')->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [$maxDev])->get(['user_id'])->count(), 0) : 0;

        // ── integrations board ──
        $integrations = $this->integrations($cid, $plan);
        $integErrors = count(array_filter($integrations, fn ($i) => $i['status'] === 'error'));

        // ── people + roles ──
        $recent = $this->safe(fn () => DB::table('users as u')->leftJoin('roles as r', 'r.id', '=', 'u.role_id')->where('u.company_id', $cid)->orderByRaw('u.last_login_at IS NULL')->orderByDesc('u.last_login_at')->limit(12)
            ->get(['u.id', 'u.name', 'u.is_active', 'u.last_login_at', 'r.name as role'])->map(function ($x) use ($cid) {
                $dev = $this->has('user_devices') ? DB::table('user_devices')->where('user_id', $x->id)->whereNull('revoked_at')->orderByDesc('last_active_at')->value('platform') : null;
                return ['id' => $x->id, 'name' => $x->name, 'role' => $x->role, 'last_login_at' => $x->last_login_at, 'device' => $dev ? (str_contains(strtolower($dev), 'web') || $dev === 'browser' ? 'web' : 'app') : 'web', 'active' => (bool) $x->is_active];
            })->all(), []);
        $roles = $this->safe(fn () => DB::table('roles')->where('company_id', $cid)->orderBy('name')->get(['id', 'name', 'label', 'permissions'])->map(function ($r) use ($cid) {
            $perms = (array) json_decode($r->permissions ?? '[]', true);
            $manage = count(array_filter($perms, fn ($p) => str_ends_with((string) $p, '.manage')));
            $mk = array_values(array_intersect(MarketingAccessAudit::MARKETING_MANAGE, $perms));
            $warn = null;
            if (preg_match('/sales/i', $r->name) && $mk) { $warn = 'A sales role that can manage marketing tools: ' . implode(', ', $mk); }
            elseif ($manage >= 12) { $warn = "Can manage {$manage} areas — check this is intended"; }
            return ['id' => $r->id, 'name' => $r->label ?: $r->name, 'members' => (int) DB::table('users')->where('company_id', $cid)->where('role_id', $r->id)->where('is_active', true)->count(), 'manage_areas' => $manage, 'warning' => $warn];
        })->all(), []);

        // ── needs attention (each links to where it is fixed) ──
        $needs = [];
        $add = function (string $key, string $text, string $to, string $tone = 'amber') use (&$needs) { $needs[] = compact('key', 'text', 'to', 'tone'); };   // by reference: an arrow fn would edit a copy
        if ($daysLeft !== null && $daysLeft <= 14) { $add('plan', $daysLeft < 0 ? 'Your plan has expired' : "Renew the plan before " . Carbon::parse($company->plan_expires_at)->format('d M') . " ({$daysLeft} days left)", '/plan-purchase', $daysLeft <= 3 ? 'red' : 'amber'); }
        if (($usage['roles']['exceeded'] ?? false)) { $add('roles', 'Role limit reached (' . $usage['roles']['used'] . ' / ' . $usage['roles']['limit'] . ')', '/staff/roles', 'red'); }
        if (($usage['users']['exceeded'] ?? false)) { $add('seats', 'All staff seats are used', '/plan-purchase', 'red'); }
        if ($atLimit > 0) { $add('devices', "{$atLimit} " . ($atLimit === 1 ? 'person is' : 'people are') . " at the linked-device limit", '/staff/access'); }
        $noRole = (int) (clone $users)->where('is_active', true)->whereNull('role_id')->count();
        $noDept = (int) (clone $users)->where('is_active', true)->where(fn ($q) => $q->whereNull('department')->orWhere('department', ''))->count();
        if ($noRole > 0) { $add('no_role', "{$noRole} staff without a role", '/staff/index'); }
        if ($noDept > 0) { $add('no_dept', "{$noDept} staff without a department", '/admin/org'); }
        $noPhone = (int) (clone $users)->where('is_active', true)->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', ''))->count();
        if ($noPhone > 0) { $add('no_phone', "{$noPhone} users have no mobile number", '/staff/index'); }
        foreach ($integrations as $i) { if ($i['status'] === 'error') { $add('integration_' . $i['key'], $i['label'] . ': ' . ($i['detail'] ?: 'needs reconnecting'), $i['to'], 'red'); } }
        if ($health['wallet'] < 500) { $add('wallet', 'Low wallet balance (' . (int) $health['wallet'] . ' messages)', '/plan-purchase?section=wallet', $health['wallet'] <= 0 ? 'red' : 'amber'); }
        if ($failed24 >= 5) { $add('failed_logins', "{$failed24} failed sign-ins in the last 24 hours", '/admin/logins', 'red'); }
        foreach ($roles as $r) { if ($r['warning']) { $add('role_' . $r['id'], $r['name'] . ': ' . $r['warning'], '/staff/roles', 'amber'); } }

        // ── logins chart (30 days) ──
        $chart = [];
        if ($this->has('login_events')) {
            $rows = $this->safe(fn () => DB::table('login_events')->where('company_id', $cid)->whereDate('created_at', '>=', $today->copy()->subDays(29))
                ->selectRaw("DATE(created_at) d, SUM(success = 1 AND channel = 'web') web, SUM(success = 1 AND channel = 'mobile') mobile, SUM(success = 0) failed")->groupBy('d')->get()->keyBy(fn ($r) => Carbon::parse($r->d)->toDateString()), collect());
            for ($i = 29; $i >= 0; $i--) { $d = $today->copy()->subDays($i)->toDateString(); $r = $rows[$d] ?? null; $chart[] = ['date' => $d, 'web' => (int) ($r->web ?? 0), 'mobile' => (int) ($r->mobile ?? 0), 'failed' => (int) ($r->failed ?? 0)]; }
        }

        // ── billing ──
        $lastPay = $this->has('payment_orders') ? $this->safe(fn () => DB::table('payment_orders')->where('company_id', $cid)->where('status', 'paid')->orderByDesc('paid_at')->first(['amount', 'purpose', 'paid_at']), null) : null;
        $walletUse = $this->has('wallet_transactions') ? $this->safe(fn () => (int) DB::table('wallet_transactions')->where('company_id', $cid)->where('type', 'debit')->where('created_at', '>=', $now->copy()->subDays(30))->sum('amount'), 0) : 0;

        return response()->json([
            'health' => $health,
            'kpis' => ['active_today' => max($loginToday, 0), 'total_users' => $total, 'new_this_month' => (int) (clone $users)->where('created_at', '>=', $now->copy()->startOfMonth())->count(),
                'no_login_7d' => $noLogin7, 'devices' => $devices, 'devices_max_per_user' => $maxDev ?: null, 'failed_logins_24h' => $failed24, 'integration_errors' => $integErrors],
            'needs' => $needs,
            'users' => $recent,
            'usage' => array_values(array_filter([$lim('users') + ['label' => 'Staff users', 'key' => 'users'], $lim('roles') + ['label' => 'Roles', 'key' => 'roles'], $lim('wa_sessions') + ['label' => 'WhatsApp sessions', 'key' => 'wa_sessions'],
                $lim('phone_numbers') + ['label' => 'Cloud numbers', 'key' => 'phone_numbers'], ['label' => 'Storage', 'key' => 'storage', 'used' => $storageUsed, 'limit' => $storageLimit ?: null, 'percent' => $storageLimit ? min(100, (int) round($storageUsed / $storageLimit * 100)) : null, 'unit' => 'bytes']])),
            'roles' => $roles, 'integrations' => $integrations,
            'audit' => $this->has('audit_logs') ? $this->safe(fn () => DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')->where('a.company_id', $cid)->orderByDesc('a.id')->limit(10)->get(['a.module', 'a.action', 'a.summary', 'a.created_at', 'u.name as user'])->all(), []) : [],
            'logins' => $chart,
            'billing' => ['renews_on' => $health['plan']['ends_on'], 'plan_price' => $plan?->price, 'last_payment' => $lastPay ? ['amount' => (float) $lastPay->amount, 'purpose' => $lastPay->purpose, 'at' => $lastPay->paid_at] : null, 'wallet_used_30d' => $walletUse, 'wallet' => $health['wallet']],
        ]);
    }

    /** One tile per integration: connected / error / not connected, the last sync, and where to fix it. */
    private function integrations(int $cid, ?object $plan): array
    {
        $tiles = [];
        $g = $this->has('google_integrations') ? $this->safe(fn () => DB::table('google_integrations')->where('company_id', $cid)->first(), null) : null;
        foreach ([['google_sheets', 'Google Sheets', '/settings/integrations/google-sheets'], ['google_drive', 'Google Drive', '/settings/integrations/drive'], ['google_calendar', 'Google Calendar', '/settings/integrations/calendar']] as [$k, $label, $to]) {
            $tiles[] = $g ? ['key' => $k, 'label' => $label, 'to' => $to, 'status' => ($g->last_error || !$g->is_active || ($g->token_expires_at && Carbon::parse($g->token_expires_at)->isPast() && !$g->refresh_token)) ? 'error' : 'connected', 'detail' => $g->last_error ?: ($g->google_email ?? null), 'last_sync' => $g->updated_at]
                : ['key' => $k, 'label' => $label, 'to' => $to, 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        }
        $e = $this->has('email_integrations') ? $this->safe(fn () => DB::table('email_integrations')->where('company_id', $cid)->first(), null) : null;
        $tiles[] = $e ? ['key' => 'email', 'label' => 'Email (SMTP)', 'to' => '/settings/integrations/email', 'status' => ($e->last_error || !$e->is_active || !$e->is_verified) ? 'error' : 'connected', 'detail' => $e->last_error ?: $e->from_email, 'last_sync' => $e->last_verified_at]
            : ['key' => 'email', 'label' => 'Email (SMTP)', 'to' => '/settings/integrations/email', 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        $m = $this->has('meta_ad_accounts') ? $this->safe(fn () => DB::table('meta_ad_accounts')->where('company_id', $cid)->whereNull('deleted_at')->orderByDesc('is_default')->first(), null) : null;
        $tiles[] = $m ? ['key' => 'meta', 'label' => 'Meta Ads', 'to' => '/meta-ads/accounts', 'status' => (!$m->is_active || ($m->token_expires_at && Carbon::parse($m->token_expires_at)->isPast())) ? 'error' : 'connected', 'detail' => ($m->token_expires_at && Carbon::parse($m->token_expires_at)->isPast()) ? 'Access token expired' : $m->ad_account_name, 'last_sync' => $m->last_synced_at]
            : ['key' => 'meta', 'label' => 'Meta Ads', 'to' => '/meta-ads/accounts', 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        $w = $this->has('wa_phone_numbers') ? $this->safe(fn () => DB::table('wa_phone_numbers')->where('company_id', $cid)->orderByDesc('is_default')->first(), null) : null;
        $tiles[] = $w ? ['key' => 'whatsapp', 'label' => 'WhatsApp Cloud', 'to' => '/wa-cloud/phone-numbers', 'status' => (!$w->is_active || $w->last_error) ? 'error' : 'connected', 'detail' => $w->last_error ?: $w->display_number, 'last_sync' => $w->last_verified_at]
            : ['key' => 'whatsapp', 'label' => 'WhatsApp Cloud', 'to' => '/wa-cloud/phone-numbers', 'status' => 'not_connected', 'detail' => null, 'last_sync' => null];
        return $tiles;
    }
}
