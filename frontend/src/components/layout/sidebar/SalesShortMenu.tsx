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
export function QLink({ to, icon, label, top, needs, personal }: { to: string; icon: string; label: string; top?: boolean; needs?: string; personal?: boolean }) {
  const loc = useLocation()
  const [base, query = ''] = to.split('?')
  const allowed = usePermissionAny(personal ? undefined : PAGE_PERMS[base])
  const extra = usePermissionAny(needs ? [needs] : undefined)
  if (!useEntitled(base) || !allowed || !extra) return null
  const want = new URLSearchParams(query), have = new URLSearchParams(loc.search)
  const keys = ['stage', 'mine', 'transferred', 'tab']
  const active = loc.pathname === base && keys.every(k => (want.get(k) ?? '') === (have.get(k) ?? ''))
  return (
    <NavLink to={to} className={cn(
      'flex items-center gap-2 px-2 py-1.5 rounded-lg transition-colors',
      top ? 'text-sm gap-2.5' : 'text-[13px]',
      active ? 'bg-brand-100 text-brand-700 font-medium' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-800'
    )}>
      <span className={cn('leading-none text-center', top ? 'text-base w-5' : 'text-sm w-4')}>{icon}</span>
      <span className="flex-1">{label}</span>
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
  return (
    <>
      <QLink top to="/dashboard" icon="📊" label="Dashboard" />
      <QLink top to="/crm/leads?mine=1" icon="🎯" label="My Leads" />

      <NestedAccordion id="s-chats" icon="💬" label="Chats" basePaths={['/website-widget', '/wa-chat/chats', '/wa-cloud/inbox', '/instagram/inbox', '/messenger/inbox']}>
        <QLink to="/website-widget/chats" icon="🌐" label="Widgets" />
        <QLink to="/wa-chat/chats" icon="💬" label="WA Chat" />
        <QLink to="/wa-cloud/inbox" icon="📥" label="WA Cloud" />
        <QLink to="/instagram/inbox" icon="📸" label="Instagram" />
        <QLink to="/messenger/inbox" icon="💭" label="Messenger" />
      </NestedAccordion>

      <NestedAccordion id="s-crm" icon="👥" label="CRM" basePaths={['/crm/contacts', '/crm/labels', '/crm/blacklist']}>
        <QLink to="/crm/contacts" icon="👥" label="Contacts" />
        <QLink to="/crm/labels" icon="🏷️" label="Labels" />
        <QLink to="/crm/blacklist" icon="🚫" label="Blacklist" />
      </NestedAccordion>

      <NestedAccordion id="s-tasks" icon="📋" label="Tasks" basePaths={['/tasks']}>
        <QLink to="/tasks" icon="📋" label="Tasks" />
        <QLink to="/tasks/followups" icon="🔁" label="Follow-ups" />
        <QLink to="/tasks/calendar" icon="📅" label="Calendar" />
      </NestedAccordion>

      <NestedAccordion id="s-leads" icon="🎯" label="Leads" basePaths={['/crm/leads']}>
        <QLink to="/crm/leads" icon="🎯" label="All Leads" needs="leads.view_all" />   {/* "My Leads" above is the same list for everyone else */}
        <QLink to="/crm/leads?stage=new" icon="🆕" label="New Leads" />
        <QLink to="/crm/leads?stage=follow_up" icon="🔁" label="Followup Leads" />
        <QLink to="/crm/leads?stage=enrolled" icon="🏆" label="Closed / Converted Leads" />
        <QLink to="/crm/leads?transferred=1" icon="🔀" label="Transfer Leads" />
        <QLink to="/crm/leads?stage=lost" icon="❌" label="Lost Leads" />
      </NestedAccordion>

      <QLink top to="/hr/attendance" icon="🕒" label="My Attendance" />
      <QLink top to="/hr/target" icon="🎯" label="My Target" />
      <QLink top to="/hr/sales-activity" icon="📞" label="Sales Activity" />
      <QLink top to="/hr/payroll" icon="💰" label="My Payroll" />
      <QLink top to="/hr/admin/incentives" icon="🎁" label="Incentives" />
      <QLink top to="/hr/attendance?tab=leave" icon="🌴" label="Leaves" />
      <QLink top to="/hr/admin/leave" icon="📨" label="Leave Requests" />

      <div className="pt-2 mt-2 border-t border-gray-100 space-y-0.5">
        <QLink top to="/team-chat" icon="💬" label="Team Chat" />
        <QLink top to="/sticky-notes" icon="📝" label="Sticky Notes" />
        <QLink top to="/todo" icon="✅" label="Todo List" />
      </div>

      <SettingsLinks id="s-settings" />
    </>
  )
}

/** Reads the user's sidebar preferences (accordion on/off, hidden sections) and shares them with the menu. */
