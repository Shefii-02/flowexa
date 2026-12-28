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

    /** GET /leads/handovers — the Transfer Leads list: every transfer / cover with who, to whom, why, when and its status. Managers see all; staff only those they sent, received or ordered. */
    public function list(Request $request): JsonResponse
    {
        $u = auth()->user();
        $all = $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('leads.manage');
        $mine = $u->leadOwnerIds();
        $rows = LeadHandover::where('company_id', $this->cid())
            ->when(! $all, fn ($q) => $q->where(fn ($w) => $w->whereIn('from_user_id', $mine)->orWhereIn('to_user_id', $mine)->orWhereIn('created_by', $mine)))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->orderByDesc('id')->limit(300)->get();
        $names = DB::table('users')->whereIn('id', $rows->flatMap(fn ($h) => [$h->from_user_id, $h->to_user_id, $h->created_by, $h->ended_by])->filter()->unique())->pluck('name', 'id');
        $leads = DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $rows->pluck('lead_id'))->get(['l.id', 'l.assigned_to', 'c.name'])->keyBy('id');
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[$id] ?? 'Unknown'] : null;
        return response()->json(['can_act' => $all, 'data' => $rows->map(fn ($h) => [
            'id' => $h->id, 'lead_id' => $h->lead_id, 'lead_name' => $leads[$h->lead_id]->name ?? 'Lead #' . $h->lead_id, 'type' => $h->type, 'status' => $h->status,
            'reason' => $h->reason, 'notes' => $h->notes, 'from' => $who($h->from_user_id), 'to' => $who($h->to_user_id), 'by' => $who($h->created_by), 'ended_by' => $who($h->ended_by),
            'tasks' => count((array) $h->task_ids), 'created_at' => $h->created_at?->toIso8601String(), 'starts_at' => $h->starts_at?->toIso8601String(), 'ends_at' => $h->ends_at?->toIso8601String(), 'ended_at' => $h->ended_at?->toIso8601String(),
            'can_recall' => $all && $h->type === 'temporary' && $h->status === 'active',
            'can_rollback' => $all && $h->type === 'permanent' && $h->status === 'permanent' && $h->from_user_id && (int) ($leads[$h->lead_id]->assigned_to ?? 0) === (int) $h->to_user_id,
        ])->values()]);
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
