<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ListingSale;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendanceService;
use App\Modules\Hr\Support\SalesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class SalesController extends Controller
{
    public function __construct(
        private readonly SalesService $sales,
        private readonly AttendanceService $attendanceSvc,
    ) {}

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function guard(): void
    {
        $u = auth()->user();
        abort_unless(
            $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'leads.view_all']),   // everyone's sales + incentive amounts (and booking a sale for anyone): managers only — a salesperson has My sales activity
            403,
            'Not allowed.'
        );
    }

    // GET /hr/sales — recorded sales, filterable.
    public function index(Request $request): JsonResponse
    {
        $this->guard();

        $q = ListingSale::where('company_id', $this->companyId())
            ->with(['staff:id,name', 'listing:id,title,type', 'contact:id,name,phone,email', 'incentive:id,amount,status', 'lead:id,created_at,enrolled_at,sale_value,cost,stage,category,source'])
            ->when($request->filled('staff_id'), fn ($x) => $x->where('staff_id', $request->integer('staff_id')))
            ->when($request->filled('listing_id'), fn ($x) => $x->where('listing_id', $request->integer('listing_id')))
            ->when($request->filled('from'), fn ($x) => $x->whereDate('sold_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($x) => $x->whereDate('sold_at', '<=', $request->date('to')))
            ->when($request->filled('month'), function ($x) use ($request) {
                $m = (string) $request->string('month');
                $x->whereYear('sold_at', substr($m, 0, 4))->whereMonth('sold_at', substr($m, 5, 2));
            })
            ->orderByDesc('sold_at')
            ->orderByDesc('id');

        $page = $q->paginate(100);
        $cid = $this->companyId();

        // how each lead was admitted: one payment ("full") or an installment plan — with what has been paid so far and what the incentive is counted on
        $leadIds = $page->getCollection()->pluck('lead_id')->filter()->unique()->values();
        $plans = $leadIds->isEmpty() ? collect() : \Illuminate\Support\Facades\DB::table('lead_installment_plans')->where('company_id', $cid)->whereIn('lead_id', $leadIds)->where('status', '!=', 'cancelled')->orderByDesc('id')->get()->unique('lead_id')->keyBy('lead_id');
        $paid = $plans->isEmpty() ? collect() : \Illuminate\Support\Facades\DB::table('lead_installment_payments as p')->join('lead_installments as i', 'i.id', '=', 'p.installment_id')
            ->whereIn('i.plan_id', $plans->pluck('id'))->whereNull('p.reversed_at')->groupBy('i.plan_id')->selectRaw('i.plan_id, SUM(p.amount) paid')->pluck('paid', 'plan_id');
        $basis = $plans->isEmpty() ? null : (function () use ($cid) {
            $st = app(\App\Modules\Lead\Services\InstallmentService::class)->settings($cid);
            return $st['incentive_basis'] === 'same' ? $st['target_basis'] : $st['incentive_basis'];
        })();
        $basisLabel = ['collected' => 'Paid amount', 'first' => 'First installment', 'full' => 'Full value at enrolment'];

        $page->getCollection()->transform(function (ListingSale $r) use ($plans, $paid, $basis, $basisLabel) {
            $plan = $r->lead_id ? $plans->get($r->lead_id) : null;
            $total = $plan ? (float) $plan->total_amount : null;
            $got = $plan ? (float) ($paid[$plan->id] ?? 0) : null;
            $r->setAttribute('deal', [
                'customer'   => ['name' => $r->contact?->name, 'phone' => $r->contact?->phone, 'email' => $r->contact?->email],
                'lead_created_at' => $r->lead?->created_at?->toIso8601String(),
                'lead_closed_at'  => $r->lead?->enrolled_at ? \Illuminate\Support\Carbon::parse($r->lead->enrolled_at)->toIso8601String() : null,
                'deal_value' => $r->lead?->sale_value !== null ? (float) $r->lead->sale_value : null,
                'lead_value' => $r->lead?->cost !== null ? (float) $r->lead->cost : null,
                'category' => $r->lead?->category, 'source' => $r->lead?->source,
                'admission'  => $r->lead_id ? ($plan ? 'installment' : 'full') : null,
                'installment' => $plan ? ['total' => $total, 'paid' => $got, 'balance' => max(0, round($total - $got, 2)), 'status' => $plan->status, 'incentive_on' => $basisLabel[$basis] ?? $basis] : null,
            ]);
            return $r;
        });

        return response()->json($page);
    }

    // POST /hr/sales — manually record a sale.
    public function store(Request $request): JsonResponse
    {
        $this->guard();
        $companyId = $this->companyId();

        $data = $request->validate([
            'listing_id'  => ['nullable', 'integer', Rule::exists('listings', 'id')->where('company_id', $companyId)],
            'lead_id'     => ['nullable', 'integer', Rule::exists('leads', 'id')->where('company_id', $companyId)],
            'contact_id'  => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $companyId)],
            'staff_id'    => ['required', 'integer', Rule::exists('users', 'id')->where('company_id', $companyId)],
            'item_label'  => ['nullable', 'string', 'max:200'],
            'amount'      => ['required', 'numeric', 'min:0'],
            'currency'    => ['nullable', 'string', 'max:8'],
            'sold_at'     => ['required', 'date'],
            'note'        => ['nullable', 'string', 'max:500'],
        ]);

        if (empty($data['listing_id']) && empty($data['item_label'])) {
            return response()->json(['message' => 'Pick a catalog item or type an item name.'], 422);
        }

        $sale = $this->sales->record($companyId, $data);

        return response()->json([
            'message' => 'Sale recorded.',
            'data'    => $sale->load(['staff:id,name', 'listing:id,title', 'incentive:id,amount,status']),
        ], 201);
    }

    // DELETE /hr/sales/{id} — void a sale (removes its unpaid incentive).
    public function destroy(int $id): JsonResponse
    {
        $this->guard();

        $sale = ListingSale::where('company_id', $this->companyId())->findOrFail($id);
        $this->sales->void($sale);

        return response()->json(['message' => 'Sale voided.']);
    }

    // GET /hr/sales/summary?month=YYYY-MM — per-staff sold total vs monthly target.
    public function summary(Request $request): JsonResponse
    {
        $this->guard();
        $companyId = $this->companyId();
        $month = $this->monthParam($request);

        $sales = ListingSale::where('company_id', $companyId)
            ->whereYear('sold_at', substr($month, 0, 4))
            ->whereMonth('sold_at', substr($month, 5, 2))
            ->with('incentive:id,source_id,amount')
            ->get();

        $targets = HrStaffProfile::where('company_id', $companyId)
            ->with('user:id,name')
            ->get()
            ->keyBy('user_id');

        $byStaff = $sales->groupBy('staff_id')->map(function ($rows, $staffId) use ($targets, $companyId, $month) {
            $profile = $targets->get($staffId);
            $sold = (float) $rows->sum('amount');
            $target = app(\App\Modules\Hr\Support\StaffCompensation::class)->monthlyTarget($companyId, (int) $staffId, $month, $profile);

            return [
                'staff_id'   => (int) $staffId,
                'staff_name' => $profile?->user?->name ?? "Staff #{$staffId}",
                'sales_count'=> $rows->count(),
                'sold_total' => round($sold, 2),
                'target'     => $target,
                'progress'   => $target > 0 ? round(min($sold / $target * 100, 999), 1) : null,
                'incentive_total' => round((float) $rows->sum(fn ($s) => (float) ($s->incentive->amount ?? 0)), 2),
            ];
        })->values();

        return response()->json(['month' => $month, 'data' => $byStaff]);
    }

    /**
     * GET /hr/sales/me?month=YYYY-MM — the mobile Target screen: own progress, a weekly
     * breakdown (the month split into even 7-day chunks, target divided evenly across them),
     * days left to hit it, and where the caller stands against active teammates who also have
     * a target set. Self-scoped, no permission needed.
     */
    /** ?month=YYYY-MM, or the current month when it is missing / blank / malformed (a blank month used to come back as an empty one). */
    // GET /hr/sales/targets?month=YYYY-MM — every active staff member's monthly sales target for that month: the effective figure and where it comes from
    // (set for this month · the every-month target · the profile's older value).
    public function targetsIndex(Request $request): JsonResponse
    {
        $this->guard();
        $cid = $this->companyId();
        $month = $this->monthParam($request);
        $comp = app(\App\Modules\Hr\Support\StaffCompensation::class);
        $rows = \Illuminate\Support\Facades\DB::table('hr_staff_targets')->where('company_id', $cid)->where(fn ($q) => $q->where('month', $month)->orWhereNull('month'))->get();
        $users = \App\Models\User::where('company_id', $cid)->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $sold = ListingSale::where('company_id', $cid)->whereYear('sold_at', substr($month, 0, 4))->whereMonth('sold_at', substr($month, 5, 2))
            ->selectRaw('staff_id, SUM(amount) s')->groupBy('staff_id')->pluck('s', 'staff_id');
        $data = $users->map(function ($u) use ($rows, $comp, $cid, $month, $sold) {
            $mine = $rows->where('user_id', $u->id);
            $own = $mine->firstWhere('month', $month); $common = $mine->first(fn ($r) => $r->month === null);
            $source = $own ? 'month' : ($common ? 'every_month' : 'profile');
            $eff = $comp->monthlyTarget($cid, (int) $u->id, $month);
            return ['user_id' => $u->id, 'name' => $u->name, 'target' => $eff, 'source' => $eff > 0 || $own || $common ? $source : 'none',
                'every_month' => $common ? (float) $common->monthly_target : null, 'sold' => (float) ($sold[$u->id] ?? 0)];
        })->values();

        return response()->json(['month' => $month, 'data' => $data]);
    }

    // PUT /hr/sales/targets { user_id, amount, month? } — month given = that month only; no month = the every-month target. Needs hr.manage.
    public function targetsSave(Request $request): JsonResponse
    {
        abort_unless(auth()->user()->isOwner() || auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('hr.manage'), 403, 'Not allowed.');
        $d = $request->validate(['user_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'min:0', 'max:99999999999'], 'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        abort_unless(\App\Models\User::where('company_id', $this->companyId())->whereKey($d['user_id'])->exists(), 404, 'Staff member not found.');
        app(\App\Modules\Hr\Support\StaffCompensation::class)->setMonthlyTarget($this->companyId(), (int) $d['user_id'], $d['month'] ?? null, (float) $d['amount']);

        return response()->json(['message' => 'Target saved.']);
    }

    // DELETE /hr/sales/targets { user_id, month } — drop a month's own target so the every-month one applies again.
    public function targetsClear(Request $request): JsonResponse
    {
        abort_unless(auth()->user()->isOwner() || auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('hr.manage'), 403, 'Not allowed.');
        $d = $request->validate(['user_id' => ['required', 'integer'], 'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        \Illuminate\Support\Facades\DB::table('hr_staff_targets')->where('company_id', $this->companyId())->where('user_id', $d['user_id'])->where('month', $d['month'])->delete();

        return response()->json(['message' => 'This month now follows the every-month target.']);
    }

    private function monthParam(Request $request): string
    {
        $m = trim((string) $request->input('month', ''));
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : now()->format('Y-m');
    }

    public function me(Request $request): JsonResponse
    {
        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $month = $this->monthParam($request);
        $monthStart = Carbon::parse($month . '-01')->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $isCurrentMonth = $monthStart->isSameMonth(now());
        $today = today();

        $profile = HrStaffProfile::forUser($companyId, $userId);
        $target = app(\App\Modules\Hr\Support\StaffCompensation::class)->monthlyTarget($companyId, $userId, $month, $profile);

        $sales = ListingSale::where('company_id', $companyId)->where('staff_id', $userId)
            ->whereBetween('sold_at', [$monthStart, $monthEnd])->get(['amount', 'sold_at']);
        $achieved = (float) $sales->sum('amount');

        $numWeeks = (int) ceil($monthStart->daysInMonth / 7);
        $weeklyTarget = $numWeeks > 0 ? $target / $numWeeks : 0;
        $weekly = [];
        for ($w = 0; $w < $numWeeks; $w++) {
            $weekStart = $monthStart->copy()->addDays($w * 7);
            $weekEnd = $weekStart->copy()->addDays(6);
            if ($weekEnd->gt($monthEnd)) {
                $weekEnd = $monthEnd->copy();
            }
            $started = !$isCurrentMonth || $today->gte($weekStart);
            $sold = (float) $sales->filter(fn ($s) => $s->sold_at->between($weekStart, $weekEnd))->sum('amount');

            $weekly[] = [
                'label'   => 'Wk ' . ($w + 1),
                'sold'    => round($sold, 2),
                'percent' => $started && $weeklyTarget > 0 ? round(min($sold / $weeklyTarget * 100, 999), 1) : null,
            ];
        }

        $daysLeft = $isCurrentMonth ? $this->attendanceSvc->workingDaysLeft($profile, $today, $monthStart, $monthEnd) : 0;   // today included, same as the sales dashboard

        return response()->json([
            'month'       => $month,
            'target'      => $target,
            'achieved'    => round($achieved, 2),
            'remaining'   => max(0, round($target - $achieved, 2)),
            'progress'    => $target > 0 ? round(min($achieved / $target * 100, 999), 1) : null,
            'days_left'   => $daysLeft,
            'weekly'      => $weekly,
            'leaderboard' => $this->leaderboard($companyId, $monthStart, $monthEnd, $userId),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function leaderboard(int $companyId, Carbon $monthStart, Carbon $monthEnd, int $userId): array
    {
        $sold = ListingSale::where('company_id', $companyId)
            ->whereBetween('sold_at', [$monthStart, $monthEnd])
            ->selectRaw('staff_id, SUM(amount) as total')->groupBy('staff_id')->pluck('total', 'staff_id');

        $comp = app(\App\Modules\Hr\Support\StaffCompensation::class);
        $ym = $monthStart->format('Y-m');
        $rows = HrStaffProfile::where('company_id', $companyId)->where('is_active', true)
            ->with('user:id,name')
            ->get()
            ->filter(fn (HrStaffProfile $p) => $comp->monthlyTarget($companyId, (int) $p->user_id, $ym, $p) > 0)
            ->map(function (HrStaffProfile $p) use ($sold, $comp, $companyId, $ym) {
                $achieved = (float) ($sold[$p->user_id] ?? 0);
                $target = $comp->monthlyTarget($companyId, (int) $p->user_id, $ym, $p);

                return [
                    'user_id' => (int) $p->user_id,
                    'name'    => $p->user?->name ?? "Staff #{$p->user_id}",
                    'percent' => $target > 0 ? round(min($achieved / $target * 100, 999), 1) : 0,
                ];
            })
            ->sortByDesc('percent')
            ->values();

        return $rows->take(20)->values()->map(function (array $r, int $i) use ($userId) {
            $r['rank'] = $i + 1;
            $r['is_me'] = $r['user_id'] === $userId;

            return $r;
        })->all();
    }
}
