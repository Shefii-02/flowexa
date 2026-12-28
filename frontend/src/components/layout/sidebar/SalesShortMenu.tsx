import { useState, useEffect } from 'react'
import { NavLink, useLocation } from 'react-router-dom'
import { useAppSelector, usePermission, usePermissionAny } from '@/store'
import { PAGE_PERMS } from '@/lib/pagePermissions'
import { cn } from '@/utils'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { SectionHeader, FlatLink, SubLink, NestedAccordion, Accordion, useEntitled } from './primitives'
import { useAccordion } from './accordionContext'
import { useSettingsTabs } from '@/lib/settingsTabs'

// ── Sales team menu ───────────────────────────────────────────────────────────
// Staff in the Sales section work from their assigned leads, so their menu is short and lead-first. Links may carry a
// query (?stage=new); they're active only when the page AND that query match.
// `needs` = an extra permission the link requires; `personal` = a page about the signed-in person themselves (profile, display, devices),
// open to everyone whatever their role grants.
export type BadgeTone = 'red' | 'indigo' | 'amber' | 'green' | 'sky' | 'purple' | 'rose'
export const BADGE_BG: Record<BadgeTone, string> = { red: 'bg-red-500', indigo: 'bg-indigo-500', amber: 'bg-amber-500', green: 'bg-green-600', sky: 'bg-sky-500', purple: 'bg-purple-500', rose: 'bg-rose-600' }
export function QLink({ to, icon, label, top, needs, personal, badge, badgeTone }: { to: string; icon: React.ReactNode; label: string; top?: boolean; needs?: string; personal?: boolean; badge?: number; badgeTone?: BadgeTone }) {
  const loc = useLocation()
  const [base, query = ''] = to.split('?')
  const allowed = usePermissionAny(personal ? undefined : PAGE_PERMS[base])
  const extra = usePermissionAny(needs ? [needs] : undefined)
  if (!useEntitled(base) || !allowed || !extra) return null
  const want = new URLSearchParams(query), have = new URLSearchParams(loc.search)
  const keys = ['stage', 'mine', 'transferred', 'tab', 'card', 'source']
  const active = loc.pathname === base && keys.every(k => (want.get(k) ?? '') === (have.get(k) ?? ''))
  return (
    <NavLink to={to} className={cn(
      'flex items-center gap-2 px-2 py-1.5 rounded-lg transition-colors',
      top ? 'text-sm gap-2.5' : 'text-[13px]',
      active ? 'bg-brand-100 text-brand-700 font-medium' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-800'
    )}>
      <span className={cn('leading-none text-center', top ? 'text-base w-5' : 'text-sm w-4')}>{icon}</span>
      <span className="flex-1">{label}</span>
      {!!badge && badge > 0 && <span className={cn('min-w-[18px] px-1.5 py-0.5 rounded-full text-[10px] font-semibold text-center text-white', BADGE_BG[badgeTone ?? 'indigo'])}>{badge > 99 ? '99+' : badge}</span>}
    </NavLink>
  )
}

/** Settings with one sub-link per tab the person can open inside Settings — the same list the Settings page shows (lib/settingsTabs.ts). */
export function SettingsLinks({ id }: { id: string }) {
  const tabs = useSettingsTabs()
  return (
    <NestedAccordion id={id} icon="⚙️" label="Settings" basePaths={['/settings/index']}>
      {tabs.map(t => <QLink key={t.id} to={`/settings/index?tab=${t.id}`} icon={t.icon} label={t.label} personal />)}
    </NestedAccordion>
  )
}

