<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;

/** GET /app/sales/team/converted — won (enrolled) leads, newest first. */
class ConvertedList extends TeamList
{
    public function kind(): string
    {
        return 'converted';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->where('leads.stage', 'enrolled')->orderByDesc('leads.enrolled_at')->offset($offset)->limit($limit + 1)->get($this->columns(['leads.enrolled_at']))
            ->map(fn ($l) => $this->shape($l, 'Won · ' . ($l->owner ?: ''), $l->enrolled_at))->all();
    }
}
