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

    /** Marketing tools a sales role should not hold (they spend ad money / AI credits and publish to customers). */
    public const MARKETING_MANAGE = ['campaigns.manage', 'flow_builder.manage', 'surveys.manage', 'meta_ads.manage', 'meta_ads.view_all', 'instagram.manage', 'wa_agent.ai.manage', 'wa_agent.automations.manage'];

    public function handle(): int
    {
        $this->salesWithMarketing();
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

    /**
     * People whose MAIN section is Sales (or who have none) but who also have the Marketing view switched on, or whose role / personal extras carry
     * marketing manage permissions. The Marketing section grants campaign, flow, survey and ads management to whoever has it, so a sales person with it
     * can manage them. Fix per person: remove the Marketing section (Staff → Access) and give marketing work to a "Marketing Executive" instead.
     */
    private function salesWithMarketing(): void
    {
        $n = 0;
        User::with('role')->when($this->option('company'), fn ($q, $c) => $q->where('company_id', $c))->where('is_active', true)->chunkById(200, function ($users) use (&$n) {
            foreach ($users as $u) {
                $sections = $u->accessSectionKeys();
                $main = $sections[0] ?? null;
                if ($main === 'marketing' || $main === 'company_admin' || in_array('company_admin', $sections, true)) continue;
                $viaSection = in_array('marketing', $sections, true);
                $viaRole = array_values(array_intersect(self::MARKETING_MANAGE, (array) ($u->role?->permissions ?? [])));
                $viaExtra = array_values(array_intersect(self::MARKETING_MANAGE, (array) ($u->extra_permissions ?? [])));
                if (!$viaSection && !$viaRole && !$viaExtra) continue;
                $n++;
                $this->warn("#{$u->id} {$u->name} (company {$u->company_id}, " . ($u->role?->name ?? 'no role') . ', main: ' . ($main ?? 'none') . ')'
                    . ($viaSection ? ' — has the Marketing view as an extra section' : '') . ($viaRole ? ' — role grants ' . implode(', ', $viaRole) : '') . ($viaExtra ? ' — personal extras ' . implode(', ', $viaExtra) : ''));
                if ($this->option('fix') && $viaExtra) {
                    $u->forceFill(['extra_permissions' => array_values(array_diff((array) $u->extra_permissions, self::MARKETING_MANAGE))])->save();
                    $this->info('   ↳ removed personal marketing extras');
                }
            }
        });
        $this->line($n ? "$n non-marketing staff can manage marketing tools (see above)." : 'No sales / other staff hold marketing manage permissions.');
        $this->line('');
    }
}
