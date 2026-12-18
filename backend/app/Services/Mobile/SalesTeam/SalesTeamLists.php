<?php

namespace App\Services\Mobile\SalesTeam;

use App\Services\Mobile\SalesTeam\Lists\ActivityList;
use App\Services\Mobile\SalesTeam\Lists\ConvertedList;
use App\Services\Mobile\SalesTeam\Lists\FollowupsList;
use App\Services\Mobile\SalesTeam\Lists\LeadsList;
use App\Services\Mobile\SalesTeam\Lists\LostList;
use App\Services\Mobile\SalesTeam\Lists\NewList;
use App\Services\Mobile\SalesTeam\Lists\OverdueList;
use App\Services\Mobile\SalesTeam\Lists\PendingList;
use App\Services\Mobile\SalesTeam\Lists\UnassignedList;

/** Which class serves which Team drill-down list. */
class SalesTeamLists
{
    public const LISTS = [
        'leads' => LeadsList::class, 'unassigned' => UnassignedList::class, 'pending' => PendingList::class, 'overdue' => OverdueList::class,
        'followups' => FollowupsList::class, 'activity' => ActivityList::class, 'converted' => ConvertedList::class, 'lost' => LostList::class, 'new' => NewList::class,
    ];

    public static function for(string $kind): TeamList
    {
        abort_unless(isset(self::LISTS[$kind]), 422, 'Unknown list.');

        return app(self::LISTS[$kind]);
    }
}
