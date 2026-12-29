<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use App\Modules\Lead\Repositories\LeadRepository;
use App\Modules\Lead\Services\LeadRules;
use App\Modules\Lead\Services\LeadStageService;
use App\Modules\Hr\Support\SalesService;
use App\Modules\Hr\Support\StaffCompensation;
use App\Models\ListingSale;
use App\Services\UserNotifier;

/**
 * Verify (approve) converted and closed leads — a checking step for whoever holds `leads.verify`.
 * Filter by outcome, staff member and a date range (when the lead was converted / closed), then approve many at once.
 */
class LeadVerificationController extends Controller
{
    /** "When did it close?" — the conversion date for converted leads, the closing date for lost ones. */
    private const CLOSED_AT = "CASE WHEN leads.stage = 'enrolled' THEN leads.enrolled_at ELSE leads.lost_at END";

    private function filters(Request $request): array
    {
        return $request->validate([
            'outcome'    => ['nullable', 'in:all,converted,closed'],
            'status'     => ['nullable', 'in:all,pending,verified,rejected'],
            'staff_id'   => ['nullable', 'integer'],
            'from'       => ['nullable', 'date_format:Y-m-d'],
            'to'         => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search'     => ['nullable', 'string', 'max:100'],
            'per_page'   => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
    }

    /** Converted / closed leads of this company that match the filters (status handled separately so the summary can count both). */
    private function base(array $f)
    {
        $outcome = $f['outcome'] ?? 'all';
        return Lead::where('leads.company_id', auth()->user()->company_id)
            ->whereIn('leads.stage', $outcome === 'converted' ? ['enrolled'] : ($outcome === 'closed' ? ['lost'] : ['enrolled', 'lost']))
            ->when($f['staff_id'] ?? null, fn ($q, $s) => $q->where('leads.assigned_to', $s))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->whereRaw(self::CLOSED_AT . ' >= ?', [Carbon::parse($d)->startOfDay()]))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->whereRaw(self::CLOSED_AT . ' <= ?', [Carbon::parse($d)->endOfDay()]))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->whereHas('contact', fn ($c) => $c->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")));
    }

    private function withStatus($q, ?string $status)
    {
        return match ($status) {
            'pending'  => $q->whereNull('leads.verified_at'),
            'verified' => $q->whereNotNull('leads.verified_at'),
            default    => $q,
        };
    }

    /** GET /leads/verification */
    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $base = $this->base($f);

        $summary = [
            'pending'   => (clone $base)->whereNull('leads.verified_at')->count(),
            'verified'  => (clone $base)->whereNotNull('leads.verified_at')->count(),
            'converted' => (clone $base)->where('leads.stage', 'enrolled')->count(),
            'closed'    => (clone $base)->where('leads.stage', 'lost')->count(),
        ];

        $closed = array_merge(LeadStageService::keysOfType((int) auth()->user()->company_id, 'won'), LeadStageService::keysOfType((int) auth()->user()->company_id, 'lost'));
        $rejectedQ = fn () => Lead::where('leads.company_id', auth()->user()->company_id)->whereNotNull('leads.verification_rejected_at')->whereNotIn('leads.stage', $closed)
            ->when($f['staff_id'] ?? null, fn ($q, $s) => $q->where('leads.assigned_to', $s))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->whereHas('contact', fn ($c) => $c->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")));
        $summary['rejected'] = $rejectedQ()->count();   // sent back to their stage and not closed again yet

        $listQ = ($f['status'] ?? 'pending') === 'rejected'
            ? $rejectedQ()->orderByDesc('leads.verification_rejected_at')
            : $this->withStatus($base, $f['status'] ?? 'pending')->orderByRaw(self::CLOSED_AT . ' DESC')->orderByDesc('leads.id');
        $page = $listQ->with(['contact:id,name,phone,email', 'assignedTo:id,name', 'verifiedBy:id,name', 'listing:id,title'])->paginate((int) ($f['per_page'] ?? 25));
        $labels = LeadStageService::all((int) auth()->user()->company_id)->pluck('label', 'key');

        $effect = LeadRules::countApprovedOnly((int) auth()->user()->company_id) ? $this->impacts($page->getCollection()) : [];
        $page->getCollection()->transform(fn (Lead $l) => [
            'impact' => $effect[$l->id] ?? null,
            // where a "Reject" would send it: the stage it was in before it was closed
            'rollback_to' => in_array($l->stage, ['enrolled', 'lost'], true) || in_array($l->stage, $closed, true) ? ($labels[$this->previousStage($l, $closed)] ?? null) : null,
            'rejected_at' => $l->verification_rejected_at?->toIso8601String(), 'reject_reason' => $l->verification_reject_reason,
            'id' => $l->id, 'contact' => $l->contact?->name ?: $l->contact?->phone, 'phone' => $l->contact?->phone,
            'outcome' => $l->stage === 'enrolled' ? 'converted' : 'closed', 'stage' => $l->stage,
            'closed_at' => ($l->stage === 'enrolled' ? $l->enrolled_at : $l->lost_at)?->toIso8601String(),
            'staff' => $l->assignedTo?->name, 'staff_id' => $l->assigned_to,
            'email' => $l->contact?->email, 'created_at' => $l->created_at?->toIso8601String(), 'product' => $l->listing?->title,
            'category' => $l->category, 'source' => $l->source, 'source_label' => $l->source ? $l->source_label : null, 'sale_value' => $l->sale_value, 'cost' => $l->cost,
            'verified_at' => $l->verified_at?->toIso8601String(), 'verified_by' => $l->verifiedBy?->name,
        ]);

        return response()->json($page->toArray() + ['summary' => $summary]);
    }

    /** The stage a closed lead was in before it was closed (from its history); 'contacted' when that cannot be told. */
    private function previousStage(Lead $l, array $closed): string
    {
        $keys = LeadStageService::keys((int) $l->company_id);
        $from = LeadEvent::where('lead_id', $l->id)->where('event', 'stage_changed')->orderByDesc('id')->get(['payload'])
            ->map(fn ($e) => $e->payload)->first(fn ($p) => ($p['to'] ?? null) === $l->stage && !empty($p['from']))['from'] ?? null;

        return $from && in_array($from, $keys, true) && !in_array($from, $closed, true) ? $from : (in_array('contacted', $keys, true) ? 'contacted' : ($keys[0] ?? 'new'));
    }

    /**
     * POST /leads/verification/reject  { lead_ids: [], reason }
     * Sends each (waiting) lead back to the stage it was in before it was closed, remembers why, and tells its owner.
     * A recorded sale and an installment plan are NOT undone here. When the company counts approved admissions only, a pending incentive is withdrawn (a paid one stays).
     */
    public function reject(Request $request, LeadRepository $repo): JsonResponse
    {
        $d = $request->validate(['lead_ids' => ['required', 'array', 'min:1', 'max:500'], 'lead_ids.*' => ['integer'], 'reason' => ['required', 'string', 'max:255']]);
        $cid = (int) auth()->user()->company_id;
        $closed = array_merge(LeadStageService::keysOfType($cid, 'won'), LeadStageService::keysOfType($cid, 'lost'));
        $leads = Lead::with('contact:id,name,phone')->where('company_id', $cid)->whereIn('stage', $closed)->whereNull('verified_at')->whereIn('id', $d['lead_ids'])->get();
        $labels = LeadStageService::all($cid)->pluck('label', 'key');
        $me = auth()->user();

        $moved = 0; $paidStays = 0;
        foreach ($leads as $l) {
            $from = $l->stage; $to = $this->previousStage($l, $closed);
            $repo->update($l, new UpdateLeadDTO(stage: $to, reason: 'Verification rejected: ' . $d['reason']));
            $l->update(['verification_rejected_at' => now(), 'verification_rejected_by' => $me->id, 'verification_reject_reason' => $d['reason']]);
            $repo->logEvent($l, 'verification_rejected', ['from' => $from, 'to' => $to, 'reason' => $d['reason'], 'by' => $me->id]);
            if (app(SalesService::class)->onLeadUnapproved($l->fresh())) { $paidStays++; }   // a pending incentive is withdrawn; a paid one stays
            if ($l->assigned_to && (int) $l->assigned_to !== (int) $me->id) {
                try {   // the owner hears about it straight away
                    app(\App\Services\FirebasePushService::class)->sendToUser((int) $l->assigned_to, 'lead_verification_rejected', 'Lead sent back',
                        ($l->contact?->name ?: $l->contact?->phone ?: 'A lead') . ' was not verified and is back in ' . ($labels[$to] ?? $to) . ': ' . $d['reason'], ['lead_id' => $l->id, 'action' => 'open_lead']);
                } catch (\Throwable) { /* a failed push must not undo the rejection */ }
            }
            $moved++;
        }

        return response()->json(['count' => $moved, 'message' => "{$moved} lead(s) sent back to their earlier stage." . ($paidStays ? " {$paidStays} incentive(s) were already paid, so they stay — settle them in HR." : '')]);
    }

    /** "₹1,50,000" — Indian digit grouping. */
    private static function inr(float $v): string
    {
        $n = (string) (int) round($v);
        $head = substr($n, 0, -3);
        return '₹' . ($head === '' ? $n : preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $head) . ',' . substr($n, -3));
    }

