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

        $allViewer = $allPermissions->where('type', 'viewer')->pluck('id')->toArray();
        $allManage = $allPermissions->where('type', 'manage')->pluck('id')->toArray();
        $allIds    = $allPermissions->pluck('id')->toArray();

        $byKey = $allPermissions->pluck('id', 'key');

        $pick = fn(array $keys) => array_values(array_filter(
            array_map(fn($k) => $byKey[$k] ?? null, $keys),
            fn($v) => !is_null($v)
        ));

        // Manager keeps the old behaviour (manage → can also delete there); Sales Agent / Support Agent / Viewer get no Delete until a role editor ticks it
        $withDelete = fn (array $ids) => array_values(array_unique(array_merge($ids, array_filter(array_map(function ($id) use ($allPermissions, $byKey) {
            $k = $allPermissions->find($id)?->key;
            return $k && str_ends_with($k, '.manage') ? ($byKey[substr($k, 0, -7) . '.delete'] ?? null) : null;
        }, $ids)))));

        $roles = [
            [
                'name'        => 'Admin',
                'description' => 'Full access except billing and role management',
                'color'       => '#6366f1',
                'sort_order'  => 1,
                'permissions' => array_values(array_filter($allIds, fn($id) =>
                    !in_array($allPermissions->find($id)?->key, ['plans.manage', 'roles.manage', 'roles.delete'])
                )),
            ],
            [
                'name'        => 'Manager',
                'description' => 'Can view everything, manage core sections',
                'color'       => '#3b82f6',
                'sort_order'  => 2,
                'permissions' => $withDelete(array_unique(array_merge(
                    $allViewer,
                    $pick([
                        'contacts.manage', 'labels.manage', 'campaigns.manage',
                        'flow_builder.manage', 'inbox.manage', 'leads.manage',
                        'surveys.manage', 'templates.manage',
                        'wa_chat.sessions.manage', 'wa_chat.chats.manage',
                        'wa_chat.message_sender.manage',
                        'wa_agent.automations.manage', 'wa_agent.leads.manage',
                        'staff.manage',
                        'instagram.manage', 'catalog.manage', 'integrations.manage', 'lead_assignment.manage',
                    ])
                ))),
            ],
            [
                'name'        => 'Sales Agent',
                'description' => 'Manages contacts, leads, chats and messages',
                'color'       => '#10b981',
                'sort_order'  => 3,
                'permissions' => $pick([
                    'dashboard.view', 'contacts.view', 'contacts.manage',
                    'leads.view', 'leads.manage',
                    'campaigns.view', 'inbox.view', 'inbox.manage',
                    'message_logs.view', 'templates.view',
                    'wa_chat.chats.view', 'wa_chat.chats.manage',
                    'wa_chat.message_sender.view', 'wa_chat.message_sender.manage',
                    'wa_agent.leads.view',
                ]),
            ],
            [
                'name'        => 'Marketing Executive',
                'description' => 'Runs campaigns, templates, flows and audiences — no leads, HR, accounts or channel setup',
                'color'       => '#f97316',
                'sort_order'  => 4,
                'access_main' => 'marketing',
                'permissions' => $pick([
                    'dashboard.view', 'leads.view', 'contacts.view', 'contacts.manage', 'labels.view', 'blacklist.view',
                    'campaigns.view', 'templates.view', 'inbox.view', 'inbox.manage', 'message_logs.view', 'surveys.view', 'flow_builder.view',
                    'wa_chat.chats.view', 'wa_chat.chats.manage', 'wa_chat.message_sender.view', 'wa_chat.message_sender.manage', 'wa_chat.templates.view',
                    'meta_ads.view', 'instagram.view', 'wa_cloud.view', 'wa_agent.ai.view', 'reports.view',
                ]),
            ],
            [
                'name'        => 'Support Agent',
                'description' => 'Handles customer support via inbox and chats',
                'color'       => '#f59e0b',
                'sort_order'  => 4,
                'permissions' => $pick([
                    'dashboard.view', 'contacts.view', 'contacts.manage',
                    'inbox.view', 'inbox.manage',
                    'wa_chat.chats.view', 'wa_chat.chats.manage',
                    'message_logs.view',
                ]),
            ],
            [
                'name'        => 'Viewer',
                'description' => 'Read-only access to all sections',
                'color'       => '#6b7280',
                'sort_order'  => 5,
                'permissions' => $allViewer,
            ],
        ];

        foreach ($roles as $def) {
            $permIds = array_values(array_unique($def['permissions']));
            unset($def['permissions']);

            $permKeys = $allPermissions->whereIn('id', $permIds)->pluck('key')->values()->toArray();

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
