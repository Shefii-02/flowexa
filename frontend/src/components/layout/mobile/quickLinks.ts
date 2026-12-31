// The links of the phone / tablet quick menu. Each one is shown only when the person's permissions and the company's plan allow its page — the same rules as the
// side menu (lib/pagePermissions for the permission, lib/modules for the service). `bar` ranks a link for the bottom bar (lower = earlier); the rest live in the sheet.
import { PAGE_PERMS } from '@/lib/pagePermissions'
import { anyModulesForPath, moduleForPath } from '@/lib/modules'
import { isSuperAdminRole } from '@/store'

export type QuickLink = { to: string; icon: string; label: string; group: string; tone: string; bar?: number }

export const GROUP_TONES: Record<string, string> = {
  Work: 'bg-indigo-100 text-indigo-700', Sales: 'bg-green-100 text-green-700', Messaging: 'bg-sky-100 text-sky-700', Marketing: 'bg-orange-100 text-orange-700',
  People: 'bg-purple-100 text-purple-700', Accounts: 'bg-emerald-100 text-emerald-700', Company: 'bg-slate-100 text-slate-700',
}

const L = (group: string, to: string, icon: string, label: string, bar?: number): QuickLink => ({ group, to, icon, label, tone: GROUP_TONES[group] ?? GROUP_TONES.Company, bar })

export const QUICK_LINKS: QuickLink[] = [
  L('Work', '/dashboard', '🏠', 'Home', 0),
  L('Work', '/my-day', '✅', 'My Day', 1),
  L('Work', '/tasks', '📋', 'Tasks', 4),
  L('Work', '/tasks/calendar', '📅', 'Calendar'),
  L('Work', '/todo', '☑️', 'To-do'),
  L('Work', '/sticky-notes', '📝', 'Notes'),
  L('Sales', '/crm/leads?mine=1', '🎯', 'My Leads', 2),
  L('Sales', '/crm/contacts', '👥', 'Contacts'),
  L('Sales', '/crm/deals', '💼', 'Deals'),
  L('Sales', '/crm/installments', '💸', 'Installments'),
  L('Sales', '/crm/catalog', '📦', 'Catalog'),
  L('Sales', '/reviews', '⭐', 'Reviews'),
  L('Messaging', '/inbox', '📥', 'Inbox', 3),
  L('Messaging', '/team-chat', '🗨️', 'Team Chat', 5),
  L('Messaging', '/wa-chat/chats', '💬', 'WA Chat'),
  L('Messaging', '/website-widget/chats', '🌐', 'Website chats'),
  L('Messaging', '/instagram/inbox', '📸', 'Instagram'),
  L('Marketing', '/wa-chat/message-sender', '📢', 'Campaigns'),
  L('Marketing', '/wa-chat/templates', '🧩', 'Templates'),
  L('Marketing', '/meta-ads/campaigns', '📣', 'Meta Ads'),
  L('Marketing', '/flow-builders', '🌿', 'Flows'),
  L('People', '/hr/attendance', '🕒', 'Attendance', 6),
  L('People', '/hr/attendance?tab=leave', '🌴', 'Leave'),
  L('People', '/hr/payroll', '💰', 'My Payroll'),
  L('Accounts', '/accounts', '🧾', 'Accounts', 7),
  L('Company', '/staff', '👤', 'Staff'),
  L('Company', '/services-pricing', '💎', 'Services'),
  L('Company', '/support', '🎧', 'Support'),
  L('Company', '/settings/index', '⚙️', 'Settings'),
]

/** Which groups of the quick menu each workspace shows (people with no workspace see all). Company Admin sees everything. */
export const WORKSPACE_LINK_GROUPS: Record<string, string[]> = {
  company_admin: ['Work', 'Sales', 'Messaging', 'Marketing', 'People', 'Accounts', 'Company'],
  administrators: ['Work', 'People', 'Company'],
  sales: ['Work', 'Sales', 'Messaging', 'Company'],
  marketing: ['Work', 'Marketing', 'Messaging', 'Company'],
  hr: ['Work', 'People', 'Company'],
  accounts: ['Work', 'Accounts', 'Company'],
  rnd: ['Work', 'Company'],
}

/** The bottom bar for each workspace — Home first, then the pages that team uses most, in order. Pages the person can't open are skipped and the next one fills in. */
export const WORKSPACE_BARS: Record<string, string[]> = {
  company_admin: ['/dashboard', '/crm/leads?mine=1', '/inbox', '/tasks', '/team-chat', '/accounts', '/hr/attendance'],
  administrators: ['/dashboard', '/staff', '/team-chat', '/tasks', '/settings/index'],
  sales: ['/dashboard', '/my-day', '/crm/leads?mine=1', '/inbox', '/tasks', '/team-chat'],
  marketing: ['/dashboard', '/wa-chat/message-sender', '/wa-chat/templates', '/inbox', '/wa-chat/chats', '/tasks'],
  hr: ['/dashboard', '/hr/attendance', '/hr/attendance?tab=leave', '/tasks', '/team-chat'],
  accounts: ['/dashboard', '/accounts', '/tasks', '/team-chat', '/todo'],
  rnd: ['/dashboard', '/tasks', '/todo', '/team-chat', '/sticky-notes'],
}

const base = (to: string) => to.split('?')[0]

/** The same two checks the side menu makes for one link: does the person hold a permission for the page, and is its service in the plan? */
export function canOpen(user: any, to: string): boolean {
  if (!user) return false
  const role = user.role?.name
  if (isSuperAdminRole(role)) return true
  const path = base(to)
  const perms = PAGE_PERMS[path]
  if (perms && perms.length) {
    const list: string[] = Array.isArray(user.permissions) && user.permissions.length ? user.permissions : (user.role?.permissions ?? [])
    if (!perms.some((p) => list.includes(p))) return false
  }
  const e = user.company?.entitlements
  if (!e || e.all) return true
  const any = anyModulesForPath(path)
  if (any) return any.some((m) => (e.modules ?? []).includes(m))
  const m = moduleForPath(path)
  return !m || (e.modules ?? []).includes(m)
}
