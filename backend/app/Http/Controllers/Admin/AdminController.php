<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;

/** Base for the Administrators-view endpoints: company admins only (the owner, or someone who manages settings, staff or roles). */
abstract class AdminController extends Controller
{
    protected function admin(): User
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless($u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['settings.manage', 'staff.manage', 'roles.manage']), 403, 'Administrators only.');
        return $u;
    }

    protected function cid(): int { return (int) auth()->user()->company_id; }
}
