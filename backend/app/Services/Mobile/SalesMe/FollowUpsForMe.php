<?php

namespace App\Services\Mobile\SalesMe;

/** GET /app/sales/me/follow-ups — my open follow-ups due by end of today (late + today together), oldest first. Takes no scope. */
class FollowUpsForMe extends MyTaskList
{
    public function tab(): string
    {
        return 'followups';
    }

    protected function followups(): bool
    {
        return true;
    }
}
