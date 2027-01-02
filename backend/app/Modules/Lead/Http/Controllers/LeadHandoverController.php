<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\Exceptions\LeadException;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Repositories\LeadRepository;
use App\Modules\Lead\Services\LeadService;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Services\CoverRequestService;
use App\Modules\Lead\Services\LeadHandoverService;
use App\Modules\Lead\Services\LeadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Lead Details → Handover: who owns the lead, who has it now, cover for leave (with an end date and recall) and permanent transfers. Needs leads.manage to change anything. */
class LeadHandoverController extends Controller
{
    public const REASONS = ['staff_on_leave', 'staff_absent', 'staff_unavailable', 'workload', 'admin_decision', 'left_company', 'other'];

    public function __construct(private LeadHandoverService $handovers) {}

    private function cid(): int { return (int) auth()->user()->company_id; }
    private function lead(int $id): Lead { return Lead::where('company_id', $this->cid())->findOrFail($id); }
    private function handover(int $id): LeadHandover { return LeadHandover::where('company_id', $this->cid())->findOrFail($id); }

    /** Can this person open leads at all? (a cover who can't would be handed work they can't see) */
    protected function canOpenLeads(int $userId): bool
    {
        return (bool) User::with('role')->find($userId)?->hasAnyPermission(['leads.view', 'leads.manage']);
    }

    /** Same capacity / role checks a normal assign applies (max leads, "cannot open leads" …). Throws LeadException. */
    protected function assertCanTakeLead(int $userId, int $companyId): void
    {
        app(LeadService::class)->ensureCanTakeLead($userId, $companyId);
    }

    /** A permanent transfer is an assignment: tell the CRM sync like the normal assign does. */
    protected function afterPermanent(Lead $lead): void
    {
        app(LeadRepository::class)->pushCrmOutbox($lead->fresh(), 'assigned');
    }

    /** The history shows notes and names, so it follows the same visibility as opening the lead. */
    protected function assertCanSee(Lead $lead): void
    {
        try { app(LeadService::class)->show($lead->id, $lead->company_id, (int) auth()->id(), auth()->user()->hasPermission('leads.view_all')); }
        catch (LeadException $e) { abort(403, $e->getMessage()); }
    }

    /** GET /leads/{lead}/handovers */
    public function index(int $lead): JsonResponse
    {
        $row = $this->lead($lead);
        $this->assertCanSee($row);
        return response()->json($this->handovers->history($row));
    }

