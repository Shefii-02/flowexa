<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CrmTask;
use App\Models\Lead;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Repositories\LeadRepository;
use App\Modules\Lead\Services\LeadHandoverService;
use App\Modules\Lead\Services\LeadStageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cover for absent staff. For a day (default today) it lists the staff who are NOT present — no clock-in that day, or on approved
 * leave — together with the leads they must follow up or contact that day (open follow-up tasks due that day + the "call back on"
 * dates logged on calls). A team head can then switch those follow-ups to a staff member who IS present, optionally moving the lead too.
 * Needs leads.manage.
 */
class FollowUpCoverController extends Controller
{
    private function cid(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function day(Request $request): Carbon
    {
        return rescue(fn () => Carbon::parse((string) $request->query('date', $request->input('date')))->startOfDay(), Carbon::today(), false);
    }

    /** Can this person open leads at all? */
    protected function canOpenLeads(int $userId): bool
    {
        return (bool) \App\Models\User::with('role')->find($userId)?->hasAnyPermission(['leads.view', 'leads.manage']);
    }

    /** The window to cover: the whole day (date mode) or from a chosen time of day to the end of it (date + time mode). */
    private function window(Request $request, Carbon $day): array
    {
        $mode = \App\Modules\Lead\Services\LeadRules::get($this->cid())['cover_mode'];
        $from = $day->copy();
        $t = (string) $request->input('from_time', $request->query('from_time', ''));
        if ($mode === 'datetime' && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $t, $m)) { $from->setTime((int) $m[1], (int) $m[2]); }
        return [$mode, $from->toDateTimeString(), $day->copy()->endOfDay()->toDateTimeString()];
    }

    /** GET /leads/follow-up-cover?date=&from_time= */
    public function index(Request $request): JsonResponse
    {
        $cid = $this->cid();
        $day = $this->day($request);
        [$mode, $from, $to] = $this->window($request, $day);
        $closed = array_merge(LeadStageService::keysOfType($cid, 'won'), LeadStageService::keysOfType($cid, 'lost'));

        $present = DB::table('hr_attendance')->where('company_id', $cid)->whereDate('work_date', $day->toDateString())->whereNotNull('clock_in_at')->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $onLeave = DB::table('hr_leave_requests')->where('company_id', $cid)->where('status', 'approved')
            ->whereDate('start_date', '<=', $day->toDateString())->whereDate('end_date', '>=', $day->toDateString())->pluck('user_id')->map(fn ($v) => (int) $v)->all();

        // (lead, owner) pairs that have something to do on the day
        $tasks = CrmTask::where('company_id', $cid)->where('type', 'followup')->where('status', 'open')->whereNotNull('lead_id')->whereBetween('due_at', [$from, $to])
            ->get(['id', 'lead_id', 'assigned_to', 'due_at', 'priority', 'description', 'title']);
        $calls = DB::table('lead_activities')->where('company_id', $cid)->whereBetween('next_follow_up_at', [$from, $to])->get(['lead_id', 'user_id', 'next_follow_up_at', 'notes']);

        $leadIds = $tasks->pluck('lead_id')->merge($calls->pluck('lead_id'))->unique()->all();
        $leads = Lead::with('contact:id,name,phone')->where('company_id', $cid)->whereIn('id', $leadIds)->whereNotIn('stage', $closed)->get()->keyBy('id');

        $rows = [];   // owner => rows
        $add = function (int $leadId, ?int $owner, array $row) use (&$rows, $leads) {
            $lead = $leads[$leadId] ?? null;
            if (!$lead) { return; }
            $owner = $owner ?: $lead->assigned_to;   // an unowned task is covered by the lead's owner
            if (!$owner) { return; }
            $key = $leadId . ':' . ($row['task_id'] ?? 'call');
            $rows[$owner][$key] = $row + ['lead_id' => $leadId, 'name' => $lead->contact?->name ?: 'Lead #' . $leadId, 'phone' => $lead->contact?->phone, 'stage' => $lead->stage, 'lead_owner' => $lead->assigned_to];
        };
        foreach ($tasks as $t) {
            $add((int) $t->lead_id, $t->assigned_to ? (int) $t->assigned_to : null, ['task_id' => $t->id, 'kind' => 'follow-up task', 'due_at' => $t->due_at?->toIso8601String(), 'priority' => $t->priority, 'note' => $t->description ?: $t->title]);
        }
        foreach ($calls as $c) {
            if ($tasks->contains('lead_id', $c->lead_id)) { continue; }   // booked from a call: already listed as its follow-up task
            $add((int) $c->lead_id, $c->user_id ? (int) $c->user_id : null, ['task_id' => null, 'kind' => 'call back', 'due_at' => Carbon::parse($c->next_follow_up_at)->toIso8601String(), 'priority' => null, 'note' => $c->notes]);
        }

        $users = DB::table('users')->where('company_id', $cid)->where('is_active', true)->get(['id', 'name'])->keyBy('id');
        $absent = [];
        foreach ($rows as $owner => $list) {
            if (in_array($owner, $present, true) || !isset($users[$owner])) { continue; }
            $absent[] = [
                'user_id' => $owner, 'name' => $users[$owner]->name, 'on_leave' => in_array($owner, $onLeave, true),
                'items' => array_values($list),
            ];
        }
        usort($absent, fn ($a, $b) => count($b['items']) <=> count($a['items']));

        // leads already switched away from people who are not in today (not clocked in, or on leave) — still shown under them, so they can be handed back
        $notIn = $users->keys()->map(fn ($v) => (int) $v)->reject(fn ($id) => in_array($id, $present, true) && !in_array($id, $onLeave, true))->all();
        $covers = \App\Modules\Lead\Models\LeadHandover::where('company_id', $cid)->where('type', 'temporary')->whereIn('status', ['active', 'to_decide'])->whereIn('original_owner_id', $notIn)->orderBy('id')->get();
        $leadNames = DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->whereIn('l.id', $covers->pluck('lead_id'))->pluck('c.name', 'l.id');
        $switched = $covers->groupBy('original_owner_id')->map(fn ($g, $owner) => [
            'user_id' => (int) $owner, 'name' => $users[$owner]->name ?? 'Unknown', 'on_leave' => in_array((int) $owner, $onLeave, true),
            'covers' => $g->map(fn ($h) => ['id' => $h->id, 'lead_id' => $h->lead_id, 'lead_name' => $leadNames[$h->lead_id] ?? 'Lead #' . $h->lead_id, 'to' => isset($users[$h->to_user_id]) ? ['id' => (int) $h->to_user_id, 'name' => $users[$h->to_user_id]->name] : null,
                'starts_at' => $h->starts_at?->toIso8601String(), 'ends_at' => $h->ends_at?->toIso8601String(), 'due' => (bool) ($h->ends_at && $h->ends_at->lte(now())), 'status' => $h->status, 'tasks' => count((array) $h->task_ids)])->values(),
        ])->values()->all();

        return response()->json([
            'date' => $day->toDateString(), 'mode' => $mode, 'from_time' => $mode === 'datetime' ? substr($from, 11, 5) : null,
            'absent' => $absent, 'switched' => $switched,
            // who can take over: present on that day (clocked in) and not on leave
            'present' => collect($present)->diff($onLeave)->map(fn ($id) => isset($users[$id]) ? ['id' => (int) $id, 'name' => $users[$id]->name] : null)->filter()->values(),
        ]);
    }

