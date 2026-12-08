<?php

use App\Models\Permission;
use App\Models\Plan;
use App\Models\Role;
use Database\Seeders\PermissionsSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Tasks get their own permissions: tasks.view (see tasks) and tasks.manage (create, edit, complete, reassign, delete).
 * Until now anyone signed in could use Tasks, so every existing role keeps that: all roles get tasks.view, and every role except the
 * read-only "viewer" gets tasks.manage. Plans with an explicit permission list get both keys so the plan does not filter them out.
 */
return new class extends Migration {
    private const KEYS = ['tasks.view', 'tasks.manage'];

    public function up(): void
    {
        foreach (PermissionsSeeder::PERMISSIONS as $perm) {
            if (in_array($perm['key'], self::KEYS, true)) { Permission::updateOrCreate(['key' => $perm['key']], $perm); }
        }
        $ids = Permission::whereIn('key', self::KEYS)->pluck('id', 'key');

        Role::query()->get()->each(function (Role $role) use ($ids) {
            $grant = $role->name === 'viewer' ? ['tasks.view'] : self::KEYS;
            $role->permissionRelations()->syncWithoutDetaching($ids->only($grant)->values()->all());
            $role->update(['permissions' => array_values(array_unique(array_merge($role->permissions ?? [], $grant)))]);
        });

        Plan::query()->get()->each(function (Plan $plan) {
            if ($plan->permissions === null) { return; }
            $merged = array_values(array_unique(array_merge($plan->permissions, self::KEYS)));
            if ($merged !== array_values($plan->permissions)) { $plan->forceFill(['permissions' => $merged])->save(); }
        });
    }

    public function down(): void {}
};
