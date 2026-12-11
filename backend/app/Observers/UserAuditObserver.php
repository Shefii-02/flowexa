<?php

namespace App\Observers;

use App\Models\Role;
use App\Models\User;
use App\Support\AuditLog;

/** Staff changes that matter for access go in the audit log (not logins or counters). */
class UserAuditObserver
{
    private const WATCH = ['role_id', 'is_active', 'department', 'designation', 'email', 'phone', 'max_leads', 'portal_access', 'mobile_access', 'extra_permissions', 'accessible_user_ids', 'web_screens', 'mobile_screens'];

    public function created(User $u): void { AuditLog::record('staff', 'created', "Staff member {$u->name} added", ['user_id' => $u->id], (int) $u->company_id); }

    public function updated(User $u): void
    {
        $changed = array_values(array_intersect(array_keys($u->getChanges()), self::WATCH));
        if (!$changed) { return; }
        $bits = [];
        if (in_array('is_active', $changed, true)) { $bits[] = $u->is_active ? 'enabled' : 'disabled'; }
        if (in_array('role_id', $changed, true)) {
            $names = Role::whereIn('id', array_filter([$u->getOriginal('role_id'), $u->role_id]))->pluck('name', 'id');
            $bits[] = 'role ' . ($names[$u->getOriginal('role_id')] ?? 'none') . ' → ' . ($names[$u->role_id] ?? 'none');
        }
        $rest = array_values(array_diff($changed, ['is_active', 'role_id']));
        if ($rest) { $bits[] = implode(', ', $rest) . ' changed'; }
        AuditLog::record('staff', in_array('is_active', $changed, true) ? ($u->is_active ? 'enabled' : 'disabled') : 'updated', "{$u->name}: " . implode('; ', $bits), ['user_id' => $u->id, 'fields' => $changed], (int) $u->company_id);
    }

    public function deleted(User $u): void { AuditLog::record('staff', 'deleted', "Staff member {$u->name} deleted", ['user_id' => $u->id], (int) $u->company_id); }
}