    /** POST /leads/follow-up-cover/switch  { date, from_user_id, to_user_id, lead_ids?[], move_lead? } */
    public function switch(Request $request, LeadRepository $repo): JsonResponse
    {
        if (!\App\Modules\Lead\Services\LeadRules::canReassign(auth()->user(), $this->cid())) { return response()->json(['message' => 'Only the company owner can reassign leads (see Leads Settings).'], 403); }
        $cid = $this->cid();
        $d = $request->validate([
            'date' => ['required', 'date'], 'from_user_id' => ['required', 'integer'], 'to_user_id' => ['required', 'integer', 'different:from_user_id'],
            'lead_ids' => ['nullable', 'array'], 'lead_ids.*' => ['integer'], 'move_lead' => ['nullable', 'boolean'], 'from_time' => ['nullable', 'string'],
            'until' => ['nullable', 'date', 'after_or_equal:today'],   // set = temporary cover until that day (recallable); empty = the old one-way switch
        ]);
        abort_unless(DB::table('users')->where('company_id', $cid)->where('id', $d['to_user_id'])->where('is_active', true)->exists(), 422, 'Pick an active staff member.');
        abort_unless($this->canOpenLeads((int) $d['to_user_id']), 422, 'That person\'s role cannot open leads.');
        $day = Carbon::parse($d['date'])->startOfDay();
        [$mode, $from, $to] = $this->window($request, $day);

        $tasks = CrmTask::where('company_id', $cid)->where('type', 'followup')->where('status', 'open')->whereBetween('due_at', [$from, $to])
            ->where(fn ($q) => $q->where('assigned_to', $d['from_user_id'])->orWhereIn('lead_id', Lead::where('company_id', $cid)->where('assigned_to', $d['from_user_id'])->select('id')))
            ->when(!empty($d['lead_ids']), fn ($q) => $q->whereIn('lead_id', $d['lead_ids']))->get();
        $callLeadIds = DB::table('lead_activities')->where('company_id', $cid)->where('user_id', $d['from_user_id'])->whereBetween('next_follow_up_at', [$from, $to])
            ->when(!empty($d['lead_ids']), fn ($q) => $q->whereIn('lead_id', $d['lead_ids']))->pluck('lead_id')->all();

        if (!empty($d['until'])) { return $this->coverUntil($d, $tasks, $callLeadIds, app(LeadHandoverService::class)); }

        $movedTasks = 0; $movedLeads = 0;
        DB::transaction(function () use ($tasks, $callLeadIds, $d, $cid, $repo, &$movedTasks, &$movedLeads) {
            foreach ($tasks as $t) {
                $t->update(['assigned_to' => $d['to_user_id']]);
                if ($t->synced_task_id) { CrmTask::whereKey($t->synced_task_id)->update(['assigned_to' => $d['to_user_id']]); }
                $movedTasks++;
            }
            // a call-back with no task has nothing to hand over except the lead itself; otherwise the lead moves only when asked
            $leadIds = collect($callLeadIds)->when(!empty($d['move_lead']), fn ($c) => $c->merge($tasks->pluck('lead_id')))->unique();
            $cap = (int) \App\Models\User::whereKey($d['to_user_id'])->value('max_leads');
            $room = max(0, $cap - Lead::where('company_id', $cid)->where('assigned_to', $d['to_user_id'])->whereNotIn('stage', ['enrolled', 'lost'])->count());
            foreach (Lead::where('company_id', $cid)->whereIn('id', $leadIds)->get() as $lead) {
                if ((int) $lead->assigned_to !== (int) $d['to_user_id']) { if ($room <= 0) { continue; } $room--; }   // the new owner's lead limit holds
                $lead->update(['assigned_to' => $d['to_user_id'], 'assigned_by' => auth()->id(), 'assigned_at' => now()]);
                $repo->logEvent($lead, 'follow_up_switched', ['from' => (int) $d['from_user_id'], 'to' => (int) $d['to_user_id'], 'date' => $d['date']]);
                $movedLeads++;
            }
        });

        return response()->json(['message' => "Switched {$movedTasks} follow-up(s)" . ($movedLeads ? " and {$movedLeads} lead(s)" : '') . '.', 'tasks' => $movedTasks, 'leads' => $movedLeads]);
    }

