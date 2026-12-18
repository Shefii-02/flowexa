<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;

/** GET /app/sales/team/no_owner — leads nobody owns, lost ones included (the pool's "no owner" number), newest first. */
class NoOwnerList extends TeamList
{
    public function kind(): string
    {
        return 'no_owner';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->whereNull('leads.assigned_to')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)->get($this->columns())
            ->map(fn ($l) => $this->shape($l, $this->stageLabel($l) . ' · No owner', $l->created_at))->all();
    }
}
