<?php

namespace App\Services\Mobile\SalesTeam\Lists;

/** GET /app/sales/team/followups — the team's open follow-ups due today, oldest first. */
class FollowupsList extends DueFollowUps
{
    public function kind(): string
    {
        return 'followups';
    }

    protected function overdue(): bool
    {
        return false;
    }
}