    /** The owner hears the admission was approved (and, when approval is what makes it count, that it counts now and what it earns). Best effort. */
    private function tellOwnerApproved(Lead $lead): void
    {
        if (!$lead->assigned_to || (int) $lead->assigned_to === (int) auth()->id() || $lead->stage !== 'enrolled') { return; }
        $counting = LeadRules::countApprovedOnly((int) $lead->company_id);
        $earn = (float) \App\Modules\Hr\Models\HrIncentive::where('company_id', $lead->company_id)->where('source_type', 'listing_sale')->where('status', 'pending')
            ->whereIn('source_id', ListingSale::where('lead_id', $lead->id)->select('id'))->sum('amount');
        $who = $lead->contact?->name ?: $lead->contact?->phone ?: 'An admission';
        UserNotifier::record([(int) $lead->assigned_to], (int) $lead->company_id, 'lead_verified', 'Admission approved',
            $who . ' was approved' . ($counting ? ' and now counts toward your target.' : '.') . ($counting && $earn > 0 ? ' Incentive ' . self::inr($earn) . ' is pending.' : ''), ['lead_id' => $lead->id, 'action' => 'lead']);
    }

    /** POST /leads/verification/approve  { lead_ids: [] }  or  { all_matching: true, ...the same filters } */
    public function approve(Request $request): JsonResponse
    {
        return $this->mark($request, true);
    }

