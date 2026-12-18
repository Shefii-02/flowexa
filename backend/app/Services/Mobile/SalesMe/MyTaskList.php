<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The person's own open items from crm_tasks, due by the end of today. Tasks and follow-ups are the same table split by type, so they share this query. */
abstract class MyTaskList extends MeList
{
    /** true = only `followup` items, false = every other kind (calls, meetings, to-dos). */
    abstract protected function followups(): bool;

    /** overdue | today | upcoming | done | null (open items due by end of today) */
    protected function scope(Request $r): ?string
    {
        return null;
    }

    protected function rows(User $u, Request $r, int $offset, int $limit): array
    {
        $cid = (int) $u->company_id;
        $followups = $this->followups();
        $scope = $this->scope($r);
        $startOfToday = now()->startOfDay()->toDateTimeString();
        $endOfToday = now()->endOfDay()->toDateTimeString();

        // open items due today or already late; the person's own
        return DB::table('crm_tasks as t')->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')->leftJoin('leads as l', 'l.id', '=', 't.lead_id')->leftJoin('contacts as lc', 'lc.id', '=', 'l.contact_id')
                ->where('t.company_id', $cid)->where('t.assigned_to', $u->id)
                ->when($scope === 'done', fn ($q) => $q->where('t.status', 'done')->where('t.completed_at', '>=', $startOfToday),
                    fn ($q) => $q->where('t.status', 'open')->where('t.due_at', $scope === 'upcoming' ? '>' : '<=', $endOfToday))   // upcoming = scheduled after today
                ->when($scope === 'overdue', fn ($q) => $q->where('t.due_at', '<', $startOfToday))
                ->when($scope === 'today', fn ($q) => $q->where('t.due_at', '>=', $startOfToday))
                ->when($followups, fn ($q) => $q->where('t.type', 'followup'), fn ($q) => $q->where('t.type', '!=', 'followup'))
                ->when($scope === 'done', fn ($q) => $q->orderByDesc('t.completed_at'), fn ($q) => $q->orderBy('t.due_at'))->orderBy('t.id')->offset($offset)->limit($limit + 1)
                ->get(['t.id', 't.title', 't.type', 't.due_at', 't.lead_id', 't.description', 't.priority as tpriority', 'l.source', 'l.priority', 'l.stage', 'l.origin_label', 'c.name as cname', 'c.phone as cphone', 'lc.name as lname', 'lc.phone as lphone', 'lc.email as lemail'])
                ->map(fn ($t) => ['id' => $t->id, 'lead_id' => $t->lead_id, 'name' => $t->lname ?: $t->cname, 'phone' => $t->lphone ?: $t->cphone, 'title' => $t->title,
                    'subtitle' => trim(($t->lname ?: $t->cname ?: '') . ' · ' . $t->type, ' ·'), 'at' => $t->due_at, 'badge' => null, 'overdue' => $scope !== 'done' && $t->due_at < now()->startOfDay()->toDateTimeString(), 'done' => $scope === 'done',
                    'type' => $t->type, 'description' => $t->description, 'task_priority' => $t->tpriority, 'priority' => $t->priority, 'source' => $t->source,
                    'origin' => $t->origin_label, 'stage' => $t->stage, 'email' => $t->lemail])->all();
    }
}
