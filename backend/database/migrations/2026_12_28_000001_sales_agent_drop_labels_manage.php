<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A Sales Agent should not create / edit / delete the company's labels (the default role never had it; some companies' copies did). */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('roles')) { return; }
        $ids = DB::table('roles')->whereRaw('LOWER(name) = ?', ['sales agent'])->pluck('id');
        if (Schema::hasTable('role_permissions') && Schema::hasTable('permissions')) {   // the pivot copy
            $pid = DB::table('permissions')->where('key', 'labels.manage')->value('id');
            if ($pid) { DB::table('role_permissions')->whereIn('role_id', $ids)->where('permission_id', $pid)->delete(); }
        }
        if (!in_array('permissions', Schema::getColumnListing('roles'), true)) { return; }   // the JSON copy
        foreach (DB::table('roles')->whereRaw('LOWER(name) = ?', ['sales agent'])->get(['id', 'permissions']) as $r) {
            $perms = json_decode($r->permissions ?? '[]', true);
            if (!is_array($perms) || !in_array('labels.manage', $perms, true)) { continue; }
            DB::table('roles')->where('id', $r->id)->update(['permissions' => json_encode(array_values(array_diff($perms, ['labels.manage'])))]);
        }
    }

    public function down(): void {}
};
