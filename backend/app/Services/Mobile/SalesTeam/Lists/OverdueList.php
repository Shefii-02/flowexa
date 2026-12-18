<?php

namespace App\Services\Mobile\SalesTeam\Lists;

/** GET /app/sales/team/overdue — the team's open follow-ups that are late (due before today), oldest first. */
class OverdueList extends DueFollowUps
{
    public function kind(): string
    {
        return 'overdue';
    }

    protected function overdue(): bool
    {
        return true;
    }
}
