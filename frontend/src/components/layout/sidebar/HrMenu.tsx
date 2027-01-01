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
          <SubLink to="/hr/attendance" icon="🕒" label="My Attendance" />
          <SubLink to="/hr/leave-calendar" icon="🗓️" label="Leave Calendar" />
          <SubLink to="/hr/expense-claims" icon="🧾" label="Expense Claims" />
          <SubLink to="/hr/payroll" icon="💰" label="My Payroll" />

          <NestedAccordion icon="🛠️" label="HR Admin" basePaths={['/hr/admin', '/hr/dashboard', '/hr/expense-claims']}>
            <SubLink to="/hr/dashboard" icon="📊" label="Dashboard" />
            <NestedAccordion icon="🕒" label="Attendance" basePaths={['/hr/admin/attendance', '/hr/admin/attendance-approvals', '/hr/admin/attendance-register', '/hr/admin/day-reports', '/hr/admin/staff-availability']}>
              <SubLink to="/hr/admin/attendance" icon="🗓️" label="Daily log" />
              <SubLink to="/hr/admin/attendance-register" icon="📋" label="Attendance Register" />
              <SubLink to="/hr/admin/attendance-approvals" icon="✅" label="Attendance Approvals" />
              <SubLink to="/hr/admin/day-reports" icon="📝" label="Day Reports" />
              <SubLink to="/hr/admin/staff-availability" icon="🟢" label="Staff Availability" />
            </NestedAccordion>
            <NestedAccordion icon="🌴" label="Leave" basePaths={['/hr/admin/leave', '/hr/admin/wfh']}>
              <SubLink to="/hr/admin/leave" icon="🌴" label="Leave Requests" />
              <SubLink to="/hr/admin/wfh" icon="🏠" label="Work from home" />
            </NestedAccordion>
            <NestedAccordion icon="💰" label="Payroll & expenses" basePaths={['/hr/admin/payroll', '/hr/expense-claims']}>
              <SubLink to="/hr/admin/payroll" icon="💰" label="Payroll" />
              {(canAccManage || canHrManage) && <SubLink to="/hr/expense-claims?scope=all" icon="🧾" label="Expense Approvals" />}
            </NestedAccordion>
            <NestedAccordion icon="👥" label="People" basePaths={['/hr/admin/staff-setup']}>
              <SubLink to="/hr/admin/staff-setup" icon="⚙️" label="Staff Setup" />
            </NestedAccordion>
          </NestedAccordion>

          <NestedAccordion icon="📑" label="Reports" basePaths={['/hr/reports']}>
            <SubLink to="/hr/reports?report=attendance-summary" icon="🕒" label="Attendance summary" />
            <SubLink to="/hr/reports?report=daily-attendance" icon="📆" label="Day-by-day attendance" />
            <SubLink to="/hr/reports?report=late-arrivals" icon="⏰" label="Late arrivals" />
            <SubLink to="/hr/reports?report=absenteeism" icon="🚫" label="Absenteeism" />
            <SubLink to="/hr/reports?report=overtime" icon="⏱️" label="Overtime" />
            <SubLink to="/hr/reports?report=breaks" icon="☕" label="Breaks" />
            <SubLink to="/hr/reports?report=leave-summary" icon="🌴" label="Leave taken" />
            {canHrManage && <SubLink to="/hr/reports?report=payroll-summary" icon="💰" label="Payroll by month" />}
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