    /** POST /leads/verification/revoke — take an approval back. */
    public function revoke(Request $request): JsonResponse
    {
        return $this->mark($request, false);
    }

    private function mark(Request $request, bool $approve): JsonResponse
    {
        $d = $request->validate([
            'lead_ids'     => ['nullable', 'array', 'max:5000'],
            'lead_ids.*'   => ['integer'],
            'all_matching' => ['nullable', 'boolean'],
        ]);
        if (empty($d['lead_ids']) && empty($d['all_matching'])) {
            return response()->json(['message' => 'Select at least one lead.', 'errors' => ['lead_ids' => ['Select at least one lead.']]], 422);
        }

        $q = !empty($d['all_matching'])
            ? $this->base($this->filters($request))
            : Lead::where('leads.company_id', auth()->user()->company_id)->whereIn('leads.stage', ['enrolled', 'lost'])->whereIn('leads.id', $d['lead_ids']);
        $q = $approve ? $q->whereNull('leads.verified_at') : $q->whereNotNull('leads.verified_at');

        $me = auth()->id();
        $ids = $q->limit(5000)->pluck('leads.id')->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            Lead::whereIn('id', $chunk)->update($approve ? ['verified_at' => now(), 'verified_by' => $me, 'verification_rejected_at' => null, 'verification_rejected_by' => null, 'verification_reject_reason' => null] : ['verified_at' => null, 'verified_by' => null]);
            LeadEvent::insert(array_map(fn ($id) => [
                'lead_id' => $id, 'company_id' => auth()->user()->company_id, 'user_id' => $me,
                'event' => $approve ? 'lead_verified' : 'lead_verification_revoked', 'payload' => json_encode(['by' => $me]),
                'created_at' => now(), 'updated_at' => now(),
            ], $chunk));
        }

