<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\LeadSwitchRequest;
use App\Models\User;
use App\Modules\Lead\Repositories\LeadRepository;
use App\Services\StaffPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Switch leads" requests: someone without the right to move leads asks for some of theirs to go to a colleague; a manager
 * (leads.manage) approves — the leads move and both people are told — or rejects it with a note.
 */
class LeadSwitchRequestController extends Controller
{
    private function cid(): int { return (int) auth()->user()->company_id; }
    private function manager(): bool { $u = auth()->user(); return $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('leads.manage'); }

    // GET /leads/switch-requests?status=&q=&from_user=&to_user=&date_from=&date_to= — managers see all, everyone else their own; `counts` = per status under the same filters
    public function index(Request $r): JsonResponse
    {
        $base = fn () => LeadSwitchRequest::where('company_id', $this->cid())
            ->when(! $this->manager(), fn ($q) => $q->where('requested_by', auth()->id()))
            ->when($r->filled('from_user'), fn ($q) => $q->where('requested_by', (int) $r->query('from_user')))
            ->when($r->filled('to_user'), fn ($q) => $q->where('to_user_id', (int) $r->query('to_user')))
            ->when($r->filled('date_from'), fn ($q) => $q->whereDate('created_at', '>=', $r->query('date_from')))
            ->when($r->filled('date_to'), fn ($q) => $q->whereDate('created_at', '<=', $r->query('date_to')))
            ->when($r->filled('q'), function ($q) use ($r) {   // the reason, a staff name, or the name of a lead in the request
                $t = trim((string) $r->query('q'));
                $leadIds = DB::table('leads')->join('contacts', 'contacts.id', '=', 'leads.contact_id')->where('leads.company_id', $this->cid())->where('contacts.name', 'like', "%{$t}%")->limit(200)->pluck('leads.id');
                $q->where(fn ($w) => $w->where('reason', 'like', "%{$t}%")
                    ->orWhereIn('requested_by', User::where('company_id', $this->cid())->where('name', 'like', "%{$t}%")->pluck('id'))
                    ->orWhereIn('to_user_id', User::where('company_id', $this->cid())->where('name', 'like', "%{$t}%")->pluck('id'))
                    ->when($leadIds->isNotEmpty(), fn ($x) => $x->orWhere(fn ($y) => $leadIds->each(fn ($id) => $y->orWhereJsonContains('lead_ids', (int) $id)))));
            });
        $counts = $base()->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $rows = $base()->with('requester:id,name', 'target:id,name', 'reviewer:id,name')->latest('id')
            ->when($r->filled('status'), fn ($q) => $q->where('status', $r->query('status')))->limit(300)->get();
        $names = DB::table('leads')->join('contacts', 'contacts.id', '=', 'leads.contact_id')->whereIn('leads.id', $rows->pluck('lead_ids')->flatten()->unique())->pluck('contacts.name', 'leads.id');
        $mine = auth()->user()->leadOwnerIds();
        $allIds = $rows->pluck('lead_ids')->flatten()->unique();
        $info = DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $allIds)->get(['l.id', 'l.stage', 'l.assigned_to', 'l.original_owner_id', 'l.created_at', 'c.phone'])->keyBy('id');
        $holders = $info->pluck('assigned_to', 'id');
        $nextFu = DB::table('crm_tasks')->where('type', 'followup')->where('status', 'open')->whereIn('lead_id', $allIds)->selectRaw('lead_id, min(due_at) d')->groupBy('lead_id')->pluck('d', 'lead_id');
        $lastAct = DB::table('lead_events')->whereIn('lead_id', $allIds)->selectRaw('lead_id, max(created_at) d')->groupBy('lead_id')->pluck('d', 'lead_id');
        $owners = User::whereIn('id', $info->pluck('assigned_to')->merge($info->pluck('original_owner_id'))->filter()->unique())->pluck('name', 'id');
        $iso = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
        $canOpen = fn ($id) => $this->manager() || in_array((int) ($holders[$id] ?? 0), $mine, true);   // a lead that moved away no longer opens for its old holder
        return response()->json(['can_review' => $this->manager(), 'needs_approval' => \App\Modules\Lead\Services\LeadRules::get($this->cid())['switch_approval'] === 'required',
            'pending' => (int) ($counts['pending'] ?? 0), 'counts' => $counts,
            'data' => $rows->map(fn ($x) => $x->toArray() + ['auto' => $x->status === 'approved' && (int) $x->reviewed_by === (int) $x->requested_by,
                'lead_names' => collect($x->lead_ids)->take(5)->map(fn ($id) => $names[$id] ?? "Lead #$id")->values(),
                'leads' => collect($x->lead_ids)->take(100)->map(fn ($id) => ['id' => (int) $id, 'name' => $names[$id] ?? "Lead #$id", 'can_open' => $canOpen($id),
                    'phone' => $info[$id]->phone ?? null, 'stage' => $info[$id]->stage ?? null, 'created_at' => $iso($info[$id]->created_at ?? null), 'next_follow_up_at' => $iso($nextFu[$id] ?? null), 'last_active_at' => $iso($lastAct[$id] ?? null),
                    'current_owner' => $owners[$info[$id]->assigned_to ?? 0] ?? null, 'original_owner' => $owners[$info[$id]->original_owner_id ?? 0] ?? null])->values()])]);
    }

    // GET /leads/switch-targets — the colleagues leads can be switched to (active, role can open leads). Needs only leads.view, so people without
    // the staff-list permission (a Sales team member) still get a list to pick from.
    public function targets(): JsonResponse
    {
        $me = auth()->id();
        $rows = User::where('company_id', $this->cid())->where('is_active', true)->where('id', '!=', $me)->with('role')->orderBy('name')->get()
            ->filter(fn ($m) => $m->hasAnyPermission(['leads.view', 'leads.manage']))
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'department' => $m->department ?? null])->values();
        return response()->json(['data' => $rows]);
    }

    // GET /leads/staff-options — the people the transfer / switch pages offer in their From / To / staff pickers. Needs only leads.view (no staff-list permission):
    // a manager gets everyone active in the company, anyone else themselves and the staff under their "Accessible users".
    public function staffOptions(Request $request): JsonResponse
    {
        $u = auth()->user();
        // ?with_inactive=1 (managers): also people who have left or been deactivated — their transfers and switches still belong in the history pickers
        $withInactive = $request->boolean('with_inactive') && $this->manager();
        $rows = User::where('company_id', $this->cid())->when(! $withInactive, fn ($q) => $q->where('is_active', true))
            ->when(! $this->manager(), fn ($q) => $q->whereIn('id', $u->leadOwnerIds()))->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'is_active']);
        return response()->json(['data' => $rows->map(fn ($m) => ['id' => $m->id, 'name' => $m->name . ($m->is_active ? '' : ' (inactive)'), 'active' => (bool) $m->is_active])->values()]);
    }

    // POST /leads/switch-requests { lead_ids[], to_user_id, reason }
    public function store(Request $r): JsonResponse
    {
        $d = $r->validate(['lead_ids' => 'required|array|min:1|max:500', 'lead_ids.*' => 'integer', 'to_user_id' => 'required|integer', 'reason' => 'required|string|max:500', 'from_user_id' => 'nullable|integer']);
        $u = auth()->user();
        $to = User::where('company_id', $this->cid())->where('is_active', true)->find($d['to_user_id']);
        if (! $to) { throw ValidationException::withMessages(['to_user_id' => 'Pick an active employee.']); }
        if (! $to->loadMissing('role')->hasAnyPermission(['leads.view', 'leads.manage'])) { throw ValidationException::withMessages(['to_user_id' => "{$to->name}'s role cannot open leads."]); }

        // a manager can switch ANYONE's leads (they approve it themselves); everyone else switches their own
        $fromId = (int) ($d['from_user_id'] ?? $u->id);
        $onBehalf = $fromId !== (int) $u->id;
        if ($onBehalf) {
            abort_unless($this->manager(), 403, "Only a lead manager can switch another person's leads.");
            $from = User::where('company_id', $this->cid())->find($fromId);
            if (! $from) { throw ValidationException::withMessages(['from_user_id' => 'Pick an employee of this company.']); }
        } else { $from = $u; }

        $ids = Lead::where('company_id', $this->cid())->whereIn('id', $d['lead_ids'])
            ->when($onBehalf, fn ($q) => $q->where('assigned_to', $fromId), fn ($q) => $q->whereIn('assigned_to', $u->leadOwnerIds()))->pluck('id')->all();
        if (! $ids) { throw ValidationException::withMessages(['lead_ids' => $onBehalf ? "None of those leads is with {$from->name}." : 'You can only ask to switch leads that are assigned to you.']); }
        $ids = array_values(array_diff($ids, $this->alreadyPending()));
        if (! $ids) { throw ValidationException::withMessages(['lead_ids' => 'Those leads already have a switch request waiting for approval.']); }
        if ((int) $to->id === $fromId) { throw ValidationException::withMessages(['to_user_id' => 'Pick someone else.']); }

        $req = LeadSwitchRequest::create(['company_id' => $this->cid(), 'requested_by' => $fromId, 'to_user_id' => $to->id, 'lead_ids' => $ids, 'lead_count' => count($ids), 'reason' => $d['reason']]);
        Lead::whereIn('id', $ids)->get()->each(fn ($l) => $this->log($l, 'switch_requested', $req));
        $needsApproval = \App\Modules\Lead\Services\LeadRules::get($this->cid())['switch_approval'] === 'required';
        foreach (User::where('company_id', $this->cid())->where('is_active', true)->get(['id', 'role_id', 'company_id'])->filter(fn ($m) => ! $onBehalf && $needsApproval && $m->id !== $u->id && ($m->isOwner() || $m->hasPermission('leads.manage'))) as $m) {
            StaffPush::toStaff($m->id, 'new_lead_alert', 'switch_request', 'Switch leads request', "{$u->name} asks to move " . count($ids) . " lead(s) to {$to->name}.", ['action' => 'open_switch_requests']);
        }
        if ($onBehalf || ! $needsApproval) {   // a manager's own switch, or a company that asks for no approval: the leads move now
            $moved = $this->move($req, $to, app(LeadRepository::class), $u->id);
            $req->update(['status' => 'approved', 'reviewed_by' => $u->id, 'reviewed_at' => now(), 'review_note' => $onBehalf ? "Switched by {$u->name} (manager)" : 'Auto-approved — no approval needed', 'moved_count' => $moved]);
            StaffPush::toStaff($to->id, 'new_lead_alert', 'lead_assigned', 'Leads switched to you', "{$moved} lead(s) were switched to you by {$u->name}.", ['action' => 'open_leads']);
            if ($onBehalf) { StaffPush::toStaff($fromId, 'new_lead_alert', 'switch_request', 'Leads switched', "{$u->name} moved {$moved} of your lead(s) to {$to->name}.", ['action' => 'open_leads']); }
            return response()->json(['data' => $req->fresh(), 'message' => "{$moved} lead(s) switched from {$from->name} to {$to->name}." . (count($ids) > $moved ? ' ' . (count($ids) - $moved) . " stayed with {$from->name} (the new owner is at their lead limit, or the lead had changed)." : '')], 201);
        }
        return response()->json(['data' => $req->fresh(), 'message' => count($ids) . ' lead(s) sent for approval.'], 201);
    }

    /** One timeline entry per lead: who asked, from whom, to whom, why — so the lead's activity tells the whole story. */
    private function log(Lead $lead, string $event, LeadSwitchRequest $req, array $extra = []): void
    {
        $names = User::whereIn('id', array_filter([$req->requested_by, $req->to_user_id, auth()->id()]))->pluck('name', 'id');
        LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => auth()->id(), 'event' => $event, 'payload' => [
            'request' => $req->id, 'from' => (int) $req->requested_by, 'from_name' => $names[$req->requested_by] ?? null, 'to' => (int) $req->to_user_id, 'to_name' => $names[$req->to_user_id] ?? null,
            'reason' => $req->reason, 'by_name' => $names[auth()->id()] ?? null,
        ] + $extra]);
        \App\Models\LeadActivity::logMove((int) $lead->company_id, (int) $lead->id, ['switch_requested' => 'Switch requested', 'switch_approved' => 'Switched', 'switch_rejected' => 'Switch rejected', 'switch_withdrawn' => 'Switch request withdrawn'][$event] ?? 'Switch',
            (int) $req->requested_by, (int) $req->to_user_id, $req->reason, auth()->id(), ! empty($extra['note']) ? 'note: ' . $extra['note'] : null);
    }

    /** Moves the request's leads (still with the requester, still open) to $to, within $to's lead limit; logs each on the lead's timeline. @return int how many moved */
    private function move(LeadSwitchRequest $req, User $to, LeadRepository $repo, int $by, ?string $note = null): int
    {
        $moved = 0;
        DB::transaction(function () use ($req, $to, $repo, $by, $note, &$moved) {
            $room = max(0, (int) $to->max_leads - Lead::where('company_id', $this->cid())->where('assigned_to', $to->id)->whereNotIn('stage', ['enrolled', 'lost'])->count());
            foreach (Lead::where('company_id', $this->cid())->whereIn('id', $req->lead_ids)->where('assigned_to', $req->requested_by)->whereNotIn('stage', ['enrolled', 'lost'])->get() as $lead) {
                if ($room <= 0) { continue; }   // the new owner's lead limit holds — the rest stay with the requester
                $room--;
                \App\Models\LeadActivity::$quietMoves = true;   // the switch writes its own line below
                try { $repo->assign($lead, $to->id, $by); } finally { \App\Models\LeadActivity::$quietMoves = false; }
                \App\Models\CrmTask::where('company_id', $this->cid())->where('lead_id', $lead->id)->where('status', 'open')->where('assigned_to', $req->requested_by)->update(['assigned_to' => $to->id]);
                $this->log($lead, 'switch_approved', $req, ['note' => $note]);
                $moved++;
            }
        });
        return $moved;
    }

    /** @return int[] lead ids that sit in a pending request */
    private function alreadyPending(): array
    {
        return LeadSwitchRequest::where('company_id', $this->cid())->where('status', 'pending')->pluck('lead_ids')->flatten()->map(fn ($i) => (int) $i)->all();
    }

    // POST /leads/switch-requests/{id}/review { decision: approved|rejected, note }
    public function review(Request $r, int $id, LeadRepository $repo): JsonResponse
    {
        abort_unless($this->manager(), 403, 'Only a lead manager can approve switch requests.');
        $d = $r->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:255']);
        $req = LeadSwitchRequest::where('company_id', $this->cid())->findOrFail($id);
        if ($req->status !== 'pending') { throw ValidationException::withMessages(['decision' => "This request is already {$req->status}."]); }

        $moved = 0;
        if ($d['decision'] === 'approved') {
            $to = User::where('company_id', $this->cid())->where('is_active', true)->find($req->to_user_id);
            if (! $to) { throw ValidationException::withMessages(['decision' => 'The employee it was meant for is no longer active — reject it and ask for a new one.']); }
            $moved = $this->move($req, $to, $repo, (int) auth()->id(), $d['note'] ?? null);
            StaffPush::toStaff($to->id, 'new_lead_alert', 'lead_assigned', 'Leads switched to you', "{$moved} lead(s) were switched to you.", ['action' => 'open_leads']);
        }
        if ($d['decision'] === 'rejected') { Lead::whereIn('id', $req->lead_ids)->get()->each(fn ($l) => $this->log($l, 'switch_rejected', $req, ['note' => $d['note'] ?? null])); }
        $req->update(['status' => $d['decision'], 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $d['note'] ?? null, 'moved_count' => $moved]);
        StaffPush::toStaff((int) $req->requested_by, 'new_lead_alert', 'switch_request', $d['decision'] === 'approved' ? 'Switch request approved' : 'Switch request rejected',
            $d['decision'] === 'approved' ? "{$moved} lead(s) were moved." : ($d['note'] ?: 'Your switch request was not approved.'), ['action' => 'open_leads']);

        return response()->json(['data' => $req->fresh(), 'message' => $d['decision'] === 'approved' ? "{$moved} lead(s) moved." . (count($req->lead_ids) > $moved ? ' ' . (count($req->lead_ids) - $moved) . ' stayed with the requester (the new owner is at their lead limit, or the lead had changed).' : '') : 'Request rejected.']);
    }

    // DELETE /leads/switch-requests/{id} — the requester withdraws a waiting one
    public function cancel(int $id): JsonResponse
    {
        $req = LeadSwitchRequest::where('company_id', $this->cid())->where('requested_by', auth()->id())->where('status', 'pending')->findOrFail($id);
        $req->update(['status' => 'cancelled']);
        Lead::whereIn('id', $req->lead_ids)->get()->each(fn ($l) => $this->log($l, 'switch_withdrawn', $req));
        return response()->json(['message' => 'Request withdrawn.']);
    }

    // POST /leads/rebalance { user_id } — someone holds more open leads than their limit: the extra ones (untouched, newest first) go to colleagues who have room
    public function rebalance(Request $r, \App\Services\LeadAssignment\LeadHandoverService $svc): JsonResponse
    {
        abort_unless($this->manager(), 403, 'Only a lead manager can rebalance leads.');
        $d = $r->validate(['user_id' => 'required|integer']);
        $u = User::where('company_id', $this->cid())->findOrFail($d['user_id']);
        $cap = (int) $u->max_leads;
        abort_if($cap <= 0, 422, "{$u->name} has no lead limit set (0 means they take no leads).");
        $open = Lead::where('company_id', $this->cid())->where('assigned_to', $u->id)->whereNotIn('stage', ['enrolled', 'lost'])
            ->orderByRaw("(stage = 'new' AND NOT EXISTS (SELECT 1 FROM lead_activities a WHERE a.lead_id = leads.id)) DESC")->orderByDesc('id')->get(['id']);
        $extra = $open->count() - $cap;
        if ($extra <= 0) { return response()->json(['message' => "{$u->name} is within their limit ({$open->count()}/{$cap}).", 'moved' => 0]); }
        $res = $svc->handOver($this->cid(), (int) $u->id, 'over their lead limit', auth()->id(), $open->take($extra)->pluck('id')->all());
        return response()->json(['message' => "{$res['moved']} of {$extra} extra lead(s) moved to colleagues" . ($res['left'] ? "; {$res['left']} could not be placed (everyone is at their limit or away)." : '.'), 'moved' => $res['moved'], 'left' => $res['left']]);
    }

    // POST /leads/hand-over { from_user_id, reason? } — a manager hands everything of one person to the team now (on leave, left, …)
    public function handOver(Request $r, \App\Services\LeadAssignment\LeadHandoverService $svc): JsonResponse
    {
        abort_unless($this->manager(), 403, 'Only a lead manager can hand over leads.');
        $d = $r->validate(['from_user_id' => 'required|integer', 'reason' => 'nullable|string|max:60']);
        abort_unless(User::where('company_id', $this->cid())->whereKey($d['from_user_id'])->exists(), 404);
        $res = $svc->handOver($this->cid(), (int) $d['from_user_id'], $d['reason'] ?? 'manual hand-over', auth()->id());
        $msg = "{$res['moved']} lead(s) handed over" . ($res['tasks'] ? " with {$res['tasks']} follow-up(s)" : '') . ($res['left'] ? "; {$res['left']} could not be placed (everyone is at their lead limit or away)" : '') . '.';
        return response()->json(['message' => $msg] + $res);
    }
}
