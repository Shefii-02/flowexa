<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Modules\Lead\Models\Payout;
use App\Modules\Lead\Models\StaffLedger;
use App\Modules\Lead\Services\ContributionService;
use App\Modules\Lead\Services\LedgerService;
use App\Modules\Lead\Services\PayoutPerformance;
use App\Modules\Lead\Services\PayoutPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Incentive & Commission: the policy, the staff ledger and payouts, performance and each admission's allocation. Admin actions need leads.manage; a staff member sees only their own numbers. */
class PayoutController extends Controller
{
    public function __construct(private PayoutPolicy $policies, private LedgerService $ledger, private PayoutPerformance $perf, private ContributionService $contributions) {}

    private function cid(): int { return (int) auth()->user()->company_id; }
    protected function isAdmin(): bool { return (bool) auth()->user()?->hasAnyPermission(['leads.manage']); }
    private function lead(int $id): Lead { return Lead::where('company_id', $this->cid())->findOrFail($id); }
    private function entry(int $id): StaffLedger { return StaffLedger::where('company_id', $this->cid())->findOrFail($id); }

    // ── policy ───────────────────────────────────────────────────────────────

    public function policy(): JsonResponse
    {
        return response()->json(['current' => $this->policies->current($this->cid()), 'history' => $this->policies->history($this->cid()), 'defaults' => PayoutPolicy::DEFAULTS + \App\Modules\Lead\Services\ContributionShares::normalize([])]);
    }

    public function publishPolicy(Request $request): JsonResponse
    {
        $d = $request->validate(['config' => 'required|array']);
        return response()->json(['policy' => $this->policies->publish($this->cid(), $d['config'], (int) auth()->id())], 201);
    }

    // ── performance ──────────────────────────────────────────────────────────

    public function leaderboard(Request $request): JsonResponse
    {
        $p = $request->validate(['period' => 'nullable|in:monthly,quarterly,yearly'])['period'] ?? 'monthly';
        return response()->json(['period' => $p, 'rows' => $this->perf->leaderboard($this->cid(), $p)]);
    }

    public function staff(Request $request, int $id): JsonResponse
    {
        if ($id !== (int) auth()->id() && !$this->isAdmin()) { return response()->json(['message' => 'You can only see your own numbers.'], 403); }
        return response()->json($this->numbers($request, $id));
    }

    public function me(Request $request): JsonResponse
    {
        $policy = $this->policies->current($this->cid());
        return response()->json($this->numbers($request, (int) auth()->id()) + ['engine_on' => !empty($policy) && ($policy['mode'] ?? 'off') !== 'off']);
    }

    private function numbers(Request $request, int $userId): array
    {
        $period = $request->validate(['period' => 'nullable|in:monthly,quarterly,yearly'])['period'] ?? 'monthly';
        $own = $userId === (int) auth()->id() && !$this->isAdmin();
        $see = !$own || ($this->policies->current($this->cid())['advanced']['staff_sees_commission'] ?? true);
        return $this->perf->staff($this->cid(), $userId, $period, $see);
    }

    // ── ledger ───────────────────────────────────────────────────────────────

    public function ledger(Request $request): JsonResponse
    {
        $q = StaffLedger::where('company_id', $this->cid())
            ->when(!$this->isAdmin(), fn ($w) => $w->where('user_id', auth()->id()))
            ->when($request->filled('user_id') && $this->isAdmin(), fn ($w) => $w->where('user_id', (int) $request->input('user_id')))
            ->when($request->filled('status'), fn ($w) => $w->where('status', $request->input('status')))
            ->when($request->filled('lead_id'), fn ($w) => $w->where('lead_id', (int) $request->input('lead_id')))
            ->orderByDesc('id');
        $page = $q->paginate(min(100, (int) $request->input('per_page', 50)));
        $names = DB::table('users')->whereIn('id', $page->pluck('user_id'))->pluck('name', 'id');
        $hide = !$this->isAdmin() && !($this->policies->current($this->cid())['advanced']['staff_sees_commission'] ?? true);
        return response()->json(['rows' => $page->getCollection()->map(fn ($e) => array_merge($e->toArray(), ['user_name' => $names[$e->user_id] ?? null, 'amount' => $hide ? null : $e->amount, 'base_amount' => $hide ? null : $e->base_amount]))->values(), 'total' => $page->total()]);
    }

