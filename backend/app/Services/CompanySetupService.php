<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Modules\WaChat\Models\AutomationRule;
use Illuminate\Support\Facades\DB;

class CompanySetupService
{
    public function setup(Company $company): void
    {
        DB::transaction(function () use ($company) {
            $this->syncDefaultRoles($company);
            $this->createDefaultAutomations($company);
        });
    }

    /**
     * Create (or refresh) the company's default roles and their permissions.
     * Idempotent — matches on (company_id, name), so re-running picks up any
     * change to the permission catalogue or the role definitions below.
     */
    public function syncDefaultRoles(Company $company): void
    {
        $allPermissions = Permission::all();

        if ($allPermissions->isEmpty()) {
            return; // Permissions not seeded yet — skip
        }

        $byKey = $allPermissions->pluck('id', 'key');

        $available = \App\Support\WorkspacePermissions::availableFor($company);

        $off = $this->disabledRoles();
        foreach ($this->roleDefs() as $def) {
            // a default role the superadmin switched off is not created for new companies (roles a company already has are left alone)
            if (in_array($def['name'], $off, true)) { continue; }
            // the roles that work in a business area get the area their company's services actually offer (see defaultMainFor)
            if (isset(self::MAIN_PREFERENCES[$def['name']])) { $def['access_main'] = $this->defaultMainFor($def['name'], $available); }
            $permKeys = array_values(array_unique($def['permissions']));
            $permIds  = array_values(array_filter(array_map(fn ($k) => $byKey[$k] ?? null, $permKeys)));
            unset($def['permissions']);

            $role = Role::updateOrCreate(
                ['company_id' => $company->id, 'name' => $def['name']],
                array_merge($def, [
                    'label'       => $def['name'],
                    'is_system'   => false,
                    'is_active'   => true,
                    'permissions' => $permKeys,
                    // "Admin" is this company's de facto full-access tier — protect it from
                    // being edited down to nothing or deleted, so a company can never end up
                    // with no admin-tier role at all (see RoleController::update()/destroy()).
                    'protected'   => $def['name'] === 'Admin',
                ])
            );

            $role->permissionRelations()->sync($permIds);
        }
    }

    /**
     * Which workspace each business role works in, best first. The first one the company's plan offers is the role's main access section — it sets the
     * login dashboard and menu. Admin and Viewer are left without one: a section ADDS its permissions to the role's, which would give Admin role
     * management and let Viewer edit.
     */
    public const MAIN_PREFERENCES = [
        'Manager'             => ['sales', 'marketing', 'hr', 'accounts'],
        'Sales Agent'         => ['sales', 'marketing'],
        'Support Agent'       => ['sales', 'marketing'],
        'Marketing Executive' => ['marketing', 'sales'],
    ];

    /** The main access section for a default role on a company whose plan offers [$available] workspaces; null when none of its choices is offered. */
    public function defaultMainFor(string $roleName, array $available): ?string
    {
        foreach (self::MAIN_PREFERENCES[$roleName] ?? [] as $w) {
            if (in_array($w, $available, true)) { return $w; }
        }
        return null;
    }

    /** After a plan or service change: re-pick the main section of the business default roles, leaving their permissions and names alone. */
    public function syncDefaultRoleSections(Company $company): void
    {
        $available = \App\Support\WorkspacePermissions::availableFor($company);
        foreach (array_keys(self::MAIN_PREFERENCES) as $name) {
            Role::where('company_id', $company->id)->where('name', $name)->update(['access_main' => $this->defaultMainFor($name, $available)]);
        }
    }

