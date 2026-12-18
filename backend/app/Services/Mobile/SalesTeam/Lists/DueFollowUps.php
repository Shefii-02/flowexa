<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** The team's open follow-ups: overdue ones (due before today) or the ones due today. Two kinds, one query. */
abstract class DueFollowUps extends TeamList
{
    /** true = due before today, false = due today. */
    abstract protected function overdue(): bool;

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        $ids = $s->ids();
        $staffIds = $s->staffIds();

        return DB::table('crm_tasks as t')->leftJoin('leads as l', 'l.id', '=', 't.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as o', 'o.id', '=', 't.assigned_to')
            ->where('t.company_id', $s->companyId())->where('t.type', 'followup')->where('t.status', 'open')->when($ids !== null, fn ($q) => $q->whereIn('t.assigned_to', $staffIds))
            ->when($this->overdue(), fn ($q) => $q->where('t.due_at', '<', $this->today()), fn ($q) => $q->whereDate('t.due_at', Carbon::today()))
            ->orderBy('t.due_at')->offset($offset)->limit($limit + 1)->get(['t.id', 't.lead_id', 't.title', 't.due_at', 't.assigned_to', 'c.name', 'c.phone', 'o.name as owner'])
            ->map(fn ($t) => ['id' => $t->id, 'lead_id' => $t->lead_id, 'name' => $t->name ?: $t->phone, 'phone' => $t->phone, 'title' => $t->name ?: ($t->title ?: 'Follow-up'),
                'subtitle' => trim(($t->title ?: 'Follow-up') . ' · ' . ($t->owner ?: 'No owner'), ' ·'), 'at' => $t->due_at, 'owner_id' => $t->assigned_to, 'owner' => $t->owner])->all();
    }
}
