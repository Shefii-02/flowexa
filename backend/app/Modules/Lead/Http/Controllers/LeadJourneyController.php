<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Modules\Lead\Exceptions\LeadException;
use App\Modules\Lead\Models\LeadHandover;
use App\Modules\Lead\Models\LeadRole;
use App\Modules\Lead\Services\LeadHandoverService;
use App\Modules\Lead\Services\LeadService;
use App\Modules\Lead\Services\SplitApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lead Details → the whole lead lifecycle in one read: ownership, every transfer, who did which follow-up, contributors and the admission split. Plus the split decisions. */
class LeadJourneyController extends Controller
{
    public function __construct(private LeadHandoverService $handovers, private SplitApprovalService $splits) {}

    private function cid(): int { return (int) auth()->user()->company_id; }
    private function lead(int $id): Lead { return Lead::where('company_id', $this->cid())->findOrFail($id); }

    protected function assertCanSee(Lead $lead): void
    {
        try { app(LeadService::class)->show($lead->id, $lead->company_id, (int) auth()->id(), auth()->user()->hasPermission('leads.view_all')); }
        catch (LeadException $e) { abort(403, $e->getMessage()); }
    }

    /** GET /leads/{lead}/journey */
    public function show(int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        $this->assertCanSee($l);
        $names = DB::table('users')->where('company_id', $l->company_id)->pluck('name', 'id');
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[$id] ?? 'Unknown'] : null;
        $hand = LeadHandover::where('lead_id', $l->id)->orderBy('id')->get();
        $active = $hand->first(fn ($h) => $h->type === 'temporary' && $h->status === 'active' || $h->status === 'to_decide');
        $latest = $hand->last();
        $holder = $this->handovers->holderId($l);
        $type = $active ? 'temporary' : (($latest && $latest->type === 'permanent' && (int) $latest->to_user_id === $holder) ? 'permanent' : 'original');
        $since = $active?->starts_at ?? ($type === 'permanent' ? $latest->starts_at : ($l->assigned_at ?? $l->created_at));
        $next = Schema::hasTable('crm_tasks') ? DB::table('crm_tasks')->where('lead_id', $l->id)->where('type', 'followup')->where('status', 'open')->min('due_at') : null;

        $timeline = $hand->map(fn ($h) => ['id' => $h->id, 'from' => $who($h->from_user_id), 'to' => $who($h->to_user_id), 'at' => $h->created_at?->toIso8601String(), 'starts_at' => $h->starts_at?->toIso8601String(), 'ends_at' => $h->ends_at?->toIso8601String(),
            'ended_at' => $h->ended_at?->toIso8601String(), 'type' => $h->type, 'reason' => $h->reason, 'notes' => $h->notes, 'by' => $who($h->created_by), 'status' => $h->status, 'moved_lead' => (bool) $h->moved_lead, 'tasks' => count((array) $h->task_ids)])->values();

        // each follow-up stays with the person who did it; the cover it happened under is looked up by time, never rewritten
        $coverAt = function (int $uid, ?string $when) use ($hand) {
            if (!$when) { return null; }
            return $hand->first(fn ($h) => (int) $h->to_user_id === $uid && $h->starts_at && $h->starts_at->lte($when) && (!$h->ended_at || $h->ended_at->gte($when)))?->id;
        };
        $follow = DB::table('lead_activities')->where('lead_id', $l->id)->orderByDesc('happened_at')->limit(200)->get()->map(fn ($a) => ['kind' => $a->kind ?? 'activity', 'staff' => $who($a->user_id), 'at' => $a->happened_at, 'method' => $a->kind, 'notes' => $a->notes, 'outcome' => $a->outcome,
            'next_follow_up_at' => $a->next_follow_up_at, 'handover_id' => $coverAt((int) $a->user_id, $a->happened_at)]);
        if (Schema::hasTable('crm_tasks')) {
            $done = DB::table('crm_tasks')->where('lead_id', $l->id)->where('type', 'followup')->where('status', 'done')->orderByDesc('completed_at')->limit(100)->get()
                ->map(fn ($t) => ['kind' => 'task', 'staff' => $who($t->assigned_to), 'at' => $t->completed_at, 'method' => 'follow-up task', 'notes' => $t->title, 'outcome' => 'done', 'next_follow_up_at' => null, 'handover_id' => $coverAt((int) $t->assigned_to, $t->completed_at)]);
            $follow = $follow->concat($done);
        }
        $follow = $follow->sortByDesc('at')->values();