    /**
     * The default roles every company starts with, as the platform ships them: name => {name, description, color, sort_order, access_main?, permissions: keys}.
     * Permission keys that do not exist in the catalogue are dropped.
     */
    public function builtInRoleDefs(): array
    {
        $all     = Permission::all();
        $has     = array_flip($all->pluck('key')->all());
        $viewer  = $all->where('type', 'viewer')->pluck('key')->all();
        $pick    = fn (array $keys) => array_values(array_filter($keys, fn ($k) => isset($has[$k])));
        // Manager keeps the old behaviour (manage → can also delete there); Sales Agent / Support Agent / Viewer get no Delete until a role editor ticks it
        $withDelete = fn (array $keys) => array_values(array_unique(array_merge($keys, array_filter(array_map(
            fn ($k) => str_ends_with($k, '.manage') && isset($has[substr($k, 0, -7) . '.delete']) ? substr($k, 0, -7) . '.delete' : null, $keys)))));

        $defs = [
            ['name' => 'Admin', 'description' => 'Full access except billing and role management', 'color' => '#6366f1', 'sort_order' => 1,
             'permissions' => array_values(array_filter(array_keys($has), fn ($k) => !in_array($k, ['plans.manage', 'roles.manage', 'roles.delete'])))],
            ['name' => 'Manager', 'description' => 'Can view everything, manage core sections', 'color' => '#3b82f6', 'sort_order' => 2,
             'permissions' => $withDelete(array_unique(array_merge($viewer, $pick([
                 'contacts.manage', 'labels.manage', 'campaigns.manage', 'flow_builder.manage', 'inbox.manage', 'leads.manage', 'surveys.manage', 'templates.manage',
                 'wa_chat.sessions.manage', 'wa_chat.chats.manage', 'wa_chat.message_sender.manage', 'wa_agent.automations.manage', 'wa_agent.leads.manage',
                 'staff.manage', 'instagram.manage', 'catalog.manage', 'integrations.manage', 'lead_assignment.manage',
             ]))))],
            ['name' => 'Sales Agent', 'description' => 'Manages contacts, leads, chats and messages', 'color' => '#10b981', 'sort_order' => 3,
             'permissions' => $pick([
                 'dashboard.view', 'contacts.view', 'contacts.manage', 'leads.view', 'leads.manage', 'campaigns.view', 'inbox.view', 'inbox.manage',
                 'message_logs.view', 'templates.view', 'wa_chat.chats.view', 'wa_chat.chats.manage', 'wa_chat.message_sender.view', 'wa_chat.message_sender.manage',
                 'wa_agent.leads.view', 'sales_tracker.view',
             ])],
            ['name' => 'Marketing Executive', 'description' => 'Runs campaigns, templates, flows and audiences — no leads, HR, accounts or channel setup', 'color' => '#f97316', 'sort_order' => 4,
             'access_main' => 'marketing',
             'permissions' => $pick([
                 'dashboard.view', 'leads.view', 'contacts.view', 'contacts.manage', 'labels.view', 'blacklist.view', 'campaigns.view', 'templates.view', 'inbox.view', 'inbox.manage',
                 'message_logs.view', 'surveys.view', 'flow_builder.view', 'wa_chat.chats.view', 'wa_chat.chats.manage', 'wa_chat.message_sender.view', 'wa_chat.message_sender.manage',
                 'wa_chat.templates.view', 'meta_ads.view', 'instagram.view', 'wa_cloud.view', 'wa_agent.ai.view', 'reports.view',
             ])],
            ['name' => 'Support Agent', 'description' => 'Handles customer support via inbox and chats', 'color' => '#f59e0b', 'sort_order' => 4,
             'permissions' => $pick(['dashboard.view', 'contacts.view', 'contacts.manage', 'inbox.view', 'inbox.manage', 'wa_chat.chats.view', 'wa_chat.chats.manage', 'message_logs.view'])],
            ['name' => 'Viewer', 'description' => 'Read-only access to all sections', 'color' => '#6b7280', 'sort_order' => 5, 'permissions' => $viewer],
        ];
        $out = [];
        foreach ($defs as $d) { $out[$d['name']] = $d; }
        return $out;
    }

    /** Default roles switched off in Workspaces & Roles → Default roles: new companies do not get them. Admin is always created. */
    public function disabledRoles(): array
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('platform_settings')) { return []; }
            $v = json_decode((string) DB::table('platform_settings')->where('key', 'default_roles_disabled')->value('value'), true);
            return array_values(array_diff(array_filter((array) $v, 'is_string'), ['Admin']));
        } catch (\Throwable) {
            return [];
        }
    }

    public function setRoleEnabled(string $name, bool $enabled): void
    {
        $list = array_values(array_diff($this->disabledRoles(), [$name]));
        if (!$enabled) { $list[] = $name; }
        DB::table('platform_settings')->updateOrInsert(['key' => 'default_roles_disabled'], ['value' => json_encode(array_values(array_unique($list))), 'updated_at' => now(), 'created_at' => now()]);
    }

    /** The default roles with the superadmin's edits (Workspaces & Roles → Default roles) applied. */
    public function roleDefs(): array
    {
        $defs = $this->builtInRoleDefs();
        $presets = \Illuminate\Support\Facades\Schema::hasTable('default_role_presets')
            ? \Illuminate\Support\Facades\DB::table('default_role_presets')->pluck('permissions', 'name') : collect();
        $exists = array_flip(Permission::pluck('key')->all());
        foreach ($defs as $name => $d) {
            if (!isset($presets[$name])) { continue; }
            $keys = json_decode((string) $presets[$name], true);
            if (is_array($keys)) { $defs[$name]['permissions'] = array_values(array_filter($keys, fn ($k) => isset($exists[$k]))); }
        }
        return $defs;
    }

    private function createDefaultAutomations(Company $company): void
    {
        $automations = [
            [
                'rule_type'  => 'welcome_message',
                'name'       => 'Welcome Message',
                'is_active'  => false,
                'priority'   => 1,
                'conditions' => ['first_message_only' => true],
                'actions'    => [
                    'message'       => 'Hello {{name}}! Welcome to ' . $company->name . '. How can we help you today?',
                    'delay_seconds' => 0,
                ],
            ],
            [
                'rule_type'   => 'out_of_office',
                'name'        => 'Out of Office',
                'is_active'   => false,
                'priority'    => 2,
                'conditions'  => [
                    'days'     => [1, 2, 3, 4, 5],
                    'start'    => '09:00',
                    'end'      => '18:00',
                    'timezone' => 'Asia/Kolkata',
                ],
                'actions' => [
                    'message' => 'Thank you for contacting ' . $company->name . '! Our office hours are Mon–Fri 9 AM–6 PM IST. We will get back to you shortly.',
                ],
            ],
        ];

        foreach ($automations as $def) {
            AutomationRule::firstOrCreate(
                ['company_id' => $company->id, 'rule_type' => $def['rule_type']],
                array_merge($def, ['company_id' => $company->id])
            );
        }
    }
}
