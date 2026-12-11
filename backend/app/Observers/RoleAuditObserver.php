<?php

namespace App\Observers;

use App\Models\Role;
use App\Support\AuditLog;

/** Role changes go in the company audit log: who created, renamed, re-permissioned or deleted a role. */
class RoleAuditObserver
{
    public function created(Role $r): void { AuditLog::record('roles', 'created', "Role “{$r->name}” created", ['role_id' => $r->id], (int) $r->company_id); }

    public function updated(Role $r): void
    {
        $changed = array_keys($r->getChanges());
        if (!array_diff($changed, ['updated_at'])) { return; }
        $perm = $r->wasChanged('permissions') ? $this->diff((array) $r->getOriginal('permissions'), (array) $r->permissions) : null;
        $what = [];
        if ($perm) { $what[] = ($perm['added'] ? count($perm['added']) . ' permission(s) added' : '') . ($perm['added'] && $perm['removed'] ? ', ' : '') . ($perm['removed'] ? count($perm['removed']) . ' removed' : ''); }
        $other = array_values(array_diff($changed, ['permissions', 'updated_at']));
        if ($other) { $what[] = implode(', ', $other) . ' changed'; }
        AuditLog::record('roles', 'updated', "Role “{$r->name}”: " . (implode('; ', array_filter($what)) ?: 'updated'), ['role_id' => $r->id] + ($perm ?? []), (int) $r->company_id);
    }

    public function deleted(Role $r): void { AuditLog::record('roles', 'deleted', "Role “{$r->name}” deleted", ['role_id' => $r->id], (int) $r->company_id); }

    private function diff(array $old, array $new): array { return ['added' => array_values(array_diff($new, $old)), 'removed' => array_values(array_diff($old, $new))]; }
}