    public function history(int $id): JsonResponse
    {
        $e = $this->entry($id);
        if (!$this->isAdmin() && $e->user_id !== (int) auth()->id()) { abort(403); }
        return response()->json(['events' => DB::table('ledger_status_events')->where('ledger_id', $e->id)->orderBy('id')->get()]);
    }

    public function transition(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['to' => 'required|in:earned,approved', 'note' => 'nullable|string|max:255']);
        return response()->json(['entry' => $this->ledger->transition($this->entry($id), $d['to'], (int) auth()->id(), $d['note'] ?? null)]);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['reason' => 'required|string|max:255', 'amount' => 'nullable|numeric|min:0.01']);
        return response()->json(['entry' => $this->ledger->reverse($this->entry($id), (int) auth()->id(), $d['reason'], isset($d['amount']) ? (float) $d['amount'] : null)], 201);
    }

    public function adjust(Request $request): JsonResponse
    {
        $d = $request->validate(['user_id' => 'required|integer', 'points' => 'nullable|numeric', 'amount' => 'nullable|numeric', 'reason' => 'required|string|max:255']);
        if (!DB::table('users')->where('id', $d['user_id'])->where('company_id', $this->cid())->exists()) { abort(404); }
        if (!($this->policies->current($this->cid())['advanced']['manual_adjustment'] ?? true)) { return response()->json(['message' => 'Manual adjustments are switched off in the settings.'], 422); }
        return response()->json(['entry' => $this->ledger->adjust($this->cid(), (int) $d['user_id'], (float) ($d['points'] ?? 0), (float) ($d['amount'] ?? 0), $d['reason'], (int) auth()->id(), $this->isAdmin())], 201);
    }

    public function payouts(): JsonResponse
    {
        return response()->json(['payouts' => Payout::where('company_id', $this->cid())->orderByDesc('id')->limit(100)->get()]);
    }

    public function createPayout(Request $request): JsonResponse
    {
        $d = $request->validate(['entry_ids' => 'required|array|min:1', 'entry_ids.*' => 'integer']);
        return response()->json(['payout' => $this->ledger->createPayout($this->cid(), $d['entry_ids'], (int) auth()->id())], 201);
    }

    public function authorizePayout(int $id): JsonResponse
    {
        return response()->json(['payout' => $this->ledger->authorizePayout(Payout::where('company_id', $this->cid())->findOrFail($id), (int) auth()->id())]);
    }

    public function payPayout(int $id): JsonResponse
    {
        return response()->json(['payout' => $this->ledger->markPayoutPaid(Payout::where('company_id', $this->cid())->findOrFail($id), (int) auth()->id())]);
    }

    // ── an admission's allocation ────────────────────────────────────────────

    public function contribution(int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        $snaps = \App\Modules\Lead\Models\AdmissionSnapshot::where('lead_id', $l->id)->orderByDesc('version')->get();
        $names = DB::table('users')->pluck('name', 'id');
        return response()->json(['versions' => $snaps->map(fn ($s) => ['id' => $s->id, 'version' => $s->version, 'policy_version' => $s->policy_version, 'override_reason' => $s->override_reason, 'created_at' => $s->created_at?->toIso8601String(), 'created_by' => $names[$s->created_by] ?? null,
            'rows' => $s->contributions()->get()->map(fn ($c) => ['user_id' => $c->user_id, 'name' => $names[$c->user_id] ?? null, 'role' => $c->role, 'percent' => (float) $c->share_percent])->values()])->values()]);
    }

    public function override(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate(['reason' => 'required|string|max:255', 'rows' => 'required|array|min:1', 'rows.*.user_id' => 'required|integer', 'rows.*.role' => 'required|string', 'rows.*.percent' => 'required|numeric']);
        $l = $this->lead($lead);
        $this->contributions->snapshot($l, (int) auth()->id());   // version 1 exists before there is something to override
        $s = $this->contributions->override($l, $d['rows'], $d['reason'], (int) auth()->id());
        return response()->json(['version' => $s->version], 201);
    }

    /** Converted (enrolled) leads with where each stands: awaiting / approved / rejected, who held which role, and the allocation on file. */
    public function auditHistory(Request $request): JsonResponse
    {
        $q = Lead::where('company_id', $this->cid())->where('stage', 'enrolled')
            ->when($request->input('status') === 'approved', fn ($w) => $w->whereNotNull('verified_at'))
            ->when($request->input('status') === 'rejected', fn ($w) => $w->whereNotNull('verification_rejected_at'))
            ->when($request->input('status') === 'awaiting', fn ($w) => $w->whereNull('verified_at')->whereNull('verification_rejected_at'))
            ->when($request->filled('from'), fn ($w) => $w->whereDate('enrolled_at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($w) => $w->whereDate('enrolled_at', '<=', $request->input('to')))
            ->when($request->filled('staff'), fn ($w) => $w->where('assigned_to', (int) $request->input('staff')))
            ->orderByDesc('enrolled_at');
        $page = $q->with('activeRoles.user')->paginate(min(100, (int) $request->input('per_page', 50)));
        $snaps = \App\Modules\Lead\Models\AdmissionSnapshot::whereIn('lead_id', $page->pluck('id'))->orderBy('version')->get()->groupBy('lead_id');
        $sales = DB::table('staff_ledger')->whereIn('lead_id', $page->pluck('id'))->where('txn_type', 'reversal')->selectRaw('lead_id, COUNT(*) c')->groupBy('lead_id')->pluck('c', 'lead_id');
        $names = DB::table('contacts')->whereIn('id', $page->pluck('contact_id'))->pluck('name', 'id');
        return response()->json(['total' => $page->total(), 'rows' => $page->getCollection()->map(fn ($l) => [
            'lead_id' => $l->id, 'name' => $names[$l->contact_id] ?? 'Lead #' . $l->id, 'enrolled_at' => $l->enrolled_at?->toIso8601String(), 'sale_value' => $l->sale_value,
            'status' => $l->verified_at ? 'approved' : ($l->verification_rejected_at ? 'rejected' : 'awaiting'), 'approved_at' => $l->verified_at?->toIso8601String(),
            'roles' => collect(['owner', 'follow_up', 'closer', 'receiver'])->mapWithKeys(fn ($r) => [$r => $l->activeRoles->where('role', $r)->map(fn ($x) => $x->user?->name)->values()]),
            'allocation_versions' => ($snaps[$l->id] ?? collect())->count(), 'reversals' => (int) ($sales[$l->id] ?? 0),
        ])->values()]);
    }

    /** One of the twelve reports as JSON, CSV or Excel. Exports can be switched off in the settings; viewing stays. */
    public function report(Request $request, string $key)
    {
        if (!in_array($key, \App\Modules\Lead\Services\PayoutReports::KEYS, true)) { abort(404); }
        $f = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date', 'staff' => 'nullable|integer', 'course' => 'nullable|integer', 'role' => 'nullable|in:owner,follow_up,closer,receiver',
            'admission_status' => 'nullable|in:approved,awaiting,rejected', 'payment_status' => 'nullable|in:collected,admission', 'commission_status' => 'nullable|string|max:12', 'format' => 'nullable|in:json,csv,xls']);
        $format = $f['format'] ?? 'json';
        if ($format !== 'json' && !($this->policies->current($this->cid())['advanced']['exports'] ?? true)) { return response()->json(['message' => 'Exports are switched off in the Incentive & Commission settings.'], 403); }
        $r = (new \App\Modules\Lead\Services\PayoutReports())->run($this->cid(), $key, $f);
        $title = \App\Modules\Lead\Services\PayoutReports::TITLES[$key];
        $name = str_replace(' ', '-', strtolower($title)) . '-' . today()->toDateString();
        return match ($format) {
            'csv' => response(\App\Modules\Lead\Services\TabularExport::csv($r['columns'], $r['rows']), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""]),
            'xls' => response(\App\Modules\Lead\Services\TabularExport::xls($title, $r['columns'], $r['rows']), 200, ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}.xls\""]),
            default => response()->json($r + ['title' => $title]),
        };
    }
}
