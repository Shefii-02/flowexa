<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\PermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every area now has View · Manage (create, edit) · Delete. This adds the new "Delete …" permissions (plus billing and support-ticket keys that live
 * routes already needed) and keeps today's behaviour: any role that can manage an area keeps being able to delete in it — EXCEPT the sales / support /
 * viewer style roles, which get no delete until someone ticks it (Roles → the Delete column).
 */
return new class extends Migration
{
    private const NO_DELETE_ROLES = ['sales agent', 'support agent', 'viewer', 'counsellor'];
    private const ADMIN_ROLES = ['owner', 'admin', 'superadmin'];

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {   // the permission "type" column is an ENUM — it needs the new value
            DB::statement("ALTER TABLE permissions MODIFY type ENUM('viewer','manage','delete') NOT NULL DEFAULT 'viewer'");
        }
        DB::transaction(function () {
            foreach (PermissionsSeeder::catalogue() as $perm) { Permission::updateOrCreate(['key' => $perm['key']], $perm); }
            $ids = Permission::pluck('id', 'key');
            $hasJson = Schema::hasColumn('roles', 'permissions');

            foreach (Role::all() as $role) {
                $have = $role->permissionRelations()->pluck('permissions.key')->all();
                if ($hasJson) { $have = array_values(array_unique(array_merge($have, (array) $role->permissions))); }
                $name = mb_strtolower((string) $role->name);
                $grant = [];

                if (!in_array($name, self::NO_DELETE_ROLES, true)) {
                    foreach ($have as $k) {
                        if (str_ends_with($k, '.manage') && isset($ids[substr($k, 0, -7) . '.delete'])) { $grant[] = substr($k, 0, -7) . '.delete'; }
                    }
                }
                if (in_array($name, self::ADMIN_ROLES, true)) { $grant = array_merge($grant, ['billing.view', 'billing.manage', 'support_tickets.view', 'support_tickets.manage'], array_filter(array_keys($ids->all()), fn ($k) => str_ends_with($k, '.delete'))); }
                elseif (in_array($name, ['manager', 'team_lead'], true)) { $grant = array_merge($grant, ['support_tickets.view', 'support_tickets.manage']); }
                if ($name === 'admin') { $grant = array_diff($grant, ['roles.delete']); }   // admins do not manage roles (same as roles.manage)

                $grant = array_values(array_unique(array_filter($grant, fn ($k) => isset($ids[$k]))));
                if (!$grant) { continue; }
                $role->permissionRelations()->syncWithoutDetaching(array_map(fn ($k) => $ids[$k], $grant));
                if ($hasJson) { $role->update(['permissions' => array_values(array_unique(array_merge((array) $role->permissions, $grant)))]); }
            }

            // people given "manage" as an individual extra keep being able to delete there (same rule: not the no-delete roles)
            if (Schema::hasColumn('users', 'extra_permissions')) {
                foreach (DB::table('users')->whereNotNull('extra_permissions')->get(['id', 'extra_permissions']) as $u) {
                    $x = json_decode($u->extra_permissions, true);
                    if (!is_array($x)) { continue; }
                    $add = [];
                    foreach ($x as $k) { if (is_string($k) && str_ends_with($k, '.manage') && isset($ids[substr($k, 0, -7) . '.delete'])) { $add[] = substr($k, 0, -7) . '.delete'; } }
                    if ($add) { DB::table('users')->where('id', $u->id)->update(['extra_permissions' => json_encode(array_values(array_unique(array_merge($x, $add))))]); }
                }
            }
        });
    }

    public function down(): void
    {
        $ids = Permission::where('type', 'delete')->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        Permission::whereIn('id', $ids)->delete();
    }
};
