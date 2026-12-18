<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;

/** GET /app/sales/team/leads — every lead in reach, no-owner first, then by owner name. */
class LeadsList extends TeamList
{
    public function kind(): string
    {
        return 'leads';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->orderByRaw('leads.assigned_to IS NULL DESC')->orderBy('o.name')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)->get($this->columns())
            ->map(fn ($l) => $this->shape($l, $this->stageLabel($l) . ' · ' . ($l->owner ?: 'No owner'), $l->created_at))->all();
    }
}
