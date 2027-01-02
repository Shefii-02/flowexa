// Sales: CRM, Leads, Tasks.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'
import { useLeadSidebarCounts } from '@/lib/useLeadSidebarCounts'
import { QLink } from './SalesShortMenu'
import { NavLink, useLocation } from 'react-router-dom'
import { CountBadge, pathInGroup } from './primitives'
import { cn } from '@/utils'
import { REVIEW_PATHS } from '@/pages/leads/components/LeadReviewShell'

/** "Review & Approvals" — a single sidebar item that opens the first review page this person may use; active on any of the review pages. */
function ReviewLink({ canVerify, canManage, badge }: { canVerify: boolean; canManage: boolean; badge: number }) {
  const { pathname } = useLocation()
  const to = canVerify ? '/crm/leads/verification' : canManage ? '/crm/leads/held' : '/crm/leads/switch-requests'
  const active = REVIEW_PATHS.some((p) => pathInGroup(pathname, p))
  return (
    <NavLink to={to} className={cn('flex items-center gap-2 px-2 py-1.5 rounded-lg text-[13px] transition-colors', active ? 'bg-brand-100 text-brand-700 font-medium' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-800')}>
      <span className="text-sm leading-none w-4 text-center">✅</span><span className="flex-1">Review &amp; Approvals</span><CountBadge n={badge} />
    </NavLink>
  )
}

export default function SalesMenu() {
  const canVerifyLeads = usePermission('leads.verify')
  const canManageLeads = usePermission('leads.manage')
  const { counts } = useNotificationCounts(true)
  const hasLeads = useModule('leads')
  const lead = useLeadSidebarCounts(hasLeads)   // background, after first paint — not asked at all when the plan has no Leads (the server would answer 403)

  return (
    <>
      <GroupHeader label="Sales" modules={['crm', 'leads']} />
      {/* ── CRM ── */}
      <NestedAccordion
        id="crm"
        icon="🗂️"
        label="CRM"
        basePaths={['/crm/dashboard', '/crm/contacts', '/crm/labels', '/crm/blacklist', '/crm/deals', '/crm/segments']}

      >
        <SubLink to="/crm/dashboard" icon="📊" label="Dashboard" />
        {/* <NestedAccordion icon="🟢" label="Basic CRM" basePaths={['/contacts', '/labels', '/blacklist']}>
          <SubLink to="/crm/contacts" icon="👥" label="Contacts" />
          <SubLink to="/crm/labels" icon="🏷️" label="Labels" />
          <SubLink to="/crm/blacklist" icon="🚫" label="Blacklist" />
        </NestedAccordion> */}

        {/* <NestedAccordion icon="🔷" label="Advanced CRM" basePaths={['/crm', '/lead-categories']}> */}
        <SubLink to="/crm/contacts" icon="👥" label="Contacts" />
        <SubLink to="/crm/labels" icon="🏷️" label="Labels" />
        <SubLink to="/crm/deals" icon="💼" label="Deals Pipeline" />
        <SubLink to="/crm/segments" icon="🧩" label="Segments" />
        <SubLink to="/crm/blacklist" icon="🚫" label="Blacklist" />
        {/* </NestedAccordion> */}
      </NestedAccordion>




      {/* ── LEADS ── */}
      <NestedAccordion
        id="leads"
        icon="🎯"
        label="Leads"
        basePaths={['/crm/leads']}
        badge={(lead.unassigned ?? 0) + (lead.new_assigned ?? 0) + (lead.followups_today ?? 0) + (lead.followups_missed ?? 0) + (lead.new_pending ?? 0) + (lead.held ?? 0) + (lead.verify_pending ?? 0) + (lead.switch_requests ?? 0)}

      >
        <SubLink to="/crm/leads/dashboard" icon="📊" label="Dashboard" />
        {/* The lead list and its quick views — one group, badges per view */}
        <NestedAccordion id="lead-queues" icon="🎯" label="Leads List" basePaths={['=/crm/leads']}
          badge={(lead.unassigned ?? 0) + (lead.new_assigned ?? 0) + (lead.new_pending ?? 0) + (lead.followups_today ?? 0) + (lead.followups_missed ?? 0)}>
          <SubLink to="/crm/leads" icon="🎯" label="All Leads" end />
          <QLink to="/crm/leads?card=unassigned" icon="🙋" label="Unassigned" badge={lead.unassigned} badgeTone="amber" />
          <QLink to="/crm/leads?card=new_assigned" icon="🆕" label="New Assigned" badge={lead.new_assigned} badgeTone="indigo" />
          <QLink to="/crm/leads?card=new_pending" icon="🌱" label="Pending (New)" badge={lead.new_pending} badgeTone="sky" />
          <QLink to="/crm/leads?card=fu_today_pending" icon="🔁" label="Today's Follow-ups" badge={lead.followups_today} badgeTone="purple" />
          <QLink to="/crm/leads?card=fu_missed_pending" icon="⏰" label="Missed Follow-ups" badge={lead.followups_missed} badgeTone="red" />
        </NestedAccordion>

        {/* Every kind of transfer / switch in one group — company admin sees all of them, a staff member only their own */}
        <NestedAccordion id="lead-transfers" icon="🔀" label="Transfers & Switches" basePaths={['/crm/leads/transfers', '/crm/leads/transfer-history', '/crm/leads/switch-leads']} badge={lead.switch_requests}>
          <QLink to="/crm/leads/transfers/permanent" icon="🔀" label="Transfer for good" />
          <QLink to="/crm/leads/transfers/temporary" icon="🕒" label="Temporary assignments" />
          <QLink to="/crm/leads/transfers/assignment" icon="🧭" label="Assignment transfers" />
          <SubLink to="/crm/leads/switch-leads" icon="🔁" label="Switch Leads" badge={lead.switch_requests} />
          <QLink to="/crm/leads/transfers/reassign" icon="👤" label="Reassignments" />
          <SubLink to="/crm/leads/transfer-history" icon="🧾" label="Transfer History" />
        </NestedAccordion>

        <SubLink to="/crm/leads/by-staff" icon="👤" label="Leads by Staff" />
        <SubLink to="/crm/installments" icon="💸" label="Installments" />
        <SubLink to="/crm/leads/logs" icon="📜" label="Lead Logs" />
        {/* Checks and approvals — ONE item; its pages (verify, held, deleted, follow-up cover, switch requests) are a vertical list inside the page */}
        <ReviewLink canVerify={canVerifyLeads} canManage={canManageLeads}
          badge={(lead.verify_pending ?? 0) + (lead.held ?? 0) + (lead.switch_requests ?? 0)} />
        <SubLink to="/crm/leads/reports" icon="🧮" label="Lead Reports" />

        {/* Basic — at-a-glance metrics */}
        {/* <NestedAccordion icon="🟢" label="Basic" basePaths={['/leads/summary']}>
    
        </NestedAccordion> */}

        {/* <SubLink to="/crm/leads/summary" icon="📈" label="Leads Summary" />
        <SubLink to="/crm/leads/assignments" icon="🧭" label="Assignment Queues" /> */}
        <SubLink to="/crm/leads/settings" icon="⚙️" label="Leads Settings" />   {/* Stages · Priorities · Categories · Sources · Assignment rules · API live inside it as tabs */}

        {/* Advanced — filtered reporting + assignment engine */}
        {/* <NestedAccordion
          icon="🔷"
          label="Advanced"
          basePaths={['/leads/report', '/leads/assignments', '/leads/assignment-rules', '/leads/staff-availability']}
        >
    
        </NestedAccordion> */}
      </NestedAccordion>
      <FlatLink to="/crm/catalog" icon="📦" label="Catalog" section="catalog" />
      {/* ── SALES PERFORMANCE (moved here from HR) ── */}
      <NestedAccordion id="sales-perf" icon="🎯" label="Sales performance" basePaths={['/sales-tracker', '/hr/target', '/hr/sales-activity', '/hr/sales-day-reports', '/hr/admin/sales', '/hr/admin/incentives', '/hr/admin/installment-rules']}>
        <SubLink to="/sales-tracker" end icon="📊" label="Sales Tracker" />
        <SubLink to="/sales-tracker/transferred-leads" icon="🔀" label="Transferred Leads" />
        <SubLink to="/sales-tracker/settings" icon="⚙️" label="Tracker Settings" />
        <SubLink to="/hr/target" icon="🎯" label="My Target" />
        <SubLink to="/hr/sales-activity" icon="📞" label="Sales Activity" />
        <SubLink to="/hr/sales-day-reports" icon="📝" label="Sales Day Reports" />
        <SubLink to="/hr/admin/sales" icon="🧾" label="Sales" />
        <SubLink to="/hr/admin/incentives" icon="🎁" label="Incentives" />
        <SubLink to="/hr/admin/installment-rules" icon="📑" label="Installment Rules" />
      </NestedAccordion>
    </>
  )
}
