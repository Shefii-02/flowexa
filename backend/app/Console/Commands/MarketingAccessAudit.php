<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Finds marketing-only staff whose own role or personal extras still grant HR / accounts / staff / API-gateway permissions (given by hand
 * before the Marketing Team section was tightened). Report-only by default; --fix strips them from the person's personal extras. Permissions
 * held on a role are only reported, because a role is shared — change those in Roles.
 */
class MarketingAccessAudit extends Command
{
    protected $signature = 'marketing:audit-access {--company= : limit to one company id} {--fix : remove the forbidden permissions from personal extras}';
    protected $description = 'List marketing staff who hold HR, accounts, staff or API-gateway permissions by hand';

    public const FORBIDDEN = ['hr.manage', 'hr.attendance.view_all', 'hr.attendance.edit', 'hr.leave.approve', 'accounts.read', 'accounts.manage', 'wallet.manage', 'plans.manage',
        'staff.manage', 'roles.manage', 'settings.manage', 'leads.manage', 'leads.view_all', 'otp.view', 'otp.manage', 'wa_chat.api_keys.view', 'wa_chat.api_keys.manage',
        'wa_chat.webhooks.view', 'wa_chat.sessions.manage', 'phone_numbers.manage',
        'wa_agent.ai.manage', 'wa_agent.pipelines.manage', 'meta_ads.view_all', 'instagram.view_all'];

    public function handle(): int
    {
        $found = 0;
        User::with('role')->when($this->option('company'), fn ($q, $c) => $q->where('company_id', $c))->where('is_active', true)->chunkById(200, function ($users) use (&$found) {
            foreach ($users as $u) {
                $sections = $u->accessSectionKeys();
                // marketing-only: other teams (admin, HR, accounts, sales) legitimately hold these
                if (!in_array('marketing', $sections, true) || array_diff($sections, ['marketing'])) continue;
                $extra = array_values(array_intersect(self::FORBIDDEN, (array) ($u->extra_permissions ?? [])));
                $role = array_values(array_intersect(self::FORBIDDEN, (array) ($u->role?->permissions ?? [])));
                if (!$extra && !$role) continue;
                $found++;
                $this->line("#{$u->id} {$u->name} (company {$u->company_id})" . ($role ? "  role “{$u->role->name}”: " . implode(', ', $role) : '') . ($extra ? "  personal: " . implode(', ', $extra) : ''));
                if ($this->option('fix') && $extra) {
                    $u->forceFill(['extra_permissions' => array_values(array_diff((array) $u->extra_permissions, self::FORBIDDEN))])->save();
                    $this->info('   ↳ removed personal extras');
                }
            }
        });
        $this->info($found ? "$found marketing staff hold these by hand." . ($this->option('fix') ? '' : ' Run with --fix to strip personal extras; edit the role for role-level ones.') : 'No marketing-only staff hold extra HR / accounts / API permissions.');
        return self::SUCCESS;
    }
}