        // approval is what makes an admission count: its incentive is issued now, or withdrawn if the approval is taken back
        $sales = app(SalesService::class); $paid = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (Lead::with('contact:id,name,phone')->whereIn('id', $chunk)->get() as $lead) {
                if ($approve) {
                    $sales->onLeadApproved($lead);
                    dispatch(fn () => $this->tellOwnerApproved($lead))->afterResponse();   // the 2-second chat ping per person must not hold up a bulk approve
                } elseif ($sales->onLeadUnapproved($lead)) { $paid++; }
            }
        }
        // approving again repairs leads that were approved earlier but whose held-back incentive never came (e.g. an approve that stopped part-way)
        if ($approve && !empty($d['lead_ids'])) {
            foreach (Lead::where('company_id', auth()->user()->company_id)->whereIn('id', $d['lead_ids'])->whereNotIn('id', $ids)->whereNotNull('verified_at')->where('stage', 'enrolled')->get() as $lead) { $sales->onLeadApproved($lead); }
        }

        $n = count($ids);
        $note = $paid ? " {$paid} incentive(s) were already paid, so they stay — settle them in HR." : '';
        return response()->json(['count' => $n, 'message' => ($approve ? "{$n} lead(s) verified." : "{$n} approval(s) removed.") . $note]);
    }

    /**
     * "What approving does": for each admission still waiting, the owner's target for the month, what counts so far, what it would be with this one,
     * and the incentive it would create. Only when the company counts approved admissions only.
     * @return array<int, array{target: float, achieved: float, after: float, incentive: float}>
     */
    private function impacts($leads): array
    {
        $cid = (int) auth()->user()->company_id;
        $sales = app(SalesService::class); $comp = app(StaffCompensation::class);
        $out = []; $memo = [];
        foreach ($leads as $l) {
            if ($l->stage !== 'enrolled' || $l->verified_at || !$l->assigned_to) { continue; }
            $sale = ListingSale::where('company_id', $cid)->where('lead_id', $l->id)->first();
            $amount = (float) ($sale?->amount ?? $l->sale_value ?? 0);
            if ($amount <= 0) { continue; }
            $day = ($sale?->sold_at ?? $l->enrolled_at ?? now());
            $month = Carbon::parse($day)->format('Y-m');
            $memo[$l->assigned_to . $month] ??= [
                'target'   => round($comp->monthlyTarget($cid, (int) $l->assigned_to, $month), 2),
                'achieved' => round((float) ListingSale::counted($cid)->where('staff_id', $l->assigned_to)->whereBetween('sold_at', [Carbon::parse($month . '-01')->toDateString(), Carbon::parse($month . '-01')->endOfMonth()->toDateString()])->sum('amount'), 2),
            ];
            $m = $memo[$l->assigned_to . $month];
            $out[$l->id] = ['target' => $m['target'], 'achieved' => $m['achieved'], 'after' => round($m['achieved'] + $amount, 2), 'incentive' => $sales->estimateIncentive($cid, $l->listing_id, $amount)];
        }
        return $out;
    }
}
