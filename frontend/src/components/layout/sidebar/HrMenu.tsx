// HR: my attendance / leave / payroll, HR Admin and Configuration.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'

export default function HrMenu() {
  const canMonitorSales = usePermission('hr.sales_activity.view')
  const canAccManage = usePermission('accounts.manage')
  const canHrManage = usePermission('hr.manage')

  return (
    <>
        {/* ── HR ── */}
        <NestedAccordion id="hr" icon="👥" label="HR" basePaths={['/hr']}>
          <SubLink to="/hr/dashboard" icon="📊" label="Dashboard" />
          <SubLink to="/hr/attendance" icon="🕒" label="My Attendance" />
          <SubLink to="/hr/leave-calendar" icon="🗓️" label="Leave Calendar" />
          <SubLink to="/hr/expense-claims" icon="🧾" label="Expense Claims" />
          <SubLink to="/hr/target" icon="🎯" label="My Target" />
          <SubLink to="/hr/sales-activity" icon="📞" label={canMonitorSales ? 'Sales Activity' : 'My Sales Activity'} />
          <SubLink to="/hr/payroll" icon="💰" label="My Payroll" />

          <NestedAccordion icon="🛠️" label="HR Admin" basePaths={['/hr/admin', '/hr/expense-claims']}>
            <SubLink to="/hr/admin/attendance" icon="🗓️" label="Attendance" />
            <SubLink to="/hr/admin/attendance-approvals" icon="✅" label="Attendance Approvals" />
            <SubLink to="/hr/admin/attendance-register" icon="📋" label="Attendance Register" />
                <SubLink to="/hr/admin/day-reports" icon="📝" label="Day Reports" />
            <SubLink to="/hr/admin/payroll" icon="💰" label="Payroll" />
            <SubLink to="/hr/admin/sales" icon="🧾" label="Sales" />
            <SubLink to="/hr/admin/incentives" icon="🎁" label="Incentives" />
            {(canAccManage || canHrManage) && <SubLink to="/hr/expense-claims?scope=all" icon="🧾" label="Expense Approvals" />}
            <SubLink to="/hr/admin/leave" icon="🌴" label="Leave Requests" />
            <SubLink to="/hr/admin/staff-setup" icon="⚙️" label="Staff Setup" />
            <SubLink to="/hr/admin/staff-availability" icon="🟢" label="Staff Availability" />
            <SubLink to="/hr/admin/installment-rules" icon="📑" label="Installment Rules" />
          </NestedAccordion>

          <NestedAccordion icon="🔧" label="Configuration"
            basePaths={['/hr/admin/break-types', '/hr/admin/leave-types', '/hr/admin/office']}>
            <SubLink to="/hr/admin/break-types" icon="☕" label="Break Types" />
            <SubLink to="/hr/admin/leave-types" icon="🏷️" label="Leave Types" />
            <SubLink to="/hr/admin/office" icon="🏢" label="Office Details" />
          </NestedAccordion>
        </NestedAccordion>
    </>
  )
}
