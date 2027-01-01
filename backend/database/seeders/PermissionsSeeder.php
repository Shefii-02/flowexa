<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionsSeeder extends Seeder
{
    // ── Full permission catalogue ─────────────────────────────────────────────
    public const PERMISSIONS = [
        // Dashboard
        ['key' => 'dashboard.view',    'label' => 'View Dashboard',           'group' => 'Dashboard',                    'type' => 'viewer', 'sort_order' => 10],
        ['key' => 'dashboard.manage',  'label' => 'Manage Dashboard Widgets', 'group' => 'Dashboard',                    'type' => 'manage', 'sort_order' => 11],
        // Contact Management
        ['key' => 'contacts.view',     'label' => 'View Contacts',            'group' => 'Contact Management',           'type' => 'viewer', 'sort_order' => 20],
        ['key' => 'contacts.manage',   'label' => 'Manage Contacts',          'group' => 'Contact Management',           'type' => 'manage', 'sort_order' => 21],
        // Tasks (to-dos, follow-up tasks, calendar). View = see them; manage = create, edit, complete, reassign, delete.
        ['key' => 'tasks.view',        'label' => 'View Tasks',               'group' => 'Tasks',                        'type' => 'viewer', 'sort_order' => 25],
        ['key' => 'tasks.manage',      'label' => 'Manage Tasks (create, edit, complete, reassign, delete)', 'group' => 'Tasks', 'type' => 'manage', 'sort_order' => 26],
        // Label Management
        ['key' => 'labels.view',       'label' => 'View Labels',              'group' => 'Label Management',             'type' => 'viewer', 'sort_order' => 30],
        ['key' => 'labels.manage',     'label' => 'Manage Labels',            'group' => 'Label Management',             'type' => 'manage', 'sort_order' => 31],
        // Blacklist
        ['key' => 'blacklist.view',    'label' => 'View Blacklist',           'group' => 'Blacklist Management',         'type' => 'viewer', 'sort_order' => 40],
        ['key' => 'blacklist.manage',  'label' => 'Manage Blacklist',         'group' => 'Blacklist Management',         'type' => 'manage', 'sort_order' => 41],
        // Campaigns
        ['key' => 'campaigns.view',    'label' => 'View Campaigns',           'group' => 'Campaign Management',          'type' => 'viewer', 'sort_order' => 50],
        ['key' => 'campaigns.manage',  'label' => 'Manage Campaigns',         'group' => 'Campaign Management',          'type' => 'manage', 'sort_order' => 51],
        // Accounts (books, GST, expenses). Keys deliberately don't end in ".view" so the read-only
        // roles that get every ".view" automatically do not see company financials by default.
        ['key' => 'accounts.read',     'label' => 'View Accounts & GST',      'group' => 'Accounts',                     'type' => 'viewer', 'sort_order' => 55],
        ['key' => 'accounts.manage',   'label' => 'Manage Accounts & GST',    'group' => 'Accounts',                     'type' => 'manage', 'sort_order' => 56],
        ['key' => 'accounts.approve',  'label' => 'Approve Vouchers',         'group' => 'Accounts',                     'type' => 'manage', 'sort_order' => 58],
        ['key' => 'accounts.payroll',  'label' => 'Manage Payroll & Salaries', 'group' => 'Accounts',                    'type' => 'manage', 'sort_order' => 57],   // owner/admin only by default (salaries are sensitive)
        // Flow Builder
        ['key' => 'flow_builder.view',   'label' => 'View Flow Builder',      'group' => 'Flow Builder',                 'type' => 'viewer', 'sort_order' => 60],
        ['key' => 'flow_builder.manage', 'label' => 'Manage Flow Builder',    'group' => 'Flow Builder',                 'type' => 'manage', 'sort_order' => 61],
        // Inbox
        ['key' => 'inbox.view',        'label' => 'View Inbox',               'group' => 'Inbox',                        'type' => 'viewer', 'sort_order' => 70],
        ['key' => 'inbox.manage',      'label' => 'Manage Inbox',             'group' => 'Inbox',                        'type' => 'manage', 'sort_order' => 71],
        // A company can connect multiple WA Cloud numbers — without this, a staff member
        // only sees conversations on numbers they've been explicitly given account access to
        // (see StaffAccountAccess / User::allowedAccountIds()).
        ['key' => 'inbox.view_all',    'label' => 'View inbox on every WhatsApp number', 'group' => 'Inbox',              'type' => 'viewer', 'sort_order' => 72],
        // Leads
        ['key' => 'leads.view',        'label' => 'View Leads',               'group' => 'Leads Management',             'type' => 'viewer', 'sort_order' => 80],
        ['key' => 'leads.manage',      'label' => 'Manage Leads',             'group' => 'Leads Management',             'type' => 'manage', 'sort_order' => 81],
        // Without this, a staff member only ever sees leads assigned to them (see
        // LeadController::canViewAll()). A legacy seeder (RolesSeeder) once wrote this
        // same key straight into owner/admin's JSON permissions column without it ever
        // existing as a real catalogue row — it worked by accident and would have been
        // silently wiped the next time someone ran the "sync to catalogue" action.
        ['key' => 'leads.view_all',    'label' => 'View leads assigned to anyone', 'group' => 'Leads Management',        'type' => 'viewer', 'sort_order' => 82],
        // Assignment-rule / routing config — distinct from day-to-day lead work above.
        ['key' => 'lead_assignment.manage', 'label' => 'Configure lead assignment rules', 'group' => 'Leads Management', 'type' => 'manage', 'sort_order' => 83],
        // Leads — second-level actions, grantable per role (Roles & permissions → Leads Management)
        ['key' => 'leads.verify',      'label' => 'Verify (approve) converted & closed leads', 'group' => 'Leads Management', 'type' => 'manage', 'sort_order' => 84],
        ['key' => 'leads.recall',      'label' => 'Recall assigned leads from staff',          'group' => 'Leads Management', 'type' => 'manage', 'sort_order' => 85],
        // Sales Tracker (part of CRM): monthly sales sheets fed from leads
        ['key' => 'sales_tracker.view',      'label' => 'View my Sales Tracker sheet',                      'group' => 'Sales Tracker', 'type' => 'viewer', 'sort_order' => 86],
        ['key' => 'sales_tracker.view_all',  'label' => 'View every staff member’s Sales Tracker rows',     'group' => 'Sales Tracker', 'type' => 'viewer', 'sort_order' => 87],
        ['key' => 'sales_tracker.manage',    'label' => 'Manage Sales Tracker (edit anyone’s rows, add duplicates, Google sync)', 'group' => 'Sales Tracker', 'type' => 'manage', 'sort_order' => 88],
        ['key' => 'sales_tracker.templates', 'label' => 'Manage Sales Tracker templates & monthly targets', 'group' => 'Sales Tracker', 'type' => 'manage', 'sort_order' => 89],
        ['key' => 'sales_tracker.verify',    'label' => 'Verify (approve / reject) Sales Tracker entries',  'group' => 'Sales Tracker', 'type' => 'manage', 'sort_order' => 92],
        // Message Logs
        ['key' => 'message_logs.view',   'label' => 'View Message Logs',      'group' => 'Message Logs',                 'type' => 'viewer', 'sort_order' => 90],
        ['key' => 'message_logs.manage', 'label' => 'Manage Message Logs',    'group' => 'Message Logs',                 'type' => 'manage', 'sort_order' => 91],
        // Meta Ads
        ['key' => 'meta_ads.view',     'label' => 'View Meta Ads',            'group' => 'Meta Ads',                     'type' => 'viewer', 'sort_order' => 100],
        ['key' => 'meta_ads.manage',   'label' => 'Manage Meta Ads',          'group' => 'Meta Ads',                     'type' => 'manage', 'sort_order' => 101],
        // A company can connect multiple ad accounts; without this a staff member only
        // sees ad accounts they've been explicitly granted access to (StaffAccountAccess).
        ['key' => 'meta_ads.view_all', 'label' => 'View every connected ad account', 'group' => 'Meta Ads', 'type' => 'viewer', 'sort_order' => 102],
        // WA Cloud
        ['key' => 'wa_cloud.view',   'label' => 'View WA Cloud',   'group' => 'WA Cloud', 'type' => 'viewer', 'sort_order' => 105],
        ['key' => 'wa_cloud.manage', 'label' => 'Manage WA Cloud', 'group' => 'WA Cloud', 'type' => 'manage', 'sort_order' => 106],
        // Instagram — connected accounts, keyword auto-DM bot, comment moderation, DM inbox.
        // A company can connect multiple IG accounts; view_all mirrors inbox.view_all/
        // wa_chat.sessions.view_all — without it a staff member only sees accounts they've
        // been explicitly granted access to.
        ['key' => 'instagram.view',      'label' => 'View Instagram',                    'group' => 'Instagram', 'type' => 'viewer', 'sort_order' => 112],
        ['key' => 'instagram.manage',    'label' => 'Manage Instagram (connect, automations, comments)', 'group' => 'Instagram', 'type' => 'manage', 'sort_order' => 113],
        ['key' => 'instagram.view_all',  'label' => 'View every connected Instagram account', 'group' => 'Instagram', 'type' => 'viewer', 'sort_order' => 114],
        // Catalog — listings/products the AI agent answers about and matches leads against.
        ['key' => 'catalog.view',   'label' => 'View Catalog',   'group' => 'Catalog', 'type' => 'viewer', 'sort_order' => 115],
        ['key' => 'widget_chat.handle', 'label' => 'Handle Website Live Chats (get alerts, accept, reply)', 'group' => 'Website Chat', 'type' => 'manage', 'sort_order' => 117],
        ['key' => 'widget_chat.delete', 'label' => 'Delete Website Chat Conversations (and their files)', 'group' => 'Website Chat', 'type' => 'manage', 'sort_order' => 118],
        ['key' => 'widget_chat.review', 'label' => 'Review Website Chat Analytics & Unsatisfied Chats', 'group' => 'Website Chat', 'type' => 'manage', 'sort_order' => 119],
        ['key' => 'catalog.manage', 'label' => 'Manage Catalog (incl. import/export)', 'group' => 'Catalog', 'type' => 'manage', 'sort_order' => 116],
        // Integrations — Google Sheets/Drive connect + sync config.
        ['key' => 'integrations.view',   'label' => 'View Integrations',   'group' => 'Integrations', 'type' => 'viewer', 'sort_order' => 117],
        ['key' => 'integrations.manage', 'label' => 'Manage Integrations', 'group' => 'Integrations', 'type' => 'manage', 'sort_order' => 118],
        // HR / Attendance
        ['key' => 'hr.manage',            'label' => 'Manage HR settings, break & leave types', 'group' => 'HR', 'type' => 'manage', 'sort_order' => 107],
        ['key' => 'hr.attendance.view_all', 'label' => 'View team attendance',                  'group' => 'HR', 'type' => 'viewer', 'sort_order' => 108],
        ['key' => 'hr.leave.approve',     'label' => 'Approve leave & overtime',                'group' => 'HR', 'type' => 'manage', 'sort_order' => 109],
        ['key' => 'hr.attendance.edit',   'label' => 'Add / edit attendance entries & sessions', 'group' => 'HR', 'type' => 'manage', 'sort_order' => 330],
        ['key' => 'hr.attendance.view_photos', 'label' => 'View attendance selfies & locations',  'group' => 'HR', 'type' => 'viewer', 'sort_order' => 331],
        // HR — sales activity monitoring (needs the HR section)
        ['key' => 'hr.sales_activity.view',   'label' => 'Monitor team sales activity (calls, follow-ups, conversions)', 'group' => 'HR', 'type' => 'viewer', 'sort_order' => 332],
        ['key' => 'hr.sales_activity.manage', 'label' => 'Set daily / monthly sales activity targets & lead cost',       'group' => 'HR', 'type' => 'manage', 'sort_order' => 333],
        // Calendar (Tasks section) — without these a staff member only sees and manages their own bookings
        ['key' => 'calendar.view_all',   'label' => "See every staff member's calendar bookings",                  'group' => 'Calendar', 'type' => 'viewer', 'sort_order' => 340],
        ['key' => 'calendar.manage_all', 'label' => 'Book, reschedule and cancel for any staff member',            'group' => 'Calendar', 'type' => 'manage', 'sort_order' => 341],
        // Phone Numbers
        ['key' => 'phone_numbers.view',   'label' => 'View Phone Numbers',    'group' => 'Phone Numbers',                'type' => 'viewer', 'sort_order' => 110],
        ['key' => 'phone_numbers.manage', 'label' => 'Manage Phone Numbers',  'group' => 'Phone Numbers',                'type' => 'manage', 'sort_order' => 111],
        // Reports & Analytics
        ['key' => 'reports.view',      'label' => 'View Reports',             'group' => 'Reports & Analytics',          'type' => 'viewer', 'sort_order' => 120],
        ['key' => 'reports.manage',    'label' => 'Export & Manage Reports',  'group' => 'Reports & Analytics',          'type' => 'manage', 'sort_order' => 121],
        // Settings
        ['key' => 'settings.view',     'label' => 'View Settings',            'group' => 'Settings',                     'type' => 'viewer', 'sort_order' => 130],
        ['key' => 'settings.manage',   'label' => 'Manage Settings',          'group' => 'Settings',                     'type' => 'manage', 'sort_order' => 131],
        // Surveys
        ['key' => 'surveys.view',      'label' => 'View Surveys',             'group' => 'Survey Management',            'type' => 'viewer', 'sort_order' => 140],
        ['key' => 'surveys.manage',    'label' => 'Manage Surveys',           'group' => 'Survey Management',            'type' => 'manage', 'sort_order' => 141],
        // Templates
        ['key' => 'templates.view',    'label' => 'View Templates',           'group' => 'Template Management',          'type' => 'viewer', 'sort_order' => 150],
        ['key' => 'templates.manage',  'label' => 'Manage Templates',         'group' => 'Template Management',          'type' => 'manage', 'sort_order' => 151],
        // Wallet
        ['key' => 'wallet.view',       'label' => 'View Wallet & Billing',    'group' => 'Wallet & Billing',             'type' => 'viewer', 'sort_order' => 160],
        ['key' => 'wallet.manage',     'label' => 'Manage Wallet & Billing',  'group' => 'Wallet & Billing',             'type' => 'manage', 'sort_order' => 161],
        // Staff
        ['key' => 'staff.view',        'label' => 'View Staff',               'group' => 'Staff Management',             'type' => 'viewer', 'sort_order' => 170],
        ['key' => 'staff.manage',      'label' => 'Manage Staff',             'group' => 'Staff Management',             'type' => 'manage', 'sort_order' => 171],
        ['key' => 'staff.login_as',    'label' => 'Sign in as staff',         'group' => 'Staff Management',             'type' => 'manage', 'sort_order' => 172],
        // Roles
        ['key' => 'roles.view',        'label' => 'View Roles',               'group' => 'Role Management',              'type' => 'viewer', 'sort_order' => 180],
        ['key' => 'roles.manage',      'label' => 'Manage Roles',             'group' => 'Role Management',              'type' => 'manage', 'sort_order' => 181],
        // Plans
        ['key' => 'plans.view',        'label' => 'View Plans',               'group' => 'Plan & Subscription',          'type' => 'viewer', 'sort_order' => 190],
        ['key' => 'plans.manage',      'label' => 'Manage Plans',             'group' => 'Plan & Subscription',          'type' => 'manage', 'sort_order' => 191],
        // OTP
        ['key' => 'otp.view',          'label' => 'View OTP Service',         'group' => 'OTP Management',               'type' => 'viewer', 'sort_order' => 200],
        ['key' => 'otp.manage',        'label' => 'Manage OTP Service',       'group' => 'OTP Management',               'type' => 'manage', 'sort_order' => 201],
        // WA Chat — Sessions
        ['key' => 'wa_chat.sessions.view',   'label' => 'View WA Sessions',   'group' => 'WA Chat — Sessions',           'type' => 'viewer', 'sort_order' => 210],
        ['key' => 'wa_chat.sessions.manage', 'label' => 'Manage WA Sessions', 'group' => 'WA Chat — Sessions',           'type' => 'manage', 'sort_order' => 211],
        // A company can run multiple WA Chat (open-wa) sessions/numbers; without this a
        // staff member only sees sessions — and leads sourced from them — that they've
        // been explicitly granted access to (see StaffAccountAccess).
        ['key' => 'wa_chat.sessions.view_all', 'label' => 'View every WA Chat session', 'group' => 'WA Chat — Sessions', 'type' => 'viewer', 'sort_order' => 212],
        // Team chat (internal staff chat) — a plan feature; the plan decides if it exists, these decide who may use it
        ['key' => 'team_chat.view',     'label' => 'Use team chat',                 'group' => 'Team chat', 'type' => 'viewer', 'sort_order' => 205],
        ['key' => 'team_chat.groups',   'label' => 'Create & manage chat groups',   'group' => 'Team chat', 'type' => 'manage', 'sort_order' => 206],
        ['key' => 'team_chat.delete',   'label' => 'Delete chats & groups (for everyone)', 'group' => 'Team chat', 'type' => 'manage', 'sort_order' => 208],
        ['key' => 'team_chat.moderate', 'label' => 'Moderate team chat (reports, all groups)', 'group' => 'Team chat', 'type' => 'manage', 'sort_order' => 207],
        // WA Chat — Chats
        ['key' => 'wa_chat.chats.view',   'label' => 'View WA Chats',         'group' => 'WA Chat — Chats',              'type' => 'viewer', 'sort_order' => 220],
        ['key' => 'wa_chat.chats.manage', 'label' => 'Manage WA Chats',       'group' => 'WA Chat — Chats',              'type' => 'manage', 'sort_order' => 221],
        // WA Chat — Message Sender
        ['key' => 'wa_chat.message_sender.view',   'label' => 'View Message Sender', 'group' => 'WA Chat — Message Sender', 'type' => 'viewer', 'sort_order' => 230],
        ['key' => 'wa_chat.message_sender.manage', 'label' => 'Use Message Sender',  'group' => 'WA Chat — Message Sender', 'type' => 'manage', 'sort_order' => 231],
        // WA Chat — Templates
        ['key' => 'wa_chat.templates.view',   'label' => 'View WA Templates',   'group' => 'WA Chat — Templates',        'type' => 'viewer', 'sort_order' => 240],
        ['key' => 'wa_chat.templates.manage', 'label' => 'Manage WA Templates', 'group' => 'WA Chat — Templates',        'type' => 'manage', 'sort_order' => 241],
        // WA Chat — Webhooks
        ['key' => 'wa_chat.webhooks.view',   'label' => 'View Webhooks',        'group' => 'WA Chat — Webhooks',          'type' => 'viewer', 'sort_order' => 250],
        ['key' => 'wa_chat.webhooks.manage', 'label' => 'Manage Webhooks',      'group' => 'WA Chat — Webhooks',          'type' => 'manage', 'sort_order' => 251],
        // WA Chat — API Keys
        ['key' => 'wa_chat.api_keys.view',   'label' => 'View API Keys',        'group' => 'WA Chat — API Keys',          'type' => 'viewer', 'sort_order' => 260],
        ['key' => 'wa_chat.api_keys.manage', 'label' => 'Manage API Keys',      'group' => 'WA Chat — API Keys',          'type' => 'manage', 'sort_order' => 261],
        // WA Agent — Automations
        ['key' => 'wa_agent.automations.view',   'label' => 'View Automations',   'group' => 'WA Agent — Automations',    'type' => 'viewer', 'sort_order' => 270],
        ['key' => 'wa_agent.automations.manage', 'label' => 'Manage Automations', 'group' => 'WA Agent — Automations',    'type' => 'manage', 'sort_order' => 271],
        // WA Agent — Knowledge Base
        ['key' => 'wa_agent.knowledge.view',   'label' => 'View Knowledge Base',   'group' => 'WA Agent — Knowledge Base', 'type' => 'viewer', 'sort_order' => 280],
        ['key' => 'wa_agent.knowledge.manage', 'label' => 'Manage Knowledge Base', 'group' => 'WA Agent — Knowledge Base', 'type' => 'manage', 'sort_order' => 281],
        // WA Agent — AI Agent
        ['key' => 'wa_agent.ai.view',   'label' => 'View AI Agent Config', 'group' => 'WA Agent — AI Agent',             'type' => 'viewer', 'sort_order' => 290],
        ['key' => 'wa_agent.ai.manage', 'label' => 'Manage AI Agent',      'group' => 'WA Agent — AI Agent',             'type' => 'manage', 'sort_order' => 291],
        // WA Agent — Lead Intelligence
        ['key' => 'wa_agent.leads.view',   'label' => 'View Lead Intelligence',   'group' => 'WA Agent — Lead Intelligence', 'type' => 'viewer', 'sort_order' => 300],
        ['key' => 'wa_agent.leads.manage', 'label' => 'Manage Lead Intelligence', 'group' => 'WA Agent — Lead Intelligence', 'type' => 'manage', 'sort_order' => 301],
        // WA Agent — Pipelines
        ['key' => 'wa_agent.pipelines.view',   'label' => 'View Pipelines',   'group' => 'WA Agent — Pipelines',         'type' => 'viewer', 'sort_order' => 310],
        ['key' => 'wa_agent.pipelines.manage', 'label' => 'Manage Pipelines', 'group' => 'WA Agent — Pipelines',         'type' => 'manage', 'sort_order' => 311],
        // Linked Devices — phone-app (QR / PIN) login management.
        // NB: every user can always manage their OWN devices; these keys only gate
        // viewing/managing OTHER staff members' linked devices.
        ['key' => 'devices.view',   'label' => "View Staff Linked Devices",   'group' => 'Linked Devices', 'type' => 'viewer', 'sort_order' => 320],
        ['key' => 'devices.manage', 'label' => "Manage Staff Linked Devices", 'group' => 'Linked Devices', 'type' => 'manage', 'sort_order' => 321],
        // Pages every signed-in user could open before — now tick-based per role / person. Every role starts with all of them ticked (see rolePermissions()).
        ['key' => 'pages.dashboard', 'label' => 'Open page: Dashboard', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 400],
        ['key' => 'pages.website_widget', 'label' => 'Open page: Website Widget', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 401],
        ['key' => 'pages.media_library', 'label' => 'Open page: Media Library', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 402],
        ['key' => 'pages.short_links', 'label' => 'Open page: Short Links', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 403],
        ['key' => 'pages.wa_chat_media', 'label' => 'Open page: WA Chat — Media Library', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 404],
        ['key' => 'pages.wa_chat_export', 'label' => 'Open page: WA Chat — Data Export', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 405],
        ['key' => 'pages.hr_dashboard', 'label' => 'Open page: HR — Dashboard', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 406],
        ['key' => 'pages.my_attendance', 'label' => 'Open page: HR — My Attendance', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 407],
        ['key' => 'pages.my_target', 'label' => 'Open page: HR — My Target', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 408],
        ['key' => 'pages.sales_activity', 'label' => 'Open page: HR — Sales Activity', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 409],
        ['key' => 'pages.my_payroll', 'label' => 'Open page: HR — My Payroll', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 410],
        ['key' => 'pages.ask', 'label' => 'Open page: Ask in portal', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 411],
        ['key' => 'pages.sticky_notes', 'label' => 'Open page: Sticky notes', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 412],
        ['key' => 'pages.todo', 'label' => 'Open page: To-do list', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 413],
        ['key' => 'pages.support', 'label' => 'Open page: Support', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 414],
        ['key' => 'pages.setup_guide', 'label' => 'Open page: Setup Guide', 'group' => 'Pages open to everyone by default', 'type' => 'viewer', 'sort_order' => 415],
    ];

    /** Areas where "delete" is not a separate thing (dashboard widgets, billing, plan settings …) — no .delete key is made for them. */
    private const NO_DELETE_AREAS = ['dashboard', 'plans', 'wallet', 'settings', 'otp', 'reports', 'hr.sales_activity', 'billing'];

    /** Added after the first catalogue: billing, support tickets (a live route needed a key that did not exist). */
    private const EXTRA = [
        ['key' => 'billing.view',           'label' => 'View Billing & Wallet',     'group' => 'Billing',         'type' => 'viewer', 'sort_order' => 900],
        ['key' => 'billing.manage',         'label' => 'Manage Billing & Wallet',   'group' => 'Billing',         'type' => 'manage', 'sort_order' => 901],
        ['key' => 'support_tickets.view',   'label' => 'View Support Tickets',      'group' => 'Support Tickets', 'type' => 'viewer', 'sort_order' => 910],
        ['key' => 'support_tickets.manage', 'label' => 'Manage Support Tickets (create, reply)', 'group' => 'Support Tickets', 'type' => 'manage', 'sort_order' => 911],
    ];

    /**
     * The full catalogue: the listed permissions + one "Delete …" permission for every "Manage …" one. So each area has View · Manage (create, edit) ·
     * Delete — a role can create and edit without being able to delete.
     * @return array<int, array<string, mixed>>
     */
    public static function catalogue(): array
    {
        $all = array_merge(self::PERMISSIONS, self::EXTRA);
        $have = array_column($all, 'key');
        foreach ($all as $p) {
            if ($p['type'] !== 'manage' || !str_ends_with($p['key'], '.manage')) { continue; }
            $area = substr($p['key'], 0, -7);
            if (in_array($area, self::NO_DELETE_AREAS, true) || in_array($area . '.delete', $have, true)) { continue; }
            $label = trim(preg_replace('/\s*\(.*?\)\s*/', ' ', preg_replace('/^Manage\s+/i', '', $p['label'])));
            $all[] = ['key' => $area . '.delete', 'label' => 'Delete ' . $label, 'group' => $p['group'], 'type' => 'delete', 'sort_order' => $p['sort_order']];
        }
        return $all;
    }

    // ── Role permission definitions ───────────────────────────────────────────
    public function rolePermissions(array $allKeys): array
    {
        // every system role keeps the "open to everyone" pages — they are narrowed per role / person afterwards, never switched off by default
        $pages = array_values(array_filter($allKeys, fn ($k) => str_starts_with($k, 'pages.')));

        $out = [];
        foreach ($this->baseRolePermissions($allKeys) as $role => $keys) {
            // a role that manages an area also deletes in it — except the sales-agent style ones, which get Delete only when someone ticks it
            $del = in_array($role, ['counsellor', 'viewer'], true) ? [] : array_values(array_filter(array_map(
                fn ($k) => str_ends_with($k, '.manage') && in_array(substr($k, 0, -7) . '.delete', $allKeys, true) ? substr($k, 0, -7) . '.delete' : null, $keys)));
            $out[$role] = array_values(array_unique(array_merge($keys, $pages, $del)));
        }
        return $out;
    }

    private function baseRolePermissions(array $allKeys): array
    {
        $allViewer = array_values(array_filter($allKeys, fn($k) => str_ends_with($k, '.view')));

        return [
            // superadmin / owner get the entire catalogue — not just the
            // .view/.manage subset (which drops e.g. hr.attendance.view_all).
            'superadmin' => $allKeys,
            'owner'      => $allKeys,

            'admin' => array_values(array_filter(
                $allKeys,
                fn($k) => !in_array($k, ['plans.manage', 'roles.manage'])
            )),

            'team_lead' => [
                // viewer for all
                ...$allViewer,
                // manage for core sections
                'contacts.manage', 'labels.manage', 'campaigns.manage', 'tasks.manage',
                'flow_builder.manage', 'inbox.manage', 'leads.manage',
                'surveys.manage', 'templates.manage',
                'wa_chat.sessions.manage', 'wa_chat.chats.manage',
                'team_chat.groups', 'team_chat.moderate', 'team_chat.delete',
                'wa_chat.message_sender.manage',
                'wa_agent.automations.manage', 'wa_agent.leads.manage',
                'staff.manage', 'devices.manage',
                'instagram.manage', 'catalog.manage', 'integrations.manage', 'lead_assignment.manage',
                'leads.verify', 'leads.recall', 'hr.sales_activity.view', 'hr.sales_activity.manage',
                'calendar.view_all', 'calendar.manage_all',
                'widget_chat.handle', 'widget_chat.review',
                // "view_all" scoping doesn't end in ".view" so it isn't in $allViewer —
                // a team lead should see everyone's leads/sessions/inbox/IG accounts, not
                // just the ones they've been individually granted account access to.
                'leads.view_all', 'wa_chat.sessions.view_all', 'inbox.view_all', 'instagram.view_all', 'meta_ads.view_all',
            ],

            'counsellor' => [
                'dashboard.view', 'contacts.view', 'contacts.manage', 'tasks.view', 'tasks.manage',
                'team_chat.view', 'team_chat.groups',
                'leads.view', 'leads.manage',
                'inbox.view', 'inbox.manage',
                'wa_chat.chats.view', 'wa_chat.chats.manage',
                'wa_chat.message_sender.view', 'wa_chat.message_sender.manage',
                'message_logs.view', 'templates.view',
                'wa_agent.leads.view', 'widget_chat.handle',
            ],

            'viewer' => [
                ...$allViewer,
                // Read-only-into-everything shouldn't be narrowed by account scoping either.
                'leads.view_all', 'wa_chat.sessions.view_all', 'inbox.view_all', 'instagram.view_all', 'meta_ads.view_all',
            ],
        ];
    }

    public function run(): void
    {
        DB::transaction(function () {

            // 1. Upsert all permissions (idempotent)
            foreach (self::catalogue() as $perm) {
                Permission::updateOrCreate(['key' => $perm['key']], $perm);
            }
            $this->command->info('✅ ' . count(self::catalogue()) . ' permissions seeded.');

            // Build lookup map: key → Permission record
            $permMap = Permission::pluck('id', 'key');
            $allKeys = $permMap->keys()->toArray();

            $roleDefs = $this->rolePermissions($allKeys);

            // 2. Update each system role's JSON permissions AND role_permissions pivot
            foreach ($roleDefs as $roleName => $permKeys) {
                $role = Role::whereNull('company_id')->where('name', $roleName)->first();
                if (!$role) {
                    $this->command->warn("Role [{$roleName}] not found — skipping.");
                    continue;
                }

                // Remove duplicate keys and filter to only keys that exist in DB
                $validKeys  = array_unique(array_values(array_filter($permKeys, fn($k) => $permMap->has($k))));
                $permIds    = array_values($permMap->only($validKeys)->toArray());

                // Sync pivot table
                $role->permissionRelations()->sync($permIds);

                // Update JSON column (merge with existing old-style keys for backward compat)
                $existingKeys = $role->permissions ?? [];
                $merged = array_unique(array_values(array_merge($existingKeys, $validKeys)));
                $role->update(['permissions' => $merged]);

                // Refresh the descriptive columns on every run.
                $role->update([
                        'description' => match($roleName) {
                            'superadmin' => 'Full platform access — cannot be modified',
                            'owner'      => 'Full company access — cannot be modified',
                            'admin'      => 'Full access except billing and role management',
                            'team_lead'  => 'Can view everything, manage core sections',
                            'counsellor' => 'Manages assigned leads and customer chats',
                            'viewer'     => 'Read-only access to all sections',
                            default      => null,
                        },
                        'color' => match($roleName) {
                            'superadmin' => '#dc2626',
                            'owner'      => '#7c3aed',
                            'admin'      => '#6366f1',
                            'team_lead'  => '#3b82f6',
                            'counsellor' => '#10b981',
                            'viewer'     => '#6b7280',
                            default      => '#6366f1',
                        },
                        'sort_order' => match($roleName) {
                            'superadmin' => 0,
                            'owner'      => 1,
                            'admin'      => 2,
                            'team_lead'  => 3,
                            'counsellor' => 4,
                            'viewer'     => 5,
                            default      => 99,
                        },
                ]);

                $count = count($validKeys);
                $this->command->info("  └─ {$roleName}: {$count} permissions synced.");
            }

            $this->command->info('✅ Role permissions seeded successfully.');
        });
    }
}
