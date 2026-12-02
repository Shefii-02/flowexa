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

    /**
     * Narrows a query on `crm_tasks as t` to one follow-up bucket:
     *  today_*  — follow-ups due today (pending = still open, done = completed; cancelled ones never count)
     *  missed_* — follow-ups whose day has passed without being done on time: pending = still open, done = completed late (last 30 days)
     */
    public static function scopeTasks($q, string $bucket)
    {
        $start = now()->startOfDay(); $end = now()->endOfDay();
        $q->where('t.type', 'followup')->whereNotNull('t.lead_id');
        [$when, $kind] = explode('_', $bucket) + [1 => 'all'];
        if ($when === 'today') {
            $q->whereBetween('t.due_at', [$start, $end])
              ->when($kind === 'pending', fn ($x) => $x->where('t.status', 'open'))
              ->when($kind === 'done', fn ($x) => $x->where('t.status', 'done'))
              ->when($kind === 'all', fn ($x) => $x->whereIn('t.status', ['open', 'done']));
        } else {
            $late = fn ($x) => $x->where('t.status', 'done')->whereRaw('DATE(t.completed_at) > DATE(t.due_at)')->where('t.completed_at', '>=', now()->subDays(30));
            $q->where('t.due_at', '<', $start)->where(function ($x) use ($kind, $late) {
                if ($kind === 'pending') { $x->where('t.status', 'open'); }
                elseif ($kind === 'done') { $late($x); }
                else { $x->where('t.status', 'open')->orWhere(fn ($y) => $late($y)); }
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
