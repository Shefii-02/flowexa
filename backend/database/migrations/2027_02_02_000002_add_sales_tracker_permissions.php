<?php

use App\Models\Permission;
use App\Models\Plan;
use App\Models\Role;
use Database\Seeders\PermissionsSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * The Sales Tracker's five permissions (part of CRM). Existing roles and plans get them here, so nobody loses access on deploy:
 *  - Admin / owner roles: all five.   - roles that work leads (leads.view / leads.manage / contacts.manage): view (their own sheet).
 *  - roles with hr.manage (HR): see every row + verify.   - plans with an explicit permission list that include CRM: all five, so the plan does not filter them out.
 * Safe to run twice.
 */
return new class extends Migration {
    private const KEYS = ['sales_tracker.view', 'sales_tracker.view_all', 'sales_tracker.manage', 'sales_tracker.templates', 'sales_tracker.verify'];

    public function up(): void
    {
        foreach (PermissionsSeeder::PERMISSIONS as $perm) {
            if (in_array($perm['key'], self::KEYS, true)) { Permission::updateOrCreate(['key' => $perm['key']], $perm); }
        }
        $ids = Permission::whereIn('key', self::KEYS)->pluck('id', 'key');

        Role::query()->get()->each(function (Role $role) use ($ids) {
            $have = (array) $role->permissions;
            $grant = [];
            if (in_array($role->name, ['Admin', 'owner'], true)) { $grant = self::KEYS; }
            else {
                if (array_intersect($have, ['leads.view', 'leads.manage', 'contacts.manage'])) { $grant[] = 'sales_tracker.view'; }
                if (in_array('hr.manage', $have, true)) { $grant = array_merge($grant, ['sales_tracker.view', 'sales_tracker.view_all', 'sales_tracker.verify']); }
            }
            $grant = array_values(array_unique($grant));
            if (!$grant) { return; }
            $role->permissionRelations()->syncWithoutDetaching($ids->only($grant)->values()->all());
            $role->update(['permissions' => array_values(array_unique(array_merge($have, $grant)))]);
        });

        Plan::query()->get()->each(function (Plan $plan) {
            if ($plan->permissions === null || !in_array('crm', $plan->enabledModules(), true)) { return; }
            $merged = array_values(array_unique(array_merge($plan->permissions, self::KEYS)));
            if ($merged !== array_values($plan->permissions)) { $plan->forceFill(['permissions' => $merged])->save(); }
        });
    }

    public function down(): void {}
};
