<?php

namespace App\Modules\SalesTracker\Support;

use App\Models\User;

/** Who may do what in the Sales Tracker. Owners and superadmins may do everything; everyone else needs the named permission. */
class TrackerAccess
{
    public const VIEW = 'sales_tracker.view', VIEW_ALL = 'sales_tracker.view_all', MANAGE = 'sales_tracker.manage', TEMPLATES = 'sales_tracker.templates', VERIFY = 'sales_tracker.verify';

    public static function can(User $u, string $permission): bool
    {
        return $u->isOwner() || $u->hasPermission($permission);
    }

    public static function require(User $u, string $permission): void
    {
        abort_unless(self::can($u, $permission), 403, 'You do not have permission for this.');
    }
}
