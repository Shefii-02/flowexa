<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;
use Illuminate\Support\Facades\DB;

/** GET /app/sales/team/pending — assigned leads still at stage `new` with no activity (assigned but not contacted). */
class PendingList extends TeamList
{
    public function kind(): string
    {
        return 'pending';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->whereNotNull('leads.assigned_to')->where('leads.stage', 'new')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('lead_activities as a')->whereColumn('a.lead_id', 'leads.id'))
            ->orderBy('leads.created_at')->offset($offset)->limit($limit + 1)->get($this->columns())->map(fn ($l) => $this->shape($l, ($l->owner ?: '') . ' · not contacted', $l->created_at))->all();
    }
}
