<?php

namespace App\Services\LeadAssignment;

use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\Repositories\LeadRepository;
use App\Services\StaffPush;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hands one person's open leads (and the follow-ups that go with them) to the rest of the team — used when someone is deactivated or
 * goes on leave. Each lead goes to an active, present colleague who is under their lead cap, preferring someone who speaks the lead's
 * language and then whoever has the fewest open leads; ties are broken in id order so the result is predictable.
 */
class LeadHandoverService
{
    /** @var array<int, array{moved:int,left:int,tasks:int,to:array<int,int>}> the last hand-over per person in this request, so a controller can report it */
    private static array $last = [];
    public static function lastResult(int $userId): ?array { return self::$last[$userId] ?? null; }

    public function __construct(private readonly LeadRepository $repo) {}

    /**
     * @param int[]|null $leadIds limit to these leads (default: every open lead of the person)
     * @return array{moved:int, left:int, tasks:int, to:array<int,int>}
     */
    public function handOver(int $companyId, int $fromUserId, string $reason, ?int $actorId = null, ?array $leadIds = null): array
    {
        $taskOnly = $leadIds === null ? $this->handOverTasks($companyId, $fromUserId) : 0;   // loose tasks (not tied to a lead) go too
        $leads = Lead::where('company_id', $companyId)->where('assigned_to', $fromUserId)->whereNotIn('stage', ['enrolled', 'lost'])
            ->when($leadIds !== null, fn ($q) => $q->whereIn('id', $leadIds))->orderBy('id')->get();
        if ($leads->isEmpty()) {
            return self::$last[$fromUserId] = ['moved' => 0, 'left' => 0, 'tasks' => $taskOnly, 'to' => []];
        }

        $pool = $this->candidates($companyId, $fromUserId);
        if ($pool->isEmpty()) {
            return self::$last[$fromUserId] = ['moved' => 0, 'left' => $leads->count(), 'tasks' => $taskOnly, 'to' => []];
        }
        $load = $pool->mapWithKeys(fn (User $u) => [$u->id => $this->repo->countActiveLeadsFor($u->id)])->all();

        $moved = 0; $left = 0; $tasks = 0; $to = [];
        DB::transaction(function () use ($leads, $pool, &$load, $fromUserId, $reason, $actorId, &$moved, &$left, &$tasks, &$to) {
            foreach ($leads as $lead) {
                $pick = $this->pick($pool, $load, $lead->language);
                if (! $pick) { $left++; continue; }   // everyone is at their cap
                $lead->update(['assigned_to' => $pick->id, 'assigned_by' => $actorId, 'assigned_at' => now()]);
                $this->repo->logEvent($lead, 'handed_over', ['from' => $fromUserId, 'to' => $pick->id, 'reason' => $reason]);
                $tasks += CrmTask::where('company_id', $lead->company_id)->where('lead_id', $lead->id)->where('status', 'open')->where('assigned_to', $fromUserId)
                    ->update(['assigned_to' => $pick->id]);
                $load[$pick->id]++; $moved++; $to[$pick->id] = ($to[$pick->id] ?? 0) + 1;
            }
        });

        foreach ($to as $uid => $n) {
            StaffPush::toStaff($uid, 'new_lead_alert', 'leads_handed_over', 'Leads handed over to you', "{$n} lead(s) were handed over to you ({$reason}).", ['action' => 'open_leads']);
        }
        return self::$last[$fromUserId] = ['moved' => $moved, 'left' => $left, 'tasks' => $tasks + $taskOnly, 'to' => $to];
    }

    /** Open tasks / to-dos / follow-ups not tied to a lead: spread over the present colleagues, fewest open tasks first. Returns how many moved. */
    private function handOverTasks(int $companyId, int $fromUserId): int
    {
        $tasks = CrmTask::where('company_id', $companyId)->where('assigned_to', $fromUserId)->where('status', 'open')->whereNull('lead_id')->where('type', '!=', 'todo')->get();
        if ($tasks->isEmpty()) { return 0; }
        $absent = $this->onLeaveToday($companyId);
        $people = User::where('company_id', $companyId)->where('is_active', true)->where('id', '!=', $fromUserId)->whereNotIn('id', $absent)->orderBy('id')->pluck('id')->all();
        if (!$people) { return 0; }
        $load = CrmTask::where('company_id', $companyId)->where('status', 'open')->whereIn('assigned_to', $people)->selectRaw('assigned_to, COUNT(*) n')->groupBy('assigned_to')->pluck('n', 'assigned_to')->all();
        $n = 0;
        foreach ($tasks as $t) {
            asort($load); $pick = null;
            foreach ($people as $p) { if ($pick === null || ($load[$p] ?? 0) < ($load[$pick] ?? 0)) { $pick = $p; } }
            $t->update(['assigned_to' => $pick]); $load[$pick] = ($load[$pick] ?? 0) + 1; $n++;
        }
        return $n;
    }

    /** Active colleagues who can take leads today: not the person, not on approved leave, lead-handling accounts. */
    private function candidates(int $companyId, int $exceptUserId)
    {
        $absent = $this->onLeaveToday($companyId);
        return User::where('company_id', $companyId)->where('is_active', true)->where('id', '!=', $exceptUserId)
            ->whereNotIn('id', $absent)->orderBy('id')->with('role')->get()->filter(fn (User $u) => $u->hasAnyPermission(['leads.view', 'leads.manage']))->values();
    }

    /** @return int[] */
    public function onLeaveToday(int $companyId): array
    {
        if (! Schema::hasTable('hr_leave_requests')) { return []; }
        return DB::table('hr_leave_requests')->where('company_id', $companyId)->where('status', 'approved')->where('half_day', false)
            ->whereDate('start_date', '<=', today())->whereDate('end_date', '>=', today())->pluck('user_id')->map(fn ($i) => (int) $i)->all();
    }

    private function pick($pool, array $load, ?string $language): ?User
    {
        $open = $pool->filter(fn (User $u) => $u->max_leads > 0 && $load[$u->id] < $u->max_leads);
        if ($open->isEmpty()) { return null; }
        $lang = mb_strtolower(trim((string) $language));
        if ($lang !== '') {
            $speakers = $open->filter(fn (User $u) => collect((array) $u->languages)->contains(fn ($l) => mb_strtolower(trim((string) $l)) === $lang));
            if ($speakers->isNotEmpty()) { $open = $speakers; }
        }
        return $open->sortBy(fn (User $u) => sprintf('%08d-%08d', $load[$u->id], $u->id))->first();
    }
}
