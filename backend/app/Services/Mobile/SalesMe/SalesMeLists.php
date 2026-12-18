<?php

namespace App\Services\Mobile\SalesMe;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;

/** Which class serves which Sales Home "for me" list, and who may open them. */
class SalesMeLists
{
    public const LISTS = [
        'hot'          => HotLeadsForMe::class,
        'tasks'        => TasksForMe::class,
        'followups'    => FollowUpsForMe::class,
        'installments' => InstallmentsForMe::class,
    ];

    public const TABS = ['hot', 'tasks', 'followups', 'installments'];

    public static function for(string $tab): MeList
    {
        abort_unless(isset(self::LISTS[$tab]), 422, 'Unknown list.');

        return app(self::LISTS[$tab]);
    }

    /** Owners, admins, team heads, and anyone who can see leads / contacts. */
    public static function authorize(User $u): void
    {
        abort_unless($u->isSuperAdmin() || $u->isOwner() || TeamMembersController::canSeeTeam($u) || $u->hasAnyPermission(['leads.view', 'contacts.view', 'wa_agent.leads.view']), 403);
    }
}