export function SalesNav() {
  const { counts } = useNotificationCounts(true)   // one shared poll for the whole sidebar
  return (
    <>
      <QLink top to="/dashboard" icon="🏠" label="Home" />

      <SectionHeader label="My work" />
      <QLink top to="/my-day" icon="✅" label="My Day" badge={counts.my_day} badgeTone={counts.my_day_overdue > 0 ? 'red' : 'indigo'} />            {/* overdue · today · tomorrow in one list */}
      <QLink top to="/crm/leads?mine=1" icon="🎯" label="My Leads" badge={counts.new_leads} badgeTone="amber" />          {/* New · Follow-up · Converted · Lost · Transferred are tabs inside the page */}
      <QLink top to="/crm/leads/transfers" icon="🔀" label="Transfer Leads" />   {/* only this staff member's own transferred leads (the server scopes the list) */}
      <QLink top personal to="/crm/leads/transfer-history" icon="🧾" label="Transfer History" />
      <QLink top personal to="/crm/leads/switch-leads" icon="🔁" label="Switch Leads" />   {/* only the requests this staff member made */}
      <QLink top personal to="/crm/leads/review" icon="🔎" label="To Review" badge={counts.held_mine} badgeTone="amber" />   {/* contacts handed to me to check: a lead or not? the badge counts what is waiting */}
      <QLink top to="/inbox" icon="📥" label="Inbox" />   {/* WhatsApp Chat · Cloud · Instagram · Messenger · Website — pick the channel on the page */}
      <QLink top to="/crm/contacts" icon="👥" label="Contacts" />
      <QLink top to="/tasks/calendar" icon="📅" label="Calendar" />
      <QLink top to="/tasks" icon="📋" label="Tasks" badge={counts.tasks_open} />
      <QLink top to="/crm/catalog" icon="📦" label="Catalog" />
      <QLink top to="/reviews" icon="⭐" label="Reviews" />   {/* customer reviews after enrolment: staff see their own, admins see everyone's */}

      {counts.team_day && <>
        {/* sales head / team leader (company admin by default): the team's tabs — each link still needs its own permission */}
        <SectionHeader label="My team" />
        <QLink top personal to="/crm/team-day" icon="📊" label="Team Day Overview" />
        {/* the company admin gets every team link with no permission to set up (personal = no page-permission check; the server still scopes the data); a leader / head sees the ones their role allows */}
        <QLink top personal={!!counts.team_admin} to="/crm/leads" icon="🧲" label="Team Leads" />
        <QLink top personal={!!counts.team_admin} to="/crm/leads/reports" icon="📈" label="Lead Reports" />
        <QLink top personal to="/hr/admin/day-reports" icon="📝" label="Day Reports" />
        <QLink top personal={!!counts.team_admin} to="/hr/admin/attendance-register" icon="📋" label="Attendance Register" />
      </>}

      <SectionHeader label="Performance & HR" />
      <NestedAccordion id="s-perf" icon="📈" label="My Performance" basePaths={['/hr/target', '/hr/sales-activity', '/hr/earnings', '/hr/day-report', '/hr/visits']}>
        <QLink to="/hr/target" icon="🏁" label="My Target" />
        <QLink to="/hr/sales-activity" icon="📞" label="Sales Activity" />
        <QLink to="/hr/earnings" icon="🎁" label="My Earnings" />
        <QLink to="/hr/day-report" icon="📝" label="Day Report" />
        <QLink to="/hr/visits" icon="📍" label="Field Visits" />
      </NestedAccordion>
      <NestedAccordion id="s-hr" icon="🕒" label="Attendance & Leave" basePaths={['/hr/attendance']}>
        <QLink personal to="/hr/attendance" icon="🕒" label="My Attendance" />
        <QLink personal to="/hr/attendance?tab=leave" icon="🌴" label="Leaves" />
      </NestedAccordion>
      <QLink top to="/hr/payroll" icon="💰" label="Payslips" />

      <SectionHeader label="Team & tools" />
      <QLink top to="/team-chat" icon="🗨️" label="Team Chat" badge={counts.team_chat_unread} badgeTone="red" />
      <NestedAccordion id="s-notes" icon="📝" label="Notes & To-dos" basePaths={['/sticky-notes', '/todo']}>
        <QLink to="/sticky-notes" icon="📝" label="Sticky Notes" badge={counts.sticky_notes} badgeTone="amber" />
        <QLink to="/todo" icon="☑️" label="To-do List" badge={counts.todo_open} />
      </NestedAccordion>
      <SettingsLinks id="s-settings" />
    </>
  )
}
