<?php

namespace App\Modules\Lead\Services;

use App\Models\CrmTask;
use App\Models\Lead;
use Illuminate\Support\Carbon;

/**
 * One live follow-up per lead. Adding a new follow-up — from the Follow-up tasks form, from "Next follow-up" on a logged call, or from
 * a pipeline move — cancels the lead's earlier open follow-up(s), remembers why, and tells the caller which were cancelled so the
 * screen can warn about it.
 */
class LeadFollowUpService
{
    public const BUCKETS = ['today_all', 'today_pending', 'today_done', 'missed_all', 'missed_pending', 'missed_done'];

    /** A missed follow-up is forgiven when the lead was called again within this many days after the day it was due. */
    public const GRACE_DAYS = 2;

    /** Stage keys that close a lead: the built-in two plus any company-defined won / lost stage. */
    public static function closedStages(?int $companyId = null): array
    {
        $keys = ['enrolled', 'lost'];
        try {
            $cid = $companyId ?? (int) auth()->user()?->company_id;
            if ($cid) { $keys = array_merge($keys, LeadStageService::keysOfType($cid, 'won'), LeadStageService::keysOfType($cid, 'lost')); }
        } catch (\Throwable $e) { /* stage table not there: the built-ins are enough */ }
        return array_values(array_unique($keys));
    }

    /**
     * Narrows a query on `crm_tasks as t` to one follow-up bucket (and, with $staffId, to the follow-ups assigned to that staff member):
     *  today_*  — follow-ups due today (pending = still open, done = completed; cancelled ones never count)
     *  missed_* — the follow-up's date AND time have passed and the lead was NOT called on that day or in the GRACE_DAYS days after it
     *             (a call in that window = it was followed up in time, so it is not missed). pending = still open;
     *             done = completed, but only after that window had closed (last 30 days).
     */
    public static function scopeTasks($q, string $bucket, ?int $staffId = null)
    {
        $start = now()->startOfDay(); $end = now()->endOfDay(); $now = now();
        $q->where('t.type', 'followup')->whereNotNull('t.lead_id')->when($staffId, fn ($x) => $x->where('t.assigned_to', $staffId));
        $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('leads as cl')->whereColumn('cl.id', 't.lead_id')->whereIn('cl.stage', self::closedStages()));   // an enrolled / lost lead has nothing left to follow up
        [$when, $kind] = explode('_', $bucket) + [1 => 'all'];
        $g = (int) self::GRACE_DAYS + 1;   // the due day + GRACE_DAYS more
        $calledInTime = fn ($e) => $e->selectRaw('1')->from('lead_activities as la')->whereColumn('la.lead_id', 't.lead_id')
            ->whereRaw('la.happened_at >= DATE(t.due_at)')->whereRaw("la.happened_at < DATE_ADD(DATE(t.due_at), INTERVAL {$g} DAY)");
        $notCalledInTime = fn ($x) => $x->whereNotExists($calledInTime);
        // A follow-up is missed from the MOMENT its date AND time pass (not only once its day is over) — unless the lead was called on its day / in the grace days.
        // today_* and missed_* never overlap: an open follow-up due today is "pending" until its time passes, then "missed" (or stays pending when it was called in time).
        $missedOpen = fn ($x) => $x->where('t.status', 'open')->where('t.due_at', '<', $now)->where($notCalledInTime);
        if ($when === 'today') {
            $q->whereBetween('t.due_at', [$start, $end]);
            $pending = fn ($x) => $x->where('t.status', 'open')->where(fn ($y) => $y->where('t.due_at', '>=', $now)->orWhereExists($calledInTime));
            $done = fn ($x) => $x->where('t.status', 'done');
            $q->where(function ($x) use ($kind, $pending, $done) {
                if ($kind === 'pending') { $x->where($pending); }
                elseif ($kind === 'done') { $x->where($done); }
                else { $x->where($pending)->orWhere($done); }
            });
        } else {
            $late = fn ($x) => $x->where('t.status', 'done')->whereRaw("t.completed_at >= DATE_ADD(DATE(t.due_at), INTERVAL {$g} DAY)")->where('t.completed_at', '>=', now()->subDays(30));
            $q->where('t.due_at', '<', $now)->where(function ($x) use ($kind, $late, $missedOpen) {
                if ($kind === 'pending') { $x->where($missedOpen); }
                elseif ($kind === 'done') { $x->where($late); }
                else { $x->where($missedOpen)->orWhere($late); }
            });
        }

        return $q;
    }

    /** Cancels every other open follow-up of the new task's lead. @return list<array{id:int,title:string,note:?string,due_at:?string}> */
    public static function cancelOthers(CrmTask $new): array
    {
        if ($new->type !== 'followup' || !$new->lead_id) {
            return [];
        }
        $cancelled = [];
        $old = CrmTask::where('company_id', $new->company_id)->where('lead_id', $new->lead_id)->where('type', 'followup')
            ->where('status', 'open')->where('id', '!=', $new->id)->get();
        foreach ($old as $o) {
            $o->update(['status' => 'cancelled', 'cancelled_at' => now(), 'replaced_by_id' => $new->id,
                'cancel_reason' => 'Replaced by a new follow-up' . ($new->due_at ? ' on ' . $new->due_at->format('j M Y') : '')]);
            if ($o->synced_task_id) { CrmTask::whereKey($o->synced_task_id)->update(['status' => 'cancelled']); }
            $cancelled[] = ['id' => $o->id, 'title' => $o->title, 'note' => $o->description, 'due_at' => $o->due_at?->toIso8601String()];
        }

        return $cancelled;
    }

    /** Creates the lead's follow-up for a date (replacing the earlier one). @return array{task:CrmTask, cancelled:array} */
    public static function replace(Lead $lead, Carbon $due, ?string $priority, ?string $note, int $createdBy): array
    {
        $task = CrmTask::create([
            'company_id' => $lead->company_id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'type' => 'followup',
            'title' => $note ? mb_substr($note, 0, 60) : 'Follow up', 'description' => $note, 'priority' => $priority ?: 'medium',
            'status' => 'open', 'due_at' => $due, 'assigned_to' => $lead->assigned_to ?: $createdBy, 'created_by' => $createdBy,
        ]);

        return ['task' => $task, 'cancelled' => self::cancelOthers($task)];
    }
}
