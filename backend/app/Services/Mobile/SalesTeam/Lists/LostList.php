<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;

/** GET /app/sales/team/lost — lost leads, newest first, with the close reason. */
class LostList extends TeamList
{
    public function kind(): string
    {
        return 'lost';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->where('leads.stage', 'lost')->orderByDesc('leads.lost_at')->offset($offset)->limit($limit + 1)->get($this->columns(['leads.lost_at', 'leads.close_reason']))
            ->map(fn ($l) => $this->shape($l, ($l->close_reason ?: 'No reason') . ' · ' . ($l->owner ?: ''), $l->lost_at))->all();
    }
}
