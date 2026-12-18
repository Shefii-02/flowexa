<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;

/** GET /app/sales/team/unassigned — open leads with no owner (waiting), oldest first. Won and lost leads are not waiting, so they are not here. */
class UnassignedList extends TeamList
{
    public function kind(): string
    {
        return 'unassigned';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->whereNull('leads.assigned_to')->whereNotIn('leads.stage', ['enrolled', 'lost'])->orderBy('leads.created_at')->offset($offset)->limit($limit + 1)->get($this->columns())
            ->map(fn ($l) => $this->shape($l, 'No owner · waiting', $l->created_at))->all();
    }
}