    /** POST /leads/{lead}/handovers  { type: temporary|permanent, to_user_id, ends_on (temporary), reason, notes?, move_lead? } */
    public function store(Request $request, int $lead): JsonResponse
    {
        if (!\App\Modules\Lead\Services\LeadRules::canReassign(auth()->user(), $this->cid())) { return response()->json(['message' => 'Only the company owner can reassign leads (see Leads Settings).'], 403); }
        $row = $this->lead($lead);
        $d = $request->validate([
            'type' => ['required', 'in:temporary,permanent'], 'to_user_id' => ['required', 'integer'],
            'ends_on' => ['required_if:type,temporary', 'nullable', 'date'], 'reason' => ['required', 'string', 'in:' . implode(',', self::REASONS)],
            'notes' => ['nullable', 'string', 'max:1000'], 'move_lead' => ['nullable', 'boolean'],
        ]);
        if (!$this->canOpenLeads((int) $d['to_user_id'])) { return response()->json(['message' => 'That person\'s role cannot open leads.'], 422); }
        if ($d['type'] === 'temporary' && LeadRules::coverNeedsApproval(auth()->user(), $this->cid())) {   // the company wants the owner to approve temporary assignments
            try { $req = app(CoverRequestService::class)->request($row, (int) $d['to_user_id'], Carbon::parse($d['ends_on']), $d['reason'], $d['notes'] ?? null, (bool) ($d['move_lead'] ?? true), auth()->id()); }
            catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
            return response()->json(['request' => $req, 'message' => 'Sent to the company owner for approval — nothing changes until it is approved.'], 202);
        }
        try {
            if ($d['type'] === 'permanent') { $this->assertCanTakeLead((int) $d['to_user_id'], $this->cid()); }
            $h = $d['type'] === 'temporary'
                ? $this->handovers->temporary($row, (int) $d['to_user_id'], Carbon::parse($d['ends_on']), $d['reason'], $d['notes'] ?? null, auth()->id(), (bool) ($d['move_lead'] ?? true))
                : $this->handovers->permanent($row, (int) $d['to_user_id'], $d['reason'], $d['notes'] ?? null, auth()->id());
        } catch (LeadHandoverException | LeadException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if ($d['type'] === 'permanent') { $this->afterPermanent($row); }
        return response()->json(['handover' => $h, 'message' => $d['type'] === 'temporary' ? 'Lead covered until ' . $h->ends_at->format('d M') . '.' : 'Lead transferred.'], 201);
    }

    /**
     * GET /leads/handovers — the Transfer Leads list: every way a lead changed hands, with who, to whom, why, when and its status.
     * Sources: handovers (transfer / temporary cover), assignment-engine transfers, switch-request approvals, and plain reassignments from the lead's event log.
     * Managers see all; staff only what they sent, received or ordered.
     */
    public function list(Request $request): JsonResponse
    {
        $u = auth()->user(); $cid = $this->cid();
        $all = $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('leads.manage');
        $mine = $u->leadOwnerIds();
        $rows = [];

        foreach (LeadHandover::where('company_id', $cid)->orderByDesc('id')->limit(300)->get() as $h) {
            $rows[] = ['key' => 'h' . $h->id, 'id' => $h->id, 'source' => 'handover', 'lead_id' => $h->lead_id, 'type' => $h->type, 'status' => $h->status, 'reason' => $h->reason, 'notes' => $h->notes,
                'from' => $h->from_user_id, 'to' => $h->to_user_id, 'by' => $h->created_by, 'ended_by' => $h->ended_by, 'tasks' => count((array) $h->task_ids),
                'created_at' => $h->created_at, 'starts_at' => $h->starts_at, 'ends_at' => $h->ends_at, 'ended_at' => $h->ended_at, 'at' => $h->starts_at ?? $h->created_at];
        }
        $assign = \App\Models\LeadAssignment::where('company_id', $cid)->whereNotNull('transferred_from')->whereNotNull('lead_id')->orderByDesc('id')->limit(300)->get();
        foreach ($assign as $a) {
            $rows[] = ['key' => 'a' . $a->id, 'id' => $a->id, 'source' => 'assignment', 'lead_id' => $a->lead_id, 'type' => 'permanent', 'status' => 'transferred', 'reason' => $a->transfer_reason, 'notes' => null,
                'from' => $a->transferred_from, 'to' => $a->staff_id, 'by' => null, 'ended_by' => null, 'tasks' => 0, 'created_at' => $a->updated_at, 'starts_at' => $a->updated_at, 'ends_at' => null, 'ended_at' => null, 'at' => $a->updated_at];
        }
        $events = \App\Models\LeadEvent::where('company_id', $cid)->whereIn('event', ['switch_approved', 'assigned', 'reassigned_bulk'])->orderByDesc('id')->limit(900)->get()
            ->filter(fn ($e) => is_numeric($e->payload['from'] ?? null) && is_numeric($e->payload['to'] ?? null));
        $switched = $events->where('event', 'switch_approved');
        $near = fn ($list, $e) => $list->contains(fn ($x) => (int) $x->lead_id === (int) $e->lead_id && abs($x->created_at->diffInSeconds($e->created_at)) <= 15);
        $transferAt = collect($rows)->where('source', 'assignment');
        foreach ($events as $e) {
            $p = $e->payload; $isSwitch = $e->event === 'switch_approved';
            if (! $isSwitch && ($near($switched, $e) || $transferAt->contains(fn ($r) => (int) $r['lead_id'] === (int) $e->lead_id && abs($r['at']->diffInSeconds($e->created_at)) <= 15))) { continue; }   // already listed as the switch / transfer that caused it
            $rows[] = ['key' => 'e' . $e->id, 'id' => $e->id, 'source' => $isSwitch ? 'switch' : 'reassign', 'lead_id' => $e->lead_id, 'type' => 'permanent', 'status' => $isSwitch ? 'switched' : 'reassigned', 'reason' => $p['reason'] ?? null,
                'notes' => $p['note'] ?? null, 'from' => (int) $p['from'], 'to' => (int) $p['to'], 'by' => $e->user_id, 'ended_by' => null, 'tasks' => 0, 'created_at' => $e->created_at, 'starts_at' => $e->created_at, 'ends_at' => null, 'ended_at' => null, 'at' => $e->created_at];
        }

        $uid = (int) $request->query('user');
        $rows = collect($rows)
            ->filter(fn ($r) => $all || array_intersect([(int) $r['from'], (int) $r['to'], (int) $r['by']], $mine))
            ->when($request->filled('user'), fn ($c) => $c->filter(fn ($r) => in_array((int) $request->query('user'), [(int) $r['from'], (int) $r['to'], (int) $r['by']], true)))   // one person's history: sent away, received or ordered
            ->when($request->filled('type'), fn ($c) => $c->where('type', $request->query('type')))
            ->when($request->filled('status'), fn ($c) => $c->where('status', $request->query('status')))
            ->when($request->filled('from_user'), fn ($c) => $c->filter(fn ($r) => (int) $r['from'] === (int) $request->query('from_user')))
            ->when($request->filled('to_user'), fn ($c) => $c->filter(fn ($r) => (int) $r['to'] === (int) $request->query('to_user')))
            ->when($request->filled('reason'), fn ($c) => $c->filter(fn ($r) => stripos((string) $r['reason'], str_replace(' ', '_', (string) $request->query('reason'))) !== false))
            ->when($request->filled('date_from'), fn ($c) => $c->filter(fn ($r) => $r['at'] && $r['at']->toDateString() >= $request->query('date_from')))
            ->when($request->filled('date_to'), fn ($c) => $c->filter(fn ($r) => $r['at'] && $r['at']->toDateString() <= $request->query('date_to')))
            ->sortByDesc(fn ($r) => $r['at']?->getTimestamp() ?? 0)->values();
        $summary = $uid ? ['sent_away' => $rows->filter(fn ($r) => (int) $r['from'] === $uid)->count(), 'received' => $rows->filter(fn ($r) => (int) $r['to'] === $uid)->count(), 'ordered' => $rows->filter(fn ($r) => (int) $r['by'] === $uid)->count()] : null;
        $rows = $rows->take(300)->values();

        $leads = DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $rows->pluck('lead_id')->unique())->get(['l.id', 'l.assigned_to', 'l.original_owner_id', 'l.stage', 'l.created_at', 'l.sale_value', 'l.enrolled_at', 'l.verified_at', 'l.verification_rejected_at', 'c.name', 'c.phone'])->keyBy('id');
        if ($request->filled('lead_stage')) {   // the lead's status now
            $rows = $rows->filter(fn ($r) => ($leads[$r['lead_id']]->stage ?? null) === $request->query('lead_stage'))->values();
        }
        if ($request->filled('q')) {   // search the lead's name
            $needle = mb_strtolower(trim((string) $request->query('q')));
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower((string) ($leads[$r['lead_id']]->name ?? '')), $needle) || (string) $r['lead_id'] === $needle)->values();
        }
        $derived = [];   // older leads moved before the original owner was recorded: the person they first came from
        $noOrig = $rows->pluck('lead_id')->unique()->filter(fn ($id) => ! ($leads[$id]->original_owner_id ?? null))->all();
        if ($noOrig) {
            foreach (DB::table('lead_events')->whereIn('lead_id', $noOrig)->whereIn('event', ['assigned', 'reassigned_bulk', 'handover_permanent', 'handover_temporary', 'handed_over'])->orderBy('id')->get(['lead_id', 'payload']) as $ev) {
                if (isset($derived[$ev->lead_id])) { continue; }
                $pl = json_decode($ev->payload, true) ?: [];
                $v = is_numeric($pl['from'] ?? null) ? $pl['from'] : (is_numeric($pl['to'] ?? null) ? $pl['to'] : null);
                if ($v) { $derived[$ev->lead_id] = (int) $v; }
            }
        }
        $origOf = fn ($leadId) => (int) (($leads[$leadId]->original_owner_id ?? null) ?: ($derived[$leadId] ?? 0));
        $ids = $rows->flatMap(fn ($r) => [$r['from'], $r['to'], $r['by'], $r['ended_by']])->merge($leads->pluck('original_owner_id'))->merge(array_values($derived))->filter()->unique();
        $names = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');
        $leadIds = $rows->pluck('lead_id')->unique();
        $nextFu = DB::table('crm_tasks')->where('type', 'followup')->where('status', 'open')->whereIn('lead_id', $leadIds)->selectRaw('lead_id, min(due_at) d')->groupBy('lead_id')->pluck('d', 'lead_id');   // each lead's next follow-up
        $lastAct = DB::table('lead_events')->whereIn('lead_id', $leadIds)->selectRaw('lead_id, max(created_at) d')->groupBy('lead_id')->pluck('d', 'lead_id');                                           // …and when anything last happened on it
        $stamp = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        // who completed each admission (the closer role), for the converted-and-transferred review list
        $closers = (\Illuminate\Support\Facades\Schema::hasTable('lead_roles'))
            ? DB::table('lead_roles as r')->join('users as u', 'u.id', '=', 'r.user_id')->where('r.role', 'closer')->whereNull('r.ended_at')->whereIn('r.lead_id', $leadIds)->orderByDesc('r.is_primary')->get(['r.lead_id', 'u.name'])->unique('lead_id')->pluck('name', 'lead_id')
            : collect();
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[$id] ?? 'Unknown'] : null;
        $iso = fn ($d) => $d?->toIso8601String();

        $seen = [];
        return response()->json(['can_act' => $all, 'summary' => $summary, 'data' => $rows->map(function ($r) use ($who, $leads, $all, $iso, $mine, $stamp, $nextFu, $lastAct, $origOf, $closers, &$seen) {
            $holder = (int) ($leads[$r['lead_id']]->assigned_to ?? 0);
            $r['lead_name'] = $leads[$r['lead_id']]->name ?? 'Lead #' . $r['lead_id'];
            $r['original_owner'] = $who($origOf($r['lead_id']) ?: null);
            $r['lead_stage'] = $leads[$r['lead_id']]->stage ?? null;   // where the lead stands now
            $r['lead_phone'] = $leads[$r['lead_id']]->phone ?? null;
            $lx = $leads[$r['lead_id']] ?? null;
            $r['sale_value'] = $lx?->sale_value; $r['enrolled_at'] = $stamp($lx?->enrolled_at);
            $r['admission_status'] = ($lx?->stage === 'enrolled') ? ($lx->verified_at ? 'approved' : ($lx->verification_rejected_at ? 'rejected' : 'pending')) : null;   // confirmation pending / approved / rejected
            $r['closer'] = $closers[$r['lead_id']] ?? null;
            $r['lead_created_at'] = $stamp($leads[$r['lead_id']]->created_at ?? null);
            $r['next_follow_up_at'] = $stamp($nextFu[$r['lead_id']] ?? null);
            $r['last_active_at'] = $stamp($lastAct[$r['lead_id']] ?? null);
            $r['current_owner'] = $who($holder ?: null);
            $first = ! isset($seen[$r['lead_id']]); $seen[$r['lead_id']] = true;   // one "back to the original owner" button per lead — on its newest row
            $r['can_return_original'] = $all && $first && $holder && $origOf($r['lead_id']) && $holder !== $origOf($r['lead_id']) && ($leads[$r['lead_id']]->stage ?? null) !== 'enrolled';   // an enrolled lead stays with who converted it
            $r['from'] = $who($r['from']); $r['to'] = $who($r['to']); $r['by'] = $who($r['by']); $r['ended_by'] = $who($r['ended_by']);
            foreach (['created_at', 'starts_at', 'ends_at', 'ended_at'] as $k) { $r[$k] = $iso($r[$k]); }
            unset($r['at']);
            $r['can_open'] = $all || in_array($holder, $mine, true) || in_array((int) ($leads[$r['lead_id']]->original_owner_id ?? 0), $mine, true);   // a lead moved to someone else no longer opens for the person who sent it away
            $r['can_recall'] = $all && $r['source'] === 'handover' && $r['type'] === 'temporary' && $r['status'] === 'active';
            $r['can_rollback'] = $all && $r['from'] && $holder === (int) ($r['to']['id'] ?? 0) && (
                ($r['source'] === 'handover' && $r['type'] === 'permanent' && $r['status'] === 'permanent') || $r['source'] === 'assignment');
            return $r;
        })->all()]);
    }

    /** GET /leads/handover-candidates?from_user_id=&stage=&q=&sort=&dir= — the open leads one person holds, to pick from before handing over. */
    public function candidates(Request $request): JsonResponse
    {
        $d = $request->validate(['from_user_id' => ['required', 'integer'], 'stage' => ['nullable', 'string', 'max:40'], 'q' => ['nullable', 'string', 'max:80'],
            'sort' => ['nullable', 'in:created,name,stage,next_follow_up,tasks'], 'dir' => ['nullable', 'in:asc,desc']]);
        $cid = $this->cid();
        $closed = array_merge(\App\Modules\Lead\Services\LeadStageService::keysOfType($cid, 'won'), \App\Modules\Lead\Services\LeadStageService::keysOfType($cid, 'lost'));
        $base = fn () => DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->where('l.company_id', $cid)->whereNull('l.deleted_at')
            ->where('l.assigned_to', (int) $d['from_user_id'])->whereNotIn('l.stage', $closed);
        $byStage = $base()->selectRaw('l.stage, count(*) n')->groupBy('l.stage')->pluck('n', 'stage');
        $rows = $base()->when(! empty($d['stage']) && $d['stage'] !== 'all', fn ($q) => $q->where('l.stage', $d['stage']))
            ->when(! empty($d['q']), fn ($q) => $q->where(fn ($w) => $w->where('c.name', 'like', "%{$d['q']}%")->orWhere('c.phone', 'like', "%{$d['q']}%")))
            ->select(['l.id', 'l.stage', 'l.created_at', 'c.name', 'c.phone'])
            ->selectSub(DB::table('crm_tasks')->selectRaw('count(*)')->whereColumn('crm_tasks.lead_id', 'l.id')->where('status', 'open'), 'open_tasks')
            ->selectSub(DB::table('crm_tasks')->select('due_at')->whereColumn('crm_tasks.lead_id', 'l.id')->where('type', 'followup')->where('status', 'open')->orderBy('due_at')->limit(1), 'next_follow_up_at')
            ->orderBy(['created' => 'l.created_at', 'name' => 'c.name', 'stage' => 'l.stage', 'next_follow_up' => 'next_follow_up_at', 'tasks' => 'open_tasks'][$d['sort'] ?? 'created'], $d['dir'] ?? 'desc')
            ->limit(1000)->get();
        return response()->json(['count' => $rows->count(), 'open_tasks' => (int) $rows->sum('open_tasks'), 'by_stage' => $byStage, 'data' => $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'name' => $r->name ?: 'Lead #' . $r->id, 'phone' => $r->phone, 'stage' => $r->stage, 'open_tasks' => (int) $r->open_tasks,
            'next_follow_up_at' => $r->next_follow_up_at ? Carbon::parse($r->next_follow_up_at)->toIso8601String() : null, 'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
        ])->values()]);
    }

    /** POST /leads/handover-bulk { lead_ids[], to_user_id, type, ends_on?, reason, notes?, move_lead? } — hand the chosen leads (with their open follow-ups and tasks) to one person */
    public function bulk(Request $request): JsonResponse
    {
        if (!LeadRules::canReassign(auth()->user(), $this->cid())) { return response()->json(['message' => 'Only the company owner can reassign leads (see Leads Settings).'], 403); }
        $d = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:500'], 'lead_ids.*' => ['integer'], 'to_user_id' => ['required', 'integer'], 'type' => ['required', 'in:temporary,permanent'],
            'ends_on' => ['required_if:type,temporary', 'nullable', 'date', 'after_or_equal:today'], 'reason' => ['required', 'string', 'in:' . implode(',', self::REASONS)],
            'notes' => ['nullable', 'string', 'max:1000'], 'move_lead' => ['nullable', 'boolean'],
        ]);
        $to = (int) $d['to_user_id'];
        if (!$this->canOpenLeads($to)) { return response()->json(['message' => 'That person\'s role cannot open leads.'], 422); }
        $needs = $d['type'] === 'temporary' && LeadRules::coverNeedsApproval(auth()->user(), $this->cid());
        $done = 0; $requested = 0; $tasks = 0; $skipped = [];
        foreach (Lead::where('company_id', $this->cid())->whereIn('id', $d['lead_ids'])->orderBy('id')->get() as $lead) {
            try {
                if ((int) $lead->assigned_to === $to) { $skipped[] = ['lead_id' => $lead->id, 'why' => 'Already with that person.']; continue; }
                if ($d['type'] === 'permanent') { $this->assertCanTakeLead($to, $this->cid()); }
                if ($needs) { app(CoverRequestService::class)->request($lead, $to, Carbon::parse($d['ends_on']), $d['reason'], $d['notes'] ?? null, (bool) ($d['move_lead'] ?? true), auth()->id()); $requested++; continue; }
                $h = $d['type'] === 'temporary'
                    ? $this->handovers->temporary($lead, $to, Carbon::parse($d['ends_on']), $d['reason'], $d['notes'] ?? null, auth()->id(), (bool) ($d['move_lead'] ?? true))
                    : $this->handovers->permanent($lead, $to, $d['reason'], $d['notes'] ?? null, auth()->id());
                if ($d['type'] === 'permanent') { $this->afterPermanent($lead); }
                $done++; $tasks += count((array) $h->task_ids);
            } catch (LeadHandoverException | LeadException $e) { $skipped[] = ['lead_id' => $lead->id, 'why' => $e->getMessage()]; }
        }
        $msg = $requested ? "Sent {$requested} lead(s) to the company owner for approval — nothing moves until it is approved." : "{$done} lead(s) handed over with {$tasks} follow-up(s) / task(s).";
        return response()->json(['done' => $done, 'requested' => $requested, 'tasks' => $tasks, 'skipped' => $skipped, 'message' => $msg . ($skipped ? ' ' . count($skipped) . ' skipped.' : '')]);
    }

    /** POST /leads/handovers/bulk-undo { ids[] } — recall running covers and roll back transfers, several at once */
    public function bulkUndo(Request $request): JsonResponse
    {
        $d = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer'], 'reason' => ['nullable', 'string', 'max:255']]);
        $undone = 0; $skipped = [];
        foreach (LeadHandover::where('company_id', $this->cid())->whereIn('id', $d['ids'])->get() as $h) {
            try {
                if ($h->type === 'temporary') { $this->handovers->recall($h, auth()->id()); } else { $this->handovers->rollback($h, auth()->id(), $d['reason'] ?? null); }
                $undone++;
            } catch (LeadHandoverException $e) { $skipped[] = ['id' => $h->id, 'why' => $e->getMessage()]; }
        }
        return response()->json(['undone' => $undone, 'skipped' => $skipped, 'message' => "{$undone} handed back." . ($skipped ? ' ' . count($skipped) . ' could not be undone.' : '')]);
    }

    /** POST /leads/handovers/return-to-original { lead_id, reason? } — the admin sends a lead (and its open follow-ups) back to its original owner, whoever has it now */
    public function returnToOriginal(Request $request): JsonResponse
    {
        $d = $request->validate(['lead_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:255']]);
        $lead = $this->lead((int) $d['lead_id']);
        if ($lead->stage === 'enrolled') { return response()->json(['message' => 'An enrolled lead stays with the person who converted it.'], 422); }
        $orig = (int) $lead->backfillOriginalOwner();   // older leads: worked out from who it first came from
        if (! $orig) { return response()->json(['message' => 'This lead has no original owner on record.'], 422); }
        if ((int) $lead->assigned_to === $orig) { return response()->json(['message' => 'It is already with its original owner.'], 422); }
        try {
            $this->assertCanTakeLead($orig, $this->cid());
            $h = $this->handovers->permanent($lead, $orig, 'admin_decision', 'Rolled back to the original owner' . (! empty($d['reason']) ? ': ' . $d['reason'] : ''), auth()->id());
        } catch (LeadHandoverException | LeadException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        $this->afterPermanent($lead);
        return response()->json(['handover' => $h, 'message' => 'Lead is back with its original owner.']);
    }

    /**
     * GET /leads/transferred-converted — enrolled leads that changed hands, one row each: who handled it (everyone who had it, closed it or followed it up),
     * and the admission split as it stands (approved percentages per person, or the suggested ones). Scoped exactly like the Transfer Leads list.
     */
    public function convertedSplits(Request $request): JsonResponse
    {
        $request->query->set('lead_stage', 'enrolled');   // the list reads its filters from the query string
        $res = $this->list($request)->getData(true);
        $per = collect($res['data'])->groupBy('lead_id');
        $leads = Lead::where('company_id', $this->cid())->whereIn('id', $per->keys())->get()->keyBy('id');
        $contrib = app(\App\Modules\Lead\Services\ContributionService::class);
        $roles = \Illuminate\Support\Facades\Schema::hasTable('lead_roles')
            ? DB::table('lead_roles')->whereNull('ended_at')->whereIn('lead_id', $per->keys())->get(['lead_id', 'user_id', 'role'])->groupBy('lead_id') : collect();
        $moves = LeadHandover::whereIn('lead_id', $per->keys())->get(['lead_id', 'from_user_id', 'to_user_id'])->groupBy('lead_id');

        $data = []; $userIds = collect();
        foreach ($per as $leadId => $moveRows) {
            $lead = $leads[$leadId] ?? null; if (! $lead) { continue; }
            $latest = $moveRows->first();                                   // the list is newest first
            $people = collect([$lead->original_owner_id, $lead->assigned_to])
                ->merge($moveRows->flatMap(fn ($r) => [$r['from']['id'] ?? null, $r['to']['id'] ?? null]))
                ->merge(($moves[$leadId] ?? collect())->flatMap(fn ($m) => [$m->from_user_id, $m->to_user_id]))
                ->merge(($roles[$leadId] ?? collect())->pluck('user_id'))->filter()->map(fn ($v) => (int) $v)->unique()->values();
            $snap = null; $latestSplit = null; $hasSplits = \Illuminate\Support\Facades\Schema::hasTable('admission_splits') && \Illuminate\Support\Facades\Schema::hasTable('admission_snapshots');   // payout tables may not be migrated yet
            if ($hasSplits) { try { $snap = $contrib->current($lead); } catch (\Throwable $e) { $snap = null; } }
            try { $base = $snap ? $snap->contributions()->get()->map(fn ($c) => ['user_id' => (int) $c->user_id, 'role' => $c->role, 'target' => (float) ($c->target_percent ?? $c->share_percent), 'points' => (float) ($c->points_percent ?? $c->share_percent), 'commission' => (float) ($c->commission_percent ?? $c->share_percent), 'commission_amount' => $c->commission_amount !== null ? (float) $c->commission_amount : null])->all()
                                  : array_map(fn ($r) => ['user_id' => (int) $r['user_id'], 'role' => $r['role'], 'target' => (float) $r['percent'], 'points' => (float) $r['percent'], 'commission' => (float) $r['percent']], $contrib->proposed($lead)); }
            catch (\Throwable $e) { $base = []; }
            $base = array_map(fn ($r) => $r + ['commission_amount' => $r['commission_amount'] ?? null, 'plan_commission' => $this->planCommission($lead, (int) $r['user_id'], (float) $r['commission'])], $base);
            if ($hasSplits) { $latestSplit = DB::table('admission_splits')->where('lead_id', $leadId)->orderByDesc('id')->first(); }
            $userIds = $userIds->merge($people)->merge(array_column($base, 'user_id'));
            $data[] = ['lead_id' => (int) $leadId, 'latest' => $latest, 'moves' => $moveRows->map(fn ($r) => ['source' => $r['source'], 'type' => $r['type']])->values()->all(), 'people' => $people->all(), 'sale_value' => $lead->sale_value,
                'split' => ['status' => $latestSplit?->status === 'pending' ? 'pending' : ($hasSplits && $snap && DB::table('admission_splits')->where('lead_id', $leadId)->where('status', 'approved')->exists() ? 'approved' : 'suggested'),
                            'version' => $snap?->version, 'rows' => $base]];
        }
        $names = DB::table('users')->whereIn('id', $userIds->unique()->filter())->pluck('name', 'id');
        $roleOf = fn ($leadId, $uid) => ($roles[$leadId] ?? collect())->where('user_id', $uid)->pluck('role')->unique()->values()->all();
        foreach ($data as &$d) {
            $d['handled'] = array_map(fn ($uid) => ['id' => $uid, 'name' => $names[$uid] ?? 'Unknown', 'roles' => $roleOf($d['lead_id'], $uid)], $d['people']);
            $d['handled_count'] = count($d['handled']);
            $d['split']['rows'] = array_map(fn ($r) => $r + ['name' => $names[$r['user_id']] ?? 'Unknown'], $d['split']['rows']);
            unset($d['people']);
        }
        unset($d);
        $u = auth()->user();
        return response()->json(['can_split' => $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('leads.manage'), 'data' => $data]);
    }

    /** What the company's commission plan pays this person for the lead at their share — null when commission is off, so the screen asks for an amount by hand. */
    private function planCommission(Lead $lead, int $userId, float $sharePercent): ?float
    {
        $policy = app(\App\Modules\Lead\Services\PayoutPolicy::class)->current((int) $lead->company_id);
        if (! $policy || ($policy['mode'] ?? 'off') === 'off' || ! ($policy['commission_enabled'] ?? false)) { return null; }
        $c = $policy['commission'];
        $rule = (array) ($c['staff_rules'][$userId] ?? $c['course_rules'][$lead->listing_id] ?? []);
        $fee = (float) ($lead->sale_value ?? 0);
        $amount = ($c['basis'] ?? '') === 'fixed' ? (float) ($rule['fixed'] ?? $c['fixed_amount']) * $sharePercent / 100
            : $fee * (float) ($rule['percent'] ?? $c['percent']) / 100 * $sharePercent / 100;
        return round($amount, 2);
    }

    /** POST /leads/handovers/return-to-original-bulk { lead_ids[], reason? } — several leads back to their original owners at once */
    public function returnToOriginalBulk(Request $request): JsonResponse
    {
        $d = $request->validate(['lead_ids' => ['required', 'array', 'min:1', 'max:500'], 'lead_ids.*' => ['integer'], 'reason' => ['nullable', 'string', 'max:255']]);
        $done = 0; $skipped = [];
        foreach (Lead::where('company_id', $this->cid())->whereIn('id', $d['lead_ids'])->orderBy('id')->get() as $lead) {
            try {
                if ($lead->stage === 'enrolled') { $skipped[] = ['lead_id' => $lead->id, 'why' => 'Enrolled — it stays with the person who converted it.']; continue; }
                $orig = (int) $lead->backfillOriginalOwner();
                if (! $orig) { $skipped[] = ['lead_id' => $lead->id, 'why' => 'No original owner on record.']; continue; }
                if ((int) $lead->assigned_to === $orig) { $skipped[] = ['lead_id' => $lead->id, 'why' => 'Already with its original owner.']; continue; }
                $this->assertCanTakeLead($orig, $this->cid());
                $this->handovers->permanent($lead, $orig, 'admin_decision', 'Rolled back to the original owner' . (! empty($d['reason']) ? ': ' . $d['reason'] : ''), auth()->id());
                $this->afterPermanent($lead);
                $done++;
            } catch (LeadHandoverException | LeadException $e) { $skipped[] = ['lead_id' => $lead->id, 'why' => $e->getMessage()]; }
        }
        return response()->json(['done' => $done, 'skipped' => $skipped, 'message' => "{$done} lead(s) back with their original owner." . ($skipped ? ' ' . count($skipped) . ' skipped.' : '')]);
    }

    /** POST /leads/handovers/{id}/rollback { reason? } — undo a permanent transfer */
    public function rollback(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        try { $h = $this->handovers->rollback($this->handover($id), auth()->id(), $d['reason'] ?? null); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['handover' => $h, 'message' => 'Transfer rolled back — the lead is with the previous owner again.']);
    }

    /** POST /leads/handovers/{id}/recall */
    public function recall(int $id): JsonResponse
    {
        try { $h = $this->handovers->recall($this->handover($id), auth()->id()); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['handover' => $h, 'message' => 'Handed back.']);
    }

    /** POST /leads/handovers/{id}/extend  { ends_on } */
    public function extend(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['ends_on' => ['required', 'date']]);
        try { $h = $this->handovers->extend($this->handover($id), Carbon::parse($d['ends_on']), auth()->id()); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['handover' => $h, 'message' => 'Cover extended to ' . $h->ends_at->format('d M') . '.']);
    }

    /** GET /leads/handovers/active — the covers still running, with a flag for the ones past their end date. */
    public function active(Request $request): JsonResponse
    {
        $rows = LeadHandover::where('company_id', $this->cid())->where('type', 'temporary')->where('status', $request->query('status') === 'to_decide' ? 'to_decide' : 'active')
            ->when($request->filled('user_id'), fn ($q) => $q->where(fn ($w) => $w->where('original_owner_id', (int) $request->input('user_id'))->orWhere('to_user_id', (int) $request->input('user_id'))))
            ->orderBy('ends_at')->limit(200)->get();
        $names = DB::table('users')->whereIn('id', $rows->flatMap(fn ($h) => [$h->original_owner_id, $h->from_user_id, $h->to_user_id])->filter()->unique())->pluck('name', 'id');
        $contacts = DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $rows->pluck('lead_id'))->pluck('c.name', 'l.id');
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[$id] ?? 'Unknown'] : null;

        return response()->json(['handovers' => $rows->map(fn ($h) => [
            'id' => $h->id, 'lead_id' => $h->lead_id, 'lead_name' => $contacts[$h->lead_id] ?? 'Lead #' . $h->lead_id,
            'original_owner' => $who($h->original_owner_id), 'to' => $who($h->to_user_id), 'reason' => $h->reason, 'moved_lead' => $h->moved_lead,
            'ends_at' => $h->ends_at?->toIso8601String(), 'due' => (bool) ($h->ends_at && $h->ends_at->lte(now())), 'tasks' => count((array) $h->task_ids),
        ])->values()]);
    }

    /** POST /leads/handovers/cover-user  { from_user_id, to_user_id, until, reason?, move_lead? } — cover EVERYTHING one person holds for the days they are away. */
    public function coverUser(Request $request): JsonResponse
    {
        if (!\App\Modules\Lead\Services\LeadRules::canReassign(auth()->user(), $this->cid())) { return response()->json(['message' => 'Only the company owner can reassign leads (see Leads Settings).'], 403); }
        $d = $request->validate([
            'from_user_id' => ['required', 'integer'], 'to_user_id' => ['required', 'integer', 'different:from_user_id'], 'until' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['nullable', 'string', 'in:' . implode(',', self::REASONS)], 'move_lead' => ['nullable', 'boolean'],
        ]);
        if (!$this->canOpenLeads((int) $d['to_user_id'])) { return response()->json(['message' => 'That person\'s role cannot open leads.'], 422); }
        $closed = array_merge(\App\Modules\Lead\Services\LeadStageService::keysOfType($this->cid(), 'won'), \App\Modules\Lead\Services\LeadStageService::keysOfType($this->cid(), 'lost'));
        $covered = 0; $requested = 0; $skipped = []; $needs = LeadRules::coverNeedsApproval(auth()->user(), $this->cid());
        foreach (Lead::where('company_id', $this->cid())->where('assigned_to', $d['from_user_id'])->whereNotIn('stage', $closed)->orderBy('id')->cursor() as $lead) {
            try {
                if ($needs) { app(CoverRequestService::class)->request($lead, (int) $d['to_user_id'], Carbon::parse($d['until']), $d['reason'] ?? 'staff_on_leave', null, (bool) ($d['move_lead'] ?? true), auth()->id()); $requested++; continue; }
                $this->handovers->temporary($lead, (int) $d['to_user_id'], Carbon::parse($d['until']), $d['reason'] ?? 'staff_on_leave', null, auth()->id(), (bool) ($d['move_lead'] ?? true));
                $covered++;
            } catch (LeadHandoverException $e) { $skipped[] = ['lead_id' => $lead->id, 'why' => $e->getMessage()]; }
        }
        return response()->json([
            'covered' => $covered, 'requested' => $requested, 'skipped' => $skipped,
            'message' => $requested ? "Sent {$requested} lead(s) to the company owner for approval." . ($skipped ? ' ' . count($skipped) . ' could not be requested.' : '') : "Covered {$covered} lead(s) until " . Carbon::parse($d['until'])->format('d M') . '.' . ($skipped ? ' ' . count($skipped) . ' could not be covered.' : ''),
        ]);
    }

    /** An admin's answer for a cover that ended while the company asks: restore the work to its owner, or keep it with the cover. */
    public function returnDecision(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['choice' => 'required|in:restore,keep']);
        try { $h = $this->handovers->returnDecision($this->handover($id), $d['choice'], auth()->id()); }
        catch (LeadHandoverException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response()->json(['handover' => ['id' => $h->id, 'status' => $h->status]]);
    }
}
