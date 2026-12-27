<?php

namespace App\Modules\Review\Services;

use App\Models\User;

class ReviewAccess
{
    /** Owner, admin and the platform team see every review and edit the form; everyone else sees only their own reviews. */
    public static function isAdmin(User $u): bool
    {
        return $u->isSuperAdmin() || $u->isOwner() || $u->role?->name === 'admin';
    }
}
