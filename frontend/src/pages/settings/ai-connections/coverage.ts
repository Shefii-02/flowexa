/** How the guide groups its sections, what the AI connector cannot do yet, and the limits worth knowing. Plain words, for the people using it. */

export const GUIDE_GROUPS: { title: string; icon: string; ids: string[] }[] = [
  { title: 'Quick start', icon: '🚀', ids: ['start', 'leads', 'crm', 'tasks', 'campaigns', 'hr', 'meta'] },
  { title: 'WhatsApp Chat', icon: '💬', ids: ['wa-numbers', 'wa-messages', 'wa-groups', 'wa-api', 'wa-insights', 'wa-export'] },
  { title: 'WhatsApp Cloud', icon: '☁️', ids: ['wa-cloud'] },
  { title: 'Instagram, Messenger & Website', icon: '📸', ids: ['instagram', 'messenger', 'website-widget'] },
  { title: 'Ads & AI', icon: '📣', ids: ['meta-ads', 'ai-agent'] },
  { title: 'CRM, Leads & Tasks', icon: '🎯', ids: ['crm-manage', 'leads-manage', 'tasks-manage', 'sales-performance'] },
  { title: 'People & HR', icon: '👥', ids: ['hr-manage', 'staff-roles'] },
  { title: 'Personal tools', icon: '✅', ids: ['todo-chat-notes-links'] },
]

/** What you can ask Claude to manage today, one line per sidebar area. */
export const COVERED: { area: string; what: string }[] = [
  { area: 'WA Chat', what: 'numbers and status, QR and reconnect, chats and messages, media sending, groups (read, invite link, description), API service, analytics, audit log, data export' },
  { area: 'WA Cloud', what: 'dashboard, inbox conversations, message logs, audit log, phone numbers, templates and their media, campaigns, survey forms, agent automations, reply routes, API service and tokens, inbox analytics' },
  { area: 'Instagram and Messenger', what: 'accounts or pages, AutoDM, rules, flows, inbox, leads, comments (Instagram), insights, activity' },
  { area: 'Website Widget', what: 'widgets, live chats, leads, chat analytics and review' },
  { area: 'Meta Ads', what: 'ad accounts, campaigns, ad sets, ads, audiences, creatives, lead ads, insights, AI planner' },
  { area: 'AI Agent and Flow Builders', what: 'knowledge base, catalog, pipelines, playbook, live conversations, logs, settings, tester, lead intelligence, flows and their steps' },
  { area: 'CRM, Leads, Tasks', what: 'contacts, labels, deals, segments, blacklist, leads and everything around them, tasks, follow-ups, calendar' },
  { area: 'Sales performance', what: 'targets, activity, sales, incentives, installment rules' },
  { area: 'HR', what: 'attendance admin, leave, day reports, expense claims, payroll, loans, goals, checklists, shifts, office details, staff setup and availability' },
  { area: 'Personal tools', what: 'to-do list, team chat, sticky notes, short links' },
  { area: 'Staff and Media', what: 'staff, roles, staff access, designations, document types, media library and folders' },
]

/** Not available through the AI connector yet. Do these in the portal. */
export const NOT_COVERED: { area: string; items: string[] }[] = [
  { area: 'Accounts (the whole module)', items: ['Sales, quotations, invoices, vouchers, customers, suppliers, purchase orders, bills, expenses, payments and cheques', 'Chart of accounts, items, fixed assets, adjusting entries, petty cash, GST, budgets, reports, year-end, opening balances', 'Accounts payroll, bank import, recurring entries, approvals, reminders, exports to Excel and Tally'] },
  { area: 'WA Chat', items: ['Create Campaign, Campaign History and the message sender', 'Templates, Webhook Logs, the WA Chat dashboard and Settings', 'Creating, deleting or logging out a WhatsApp number', 'Creating a group, adding or removing members, renaming a group', 'Applying or creating WhatsApp labels, archiving or pinning a chat', 'Exporting broadcast lists'] },
  { area: 'Instagram and Messenger', items: ['Connecting a new Instagram account or Facebook Page for the first time (needs your Meta login in the portal)', 'Facebook Page comments'] },
  { area: 'Website Widget', items: ['Uploading the launcher image'] },
  { area: 'Meta Ads', items: ['Uploading images and videos to the ads media library'] },
  { area: 'AI Agent', items: ['Uploading knowledge base files and bulk catalog import or export', 'Playbook templates (set by the platform administrator)'] },
  { area: 'Settings and billing', items: ['Company profile, display and branding, working hours, linked devices, push, mobile app, data cleanup', 'Integrations (Google Sheets, Drive, Calendar, Email)', 'Plans and Billing, wallet top-ups, support tickets, the setup guide', 'Security: audit log, login activity, security policy, departments and branches, data export'] },
  { area: 'HR', items: ['Clocking in or out and starting or ending a break (the portal checks location and selfie, so the person does it in the portal or app)', 'Attendance import, payslip and report file downloads, uploading HR documents'] },
  { area: 'Staff', items: ['Logging in as another staff member, setting or resetting passwords, staff avatars and the staff import file'] },
  { area: 'Files in general', items: ['Uploading files from your computer, and CSV or Excel import and export (contacts, leads, blacklist, catalog, attendance, survey responses). The exceptions: WhatsApp media and WA Cloud template or inbox media sent from a public https link, and the finished WA Chat data export link.'] },
]

/** Limits and rules worth knowing before relying on it. */
export const LIMITS: string[] = [
  'Claude can only do what your own Teamzo role allows, in features your plan includes. The portal checks every request again, so a refusal there is a refusal here.',
  'Each connection has four permissions: Read, Make changes, Send and Delete. A connection only does what you ticked. Delete is off by default, and each delete feature is also off for your company until an admin switches it on under Features & controls.',
  'Anything that messages a customer or colleague, starts ad spend, or runs an AI pipeline needs the Send permission. It can also cost wallet credits or AI credits (campaign launches, API test sends, AI tester and analysis).',
  'Connections made before the Delete permission existed do not have it. Reconnect the app and tick Delete to add it.',
  'You cannot change your own account, role or access through the connector, and passwords can never be set through it. Use the portal or ask another administrator.',
  'API tokens, signing secrets, passwords and similar keys are never shown, and a value you type for one of those fields is refused.',
  'When something needed is missing, Claude asks you instead of guessing, and offers up to 20 of your own records to pick from. For records that need exact fields, it learns the fields from the portal\'s own messages, so the first try may come back with a question.',
  'Lists show at most 50 items at a time. Ask for a narrower filter (date, status, staff, search) or a page number to see more.',
  'Only one WA Chat data export runs at a time per company. Looking up the real number behind hidden chats covers up to 2,000 hidden chats per number per export. WhatsApp labels exist only on WhatsApp Business accounts.',
  'Files can only be added from a public https link (up to 16 MB) and only where the guide says so, for example WhatsApp media, WA Cloud inbox attachments and template header, footer, button and carousel media. Claude cannot read files from your computer.',
  'Some WhatsApp actions depend on what your WhatsApp gateway supports. If it does not, Claude tells you instead of failing silently.',
  'Bulk actions (assign, reassign, delete, release payroll, change many records) run immediately. Claude is told to confirm with you first, but you stay in charge: check the numbers it reads back.',
  'Every call is written to the Activity log, kept for 180 days. Your company IP allow-list does not apply to AI apps, so the company switch and the permissions are your controls.',
  'Calls are rate limited per connection. If Claude says it is going too fast, wait a minute and ask again.',
]