        $roleRows = Schema::hasTable('lead_roles') ? LeadRole::where('lead_id', $l->id)->get() : collect();
        $people = collect([$l->original_owner_id, $l->assigned_to])->merge($hand->pluck('to_user_id'))->merge($roleRows->pluck('user_id'))->merge($follow->pluck('staff.id'))->filter()->map(fn ($v) => (int) $v)->unique();
        $contributors = $people->map(function ($uid) use ($l, $hand, $roleRows, $follow, $who) {
            $roles = [];
            if ((int) $l->original_owner_id === $uid || $roleRows->where('user_id', $uid)->where('role', 'owner')->isNotEmpty()) { $roles[] = 'owner'; }
            if ($hand->where('to_user_id', $uid)->where('type', 'temporary')->isNotEmpty()) { $roles[] = 'temporary'; }
            foreach (['follow_up', 'closer', 'receiver'] as $r) { if ($roleRows->where('user_id', $uid)->where('role', $r)->isNotEmpty()) { $roles[] = $r; } }
            $mine = $follow->where('staff.id', $uid);
            return ['user_id' => $uid, 'name' => $who($uid)['name'], 'roles' => array_values(array_unique($roles)), 'follow_ups' => $mine->count(), 'last_activity' => $mine->first()['at'] ?? null, 'periods' => $hand->where('to_user_id', $uid)->count()];
        })->values();

        $status = $l->stage !== 'enrolled' ? 'not_admitted' : ($l->verified_at ? 'approved' : ($l->verification_rejected_at ? 'rejected' : 'awaiting'));
        return response()->json([
            'overview' => ['original_owner' => $who($l->original_owner_id ?: $l->assigned_to), 'current_handler' => $who($holder), 'assignment_type' => $type, 'since' => $since ? \Illuminate\Support\Carbon::parse($since)->toIso8601String() : null,
                'expected_end' => $active?->ends_at?->toIso8601String(), 'transfers' => $hand->count(), 'stage' => $l->stage, 'next_follow_up_at' => $next, 'admission_status' => $status, 'active_handover_id' => $active?->id],
            'timeline' => $timeline, 'followups' => $follow, 'contributors' => $contributors, 'split' => $this->splits->forLead($l),
        ]);
    }

    /** POST /leads/{lead}/split/approve { rows:[{user_id,role,target,points,commission}], note? } */
    public function approve(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate(['rows' => 'required|array|min:1', 'rows.*.user_id' => 'required|integer', 'rows.*.role' => 'required|string', 'rows.*.target' => 'required|numeric', 'rows.*.points' => 'required|numeric', 'rows.*.commission' => 'required|numeric', 'note' => 'nullable|string|max:1000']);
        $l = $this->lead($lead);
        $open = DB::table('admission_splits')->where('lead_id', $l->id)->where('status', 'pending')->orderByDesc('id')->first();
        if (!$open) { return response()->json(['message' => 'There is no split waiting for a decision on this lead.'], 422); }
        $this->splits->approve((int) $open->id, $d['rows'], $d['note'] ?? null, (int) auth()->id());
        return response()->json(['split' => $this->splits->forLead($l)]);
    }

    /** POST /leads/{lead}/split/apply { rows[{user_id,role,target,points,commission}], note? } — set the split and approve it in one step (reverses and re-posts credits already given) */
    public function apply(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate(['rows' => 'required|array|min:1', 'rows.*.user_id' => 'required|integer', 'rows.*.role' => 'required|string', 'rows.*.target' => 'required|numeric|min:0', 'rows.*.points' => 'required|numeric|min:0', 'rows.*.commission' => 'required|numeric|min:0', 'rows.*.commission_amount' => 'nullable|numeric|min:0', 'note' => 'nullable|string|max:1000']);
        $l = $this->lead($lead);
        if ($l->stage !== 'enrolled') { return response()->json(['message' => 'Only an enrolled lead has an admission to split.'], 422); }
        $this->splits->apply($l, $d['rows'], $d['note'] ?? null, (int) auth()->id());
        return response()->json(['split' => $this->splits->forLead($l)]);
    }

    /** POST /leads/{lead}/split/reject { note } */
    public function reject(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate(['note' => 'required|string|max:1000']);
        $l = $this->lead($lead);
        $open = DB::table('admission_splits')->where('lead_id', $l->id)->where('status', 'pending')->orderByDesc('id')->first();
        if (!$open) { return response()->json(['message' => 'There is no split waiting for a decision on this lead.'], 422); }
        $this->splits->reject((int) $open->id, $d['note'], (int) auth()->id());
        return response()->json(['split' => $this->splits->forLead($l)]);
    }

    /** POST /leads/{lead}/split/request — ask again after a rejection. */
    public function request(int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        if (!$this->splits->blocks($l)) { return response()->json(['message' => 'This admission does not need a split decision.'], 422); }
        $this->splits->request($l, (int) auth()->id());
        return response()->json(['split' => $this->splits->forLead($l)], 201);
    }

    /** GET /leads/payout/splits?status=pending — the admin's queue. */
    public function queue(Request $request): JsonResponse
    {
        $q = DB::table('admission_splits as s')->leftJoin('leads as l', 'l.id', '=', 's.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->where('s.company_id', $this->cid())
            ->when($request->filled('status'), fn ($w) => $w->where('s.status', $request->input('status')))->orderByDesc('s.id')->limit(200);
        return response()->json(['splits' => $q->get(['s.id', 's.lead_id', 's.status', 's.created_at', 'c.name as lead_name', 'l.sale_value'])]);
    }
}
