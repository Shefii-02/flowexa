// Sales: CRM, Leads, Tasks.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'
import { useLeadSidebarCounts } from '@/lib/useLeadSidebarCounts'
import { QLink } from './SalesShortMenu'

export default function SalesMenu() {
  const canVerifyLeads = usePermission('leads.verify')
  const canManageLeads = usePermission('leads.manage')
  const { counts } = useNotificationCounts(true)
  const lead = useLeadSidebarCounts()   // background, after first paint

  return (
    <>
        <GroupHeader label="Sales" modules={['crm', 'leads', 'tasks']} />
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
          badge={(lead.unassigned ?? 0) + (lead.new_assigned ?? 0) + (lead.followups_today ?? 0)}

        >
          <SubLink to="/crm/leads/dashboard" icon="📊" label="Dashboard" />
          {/* Shared by both views — the lead list itself */}
          <SubLink to="/crm/leads" icon="🎯" label="All Leads" end />
          <QLink to="/crm/leads?card=unassigned" icon="🙋" label="Unassigned" badge={lead.unassigned} badgeTone="amber" />
          <QLink to="/crm/leads?card=new_assigned" icon="🆕" label="New Assigned" badge={lead.new_assigned} />
          <QLink to="/crm/leads?card=fu_today_pending" icon="🔁" label="Today's Follow-ups" badge={lead.followups_today} badgeTone="red" />
          <SubLink to="/crm/leads/categories" icon="📂" label="Lead Categories" />

          <SubLink to="/crm/leads/by-staff" icon="👤" label="Leads by Staff" />
          <SubLink to="/crm/installments" icon="💸" label="Installments" />
          <SubLink to="/crm/leads/logs" icon="📜" label="Lead Logs" />
          {canVerifyLeads && <SubLink to="/crm/leads/verification" icon="✅" label="Verify Leads" />}
          {canManageLeads && <SubLink to="/crm/leads/held" icon="🛂" label="Lead Review (Held)" />}
          {canManageLeads && <SubLink to="/crm/leads/deleted" icon="🗑️" label="Deleted Leads" />}
          {canManageLeads && <SubLink to="/crm/leads/stages" icon="🧩" label="Lead Stages" />}
          {canManageLeads && <SubLink to="/crm/leads/api" icon="🔌" label="API Integration" />}
          {canManageLeads && <SubLink to="/crm/leads/priorities" icon="🚩" label="Lead Priorities" />}
          {canManageLeads && <SubLink to="/crm/leads/follow-up-cover" icon="🔄" label="Follow-up Cover" />}
          <SubLink to="/crm/leads/switch-requests" icon="🔁" label="Switch Requests" />
          <SubLink to="/crm/leads/reports" icon="🧮" label="Lead Reports" />
          <SubLink to="/crm/leads/sources" icon="🧭" label="Lead Sources" />

          {/* Basic — at-a-glance metrics */}
          {/* <NestedAccordion icon="🟢" label="Basic" basePaths={['/leads/summary']}>
    
        </NestedAccordion> */}

          <SubLink to="/crm/leads/summary" icon="📈" label="Leads Summary" />
          <SubLink to="/crm/leads/assignments" icon="🧭" label="Assignment Queues" />
          <SubLink to="/crm/leads/assignment-rules" icon="📋" label="Assignment Rules" />

          {/* Advanced — filtered reporting + assignment engine */}
          {/* <NestedAccordion
          icon="🔷"
          label="Advanced"
          basePaths={['/leads/report', '/leads/assignments', '/leads/assignment-rules', '/leads/staff-availability']}
        >
    
        </NestedAccordion> */}
        </NestedAccordion>
        {/* ── TASKS ── */}
        <NestedAccordion id="tasks" icon="📋" label="Tasks" basePaths={['/tasks']} badge={(counts.tasks_open ?? 0) + (counts.followups_due ?? 0)}>
          <SubLink to="/tasks/dashboard" icon="📊" label="Dashboard" />
          <SubLink to="/tasks" icon="📋" label="Tasks" end badge={counts.tasks_open} />
          <SubLink to="/tasks/followups" icon="🔁" label="Follow-ups" badge={counts.followups_due} />
          <SubLink to="/tasks/calendar" icon="📅" label="Calendar" />
        </NestedAccordion>
        {/* ── SALES PERFORMANCE (moved here from HR) ── */}
        <NestedAccordion id="sales-perf" icon="🎯" label="Sales performance" basePaths={['/hr/target', '/hr/sales-activity', '/hr/admin/sales', '/hr/admin/incentives', '/hr/admin/installment-rules']}>
          <SubLink to="/hr/target" icon="🎯" label="My Target" />
          <SubLink to="/hr/sales-activity" icon="📞" label="Sales Activity" />
          <SubLink to="/hr/admin/sales" icon="🧾" label="Sales" />
          <SubLink to="/hr/admin/incentives" icon="🎁" label="Incentives" />
          <SubLink to="/hr/admin/installment-rules" icon="📑" label="Installment Rules" />
        </NestedAccordion>
    </>
  )
}