    /**
     * Temporary cover. A lead the absent person HOLDS goes through the handover service (end date, history, recall). Their follow-up on a lead
     * somebody else holds is handed over the old way — that task only — so the other person keeps their lead.
     */
    private function coverUntil(array $d, $tasks, array $callLeadIds, LeadHandoverService $handovers): JsonResponse
    {
        $until = Carbon::parse($d['until']);
        $leadIds = $tasks->pluck('lead_id')->merge($callLeadIds)->unique()->values();
        $covered = 0; $requested = 0; $tasksMoved = 0; $skipped = []; $needs = \App\Modules\Lead\Services\LeadRules::coverNeedsApproval(auth()->user(), $this->cid());
        foreach (Lead::where('company_id', $this->cid())->whereIn('id', $leadIds)->get() as $lead) {
            if ($handovers->holderId($lead) !== (int) $d['from_user_id']) {
                foreach ($tasks->where('lead_id', $lead->id)->where('assigned_to', (int) $d['from_user_id']) as $t) {
                    $t->update(['assigned_to' => $d['to_user_id']]);
                    if ($t->synced_task_id) { CrmTask::whereKey($t->synced_task_id)->update(['assigned_to' => $d['to_user_id']]); }
                    $tasksMoved++;
                }
                continue;
            }
            try {
                if ($needs) { app(\App\Modules\Lead\Services\CoverRequestService::class)->request($lead, (int) $d['to_user_id'], $until, 'staff_absent', null, (bool) ($d['move_lead'] ?? true), auth()->id()); $requested++; continue; }
                $handovers->temporary($lead, (int) $d['to_user_id'], $until, 'staff_absent', null, auth()->id(), (bool) ($d['move_lead'] ?? true));
                $covered++;
            } catch (LeadHandoverException $e) { $skipped[] = ['lead_id' => $lead->id, 'why' => $e->getMessage()]; }
        }
        return response()->json([
            'message' => "Covered {$covered} lead(s) until " . $until->format('d M') . ($tasksMoved ? " and moved {$tasksMoved} follow-up(s) on other people's leads" : '') . '.' . ($skipped ? ' ' . count($skipped) . ' could not be covered.' : ''),
            'covered' => $covered, 'requested' => $requested, 'tasks_moved' => $tasksMoved, 'skipped' => $skipped,
        ]);
    }
}
