<?php

/**
 * Prebuilt access sections. A staff member gets one "main" section plus any number of sub sections;
 * their effective permissions are their role's permissions PLUS every assigned section's.
 * '*' = every permission in the catalogue. Keys must match PermissionsSeeder.
 */
$sections = [
    'company_admin' => [
        'label' => 'Company Admin', 'icon' => '🏢', 'color' => '#6366f1',
        'description' => 'Full access to everything in the company.',
        'permissions' => ['*'],
    ],
    'administrators' => [
        'label' => 'Administrators', 'icon' => '🛡️', 'color' => '#0ea5e9',
        'description' => 'Staff, roles, settings, devices and integrations.',
        'permissions' => [
            'pages.website_widget', 'pages.short_links',   // marketing content and the site widget are not every team's page
            'dashboard.view', 'staff.view', 'staff.manage', 'roles.view', 'roles.manage', 'settings.view', 'settings.manage',
            'devices.view', 'devices.manage', 'integrations.view', 'integrations.manage', 'plans.view', 'wallet.view',
            'reports.view', 'message_logs.view', 'message_logs.manage', 'blacklist.view', 'blacklist.manage',
            // newer permissions
            'dashboard.manage', 'phone_numbers.view', 'phone_numbers.manage', 'wa_chat.sessions.view', 'wa_chat.sessions.manage', 'wa_chat.sessions.view_all',
            'wa_chat.api_keys.view', 'wa_chat.api_keys.manage', 'otp.view', 'otp.manage',
            'team_chat.view', 'team_chat.groups', 'team_chat.moderate', 'team_chat.delete',
            'widget_chat.review', 'calendar.view_all', 'calendar.manage_all', 'hr.attendance.view_all',
            'leads.view_all', 'inbox.view_all', 'instagram.view_all', 'meta_ads.view_all',
        ],
    ],
    'sales' => [
        'label' => 'Sales Team', 'icon' => '💼', 'color' => '#22c55e',
        'description' => 'Leads, contacts, chats and follow-ups.',
        'permissions' => [
            'dashboard.view', 'leads.view', 'leads.manage', 'sales_tracker.view', 'contacts.view', 'contacts.manage', 'labels.view', 
            'inbox.view', 'inbox.manage', 'wa_chat.sessions.view', 'wa_chat.chats.view', 'wa_chat.chats.manage',
            'wa_chat.message_sender.view', 'wa_chat.message_sender.manage', 'templates.view', 'catalog.view',
            'wa_agent.leads.view', 'wa_agent.leads.manage', 'wa_agent.pipelines.view', 'reports.view', 'blacklist.view',
            // newer permissions
            'team_chat.view', 'team_chat.groups', 'widget_chat.handle',
        ],
    ],
    'marketing' => [
        'label' => 'Marketing Team', 'icon' => '📣', 'color' => '#f97316',
        'description' => 'Campaigns, templates, flows, social and ads.',
        'permissions' => [
            'pages.website_widget', 'pages.short_links',   // marketing content and the site widget are not every team's page
            'dashboard.view', 'leads.view', 'campaigns.view', 'campaigns.manage', 'templates.view', 'templates.manage', 'contacts.view',
            'labels.view', 'labels.manage', 'surveys.view', 'surveys.manage', 'message_logs.view', 'flow_builder.view',
            'flow_builder.manage', 'meta_ads.view', 'meta_ads.manage', 'instagram.view', 'instagram.manage', 
            'catalog.view', 'catalog.manage', 'wa_cloud.view', 'wa_agent.automations.view', 'wa_agent.automations.manage',
            'wa_agent.knowledge.view', 'wa_agent.knowledge.manage', 'reports.view',
            // newer permissions
            'wa_chat.templates.view', 'wa_chat.templates.manage', 'wa_chat.sessions.view', 
            'wa_cloud.manage', 'phone_numbers.view', 
            'wa_agent.ai.view', 'wa_agent.pipelines.view', 
            'wa_chat.chats.view', 'wa_chat.chats.manage', 'wa_chat.message_sender.view', 'wa_chat.message_sender.manage',
            'inbox.view', 'inbox.manage', 'contacts.manage', 'blacklist.view', 'blacklist.manage',
            'team_chat.view', 'team_chat.groups', 'widget_chat.review',
        ],
    ],
    'hr' => [
        'label' => 'HR Team', 'icon' => '👥', 'color' => '#ec4899',
        'description' => 'Attendance, leave, payroll and staff directory.',
        'permissions' => [
            'dashboard.view', 'hr.manage', 'hr.attendance.view_all', 'hr.attendance.edit', 'hr.attendance.view_photos', 'hr.leave.approve', 'staff.view', 'reports.view',
            // newer permissions
            'hr.sales_activity.view', 'hr.sales_activity.manage', 'sales_tracker.view_all', 'sales_tracker.verify', 'calendar.view_all', 'team_chat.view', 'team_chat.groups',
        ],
    ],
    'accounts' => [
        'label' => 'Accounts Team', 'icon' => '🧾', 'color' => '#eab308',
        'description' => 'Books, ledgers, wallet and billing.',
        'permissions' => [
            'accounts.approve',   // reviews vouchers that need a second person (never their own)
            'dashboard.view', 'accounts.read', 'accounts.manage', 'wallet.view', 'wallet.manage', 'plans.view', 'reports.view',
            // newer permissions
            'plans.manage', 'team_chat.view', 'team_chat.groups',
        ],
    ],
    'rnd' => [
        'label' => 'R&D Lab', 'icon' => '🧪', 'color' => '#8b5cf6',
        'description' => 'Research & development — only the common tools (tasks, to-do, team chat, notes, attendance). No leads, sales, marketing, HR or accounts data.',
        'permissions' => ['dashboard.view', 'team_chat.view', 'team_chat.groups'],
    ],
];

// The "pages open to everyone" permissions (pages.*) ride along with every section, so someone whose access comes from sections alone still sees them.
$everyonePages = [
    'pages.dashboard', 'pages.media_library', 'pages.wa_chat_media', 'pages.wa_chat_export',
    'pages.hr_dashboard', 'pages.my_attendance', 'pages.my_target', 'pages.sales_activity', 'pages.my_payroll', 'pages.ask',
    'pages.sticky_notes', 'pages.todo', 'pages.support', 'pages.setup_guide',
];
foreach ($sections as $key => $section) {
    if (! in_array('*', $section['permissions'], true)) {
        $sections[$key]['permissions'] = array_values(array_unique(array_merge($section['permissions'], $everyonePages)));
    }
}

return $sections;
