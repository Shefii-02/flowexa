<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;

/** GET /app/sales/team/absent_leads — open leads owned by people who have not clocked in today, so they can be handed to someone who is in. */
class AbsentLeadsList extends TeamList
{
    public function kind(): string
    {
        return 'absent_leads';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->whereIn('leads.assigned_to', $s->absentIds() ?: [0])->whereNotIn('leads.stage', ['enrolled', 'lost'])->orderBy('o.name')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)->get($this->columns())
            ->map(fn ($l) => $this->shape($l, ($l->owner ?: '') . ' · absent today', $l->created_at))->all();
    }
}
