<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use App\Modules\Accounts\Support\AccountsService;
use App\Support\IntegrationStatus;
use App\Support\PlanLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /company/overview — the Company Admin home: ONE summary row per team (Sales, Marketing, HR, Accounts, Administrators), each with a few headline numbers and the view it opens.
 * Owner / company admin only. Each row runs on its own — a team whose tables are missing shows no numbers instead of breaking the page.
 */
class CompanyOverviewController extends Controller
{
    private function safe(callable $f, mixed $fallback = null): mixed { try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; } }
    private function has(string $t): bool { try { return Schema::hasTable($t); } catch (\Throwable) { return false; } }

    public function __invoke(AccountsService $acc): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless($u->isOwner() || $u->isSuperAdmin() || in_array('company_admin', $u->accessSectionKeys(), true), 403, 'Company admins only.');
        $cid = (int) $u->company_id; $today = Carbon::today(); $week = $today->copy()->subDays(6);
        $rows = [];

        // ── Sales: today's calls, new leads, conversions ──
        $rows[] = ['team' => 'sales', 'label' => 'Sales', 'icon' => '💼', 'metrics' => $this->safe(fn () => [
            ['label' => 'Calls today', 'value' => (int) DB::table('lead_activities')->where('company_id', $cid)->where('kind', 'call')->whereDate('happened_at', $today)->count()],
            ['label' => 'New leads today', 'value' => (int) DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->whereDate('created_at', $today)->count()],
            ['label' => 'Conversions today', 'value' => (int) DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->whereDate('enrolled_at', $today)->count(), 'tone' => 'good'],
            ['label' => 'Active leads', 'value' => (int) DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->whereNotIn('stage', ['enrolled', 'lost'])->count()],
        ], [])];

        // ── Marketing: messages, leads, ad spend (last 7 days) ──
        $rows[] = ['team' => 'marketing', 'label' => 'Marketing', 'icon' => '📣', 'period' => 'last 7 days', 'metrics' => $this->safe(fn () => [
            ['label' => 'Messages sent', 'value' => (int) DB::table('message_logs')->where('company_id', $cid)->where('direction', 'outbound')->where('created_at', '>=', $week)->count()],
            ['label' => 'Leads', 'value' => (int) DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->where('created_at', '>=', $week)->count()],
            ['label' => 'Ad spend', 'value' => $this->has('meta_insights') ? (float) DB::table('meta_insights')->where('company_id', $cid)->where('object_type', 'campaign')->whereDate('date', '>=', $week)->sum('spend') : 0, 'money' => true],
        ], [])];

        // ── HR: present, on leave, pending approvals ──
        $rows[] = ['team' => 'hr', 'label' => 'HR', 'icon' => '👥', 'metrics' => $this->safe(function () use ($cid, $today) {
            $att = fn () => DB::table('hr_attendance')->where('company_id', $cid)->whereDate('work_date', $today)->when(Schema::hasColumn('hr_attendance', 'is_test'), fn ($q) => $q->where('is_test', false));
            return [
                ['label' => 'Present today', 'value' => (int) $att()->whereNotNull('clock_in_at')->count(), 'tone' => 'good'],
                ['label' => 'On leave', 'value' => (int) DB::table('hr_leave_requests')->where('company_id', $cid)->where('status', 'approved')->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->count()],
                ['label' => 'Pending approvals', 'value' => (int) DB::table('hr_leave_requests')->where('company_id', $cid)->where('status', 'pending')->count() + (int) DB::table('hr_regularizations')->where('company_id', $cid)->where('status', 'pending')->count()
                    + (int) DB::table('hr_attendance')->where('company_id', $cid)->where('overtime_status', 'pending')->count(), 'tone' => 'warn'],
            ];
        }, [])];

        // ── Accounts: cash, receivables, profit this month ──
        $rows[] = ['team' => 'accounts', 'label' => 'Accounts', 'icon' => '🧾', 'period' => 'this month', 'metrics' => $this->safe(function () use ($acc, $cid, $today) {
            $acc->seedDefaults($cid);
            $d = $acc->dashboard($cid, $today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString());
            $open = app(\App\Modules\Accounts\Support\PaymentService::class)->documents($cid, 'receivable', ['status' => 'open'])['total_outstanding'];   // the same open-invoice figure as the Receivable page
            return [['label' => 'Cash & bank', 'value' => (float) $d['cash'] + (float) $d['bank'], 'money' => true], ['label' => 'Receivables', 'value' => (float) $open, 'money' => true],
                ['label' => $d['profit'] >= 0 ? 'Profit' : 'Loss', 'value' => abs((float) $d['profit']), 'money' => true, 'tone' => $d['profit'] >= 0 ? 'good' : 'bad']];
        }, [])];

        // ── Administrators: plan, seats, alerts ──
        $rows[] = ['team' => 'administrators', 'label' => 'Administrators', 'icon' => '🛡️', 'metrics' => $this->safe(function () use ($u, $cid, $today) {
            $company = $u->company()->with('plan')->first(); $usage = PlanLimits::usage($cid, $company?->plan);
            $days = $company?->plan_expires_at ? (int) $today->diffInDays(Carbon::parse($company->plan_expires_at), false) : null;
            $wallet = (float) (Wallet::where('company_id', $cid)->value('balance') ?? 0);
            $failed = $this->has('login_events') ? (int) DB::table('login_events')->where('company_id', $cid)->where('success', false)->where('created_at', '>=', now()->subDay())->count() : 0;
            $integErr = count(array_filter(IntegrationStatus::tiles($cid), fn ($t) => $t['status'] === 'error'));
            $alerts = (int) ($days !== null && $days <= 14) + (int) ($usage['roles']['exceeded'] ?? false) + (int) ($usage['users']['exceeded'] ?? false) + (int) ($wallet < 500) + (int) ($failed >= 5) + $integErr;
            return [['label' => 'Plan', 'value' => $company?->plan?->name ?? '—', 'sub' => $days === null ? null : ($days < 0 ? 'expired' : "ends in {$days} days"), 'tone' => ($days !== null && $days <= 14) ? 'warn' : null],
                ['label' => 'Seats', 'value' => ($usage['users']['used'] ?? 0) . (isset($usage['users']['limit']) ? ' / ' . $usage['users']['limit'] : '')],
                ['label' => 'Alerts', 'value' => $alerts, 'tone' => $alerts ? 'warn' : 'good']];
        }, [])];

        return response()->json(['data' => $rows]);
    }
}
