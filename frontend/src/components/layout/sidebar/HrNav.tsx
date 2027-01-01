import { useEffect, useState } from 'react'
import { SectionHeader, NestedAccordion } from './primitives'
import { QLink } from './SalesShortMenu'
import { CommonTabs } from './CommonTabs'
import { usePermissionAny } from '@/store'
import { api } from '@/api/client'

// ── HR team menu ──────────────────────────────────────────────────────────────
// Organised by HR work — People, Attendance, Leave, Payroll, Approvals, Performance, Settings — then the person's own self-service and the shared
// work tools (chat, tasks, calendar, notes). Sales pages (targets, sales activity, incentives, installment rules) and marketing tools stay out.
export function HrNav() {
  const canExpenses = usePermissionAny(['accounts.manage', 'hr.manage'])
  const [needs, setNeeds] = useState<{ leave_pending: number; corrections: number; overtime: number; missed_clock_outs: number; expenses: number } | null>(null)
  useEffect(() => { api.get('/hr/overview', { params: { range: 'today' } }).then(r => setNeeds(r.data?.needs ?? null)).catch(() => {}) }, [])
  const approvals = needs ? needs.corrections + needs.overtime + needs.missed_clock_outs : 0

  return (
    <>
      <QLink top to="/dashboard" icon="🏠" label="HR Home" />

      <SectionHeader label="People" />
      <NestedAccordion id="h-people" icon="👥" label="People" basePaths={['/hr/admin/staff-setup', '/staff', '/hr/onboarding', '/hr/exits', '/hr/employees']}>
        <QLink to="/staff/index" icon="👥" label="Employee directory" />
        <QLink to="/hr/admin/staff-setup" icon="⚙️" label="Staff setup" />
        <QLink to="/hr/onboarding" icon="🚀" label="Onboarding" />
        <QLink to="/hr/exits" icon="👋" label="Exits" />
      </NestedAccordion>

      <SectionHeader label="Attendance & leave" />
      <NestedAccordion id="h-att" icon="🕒" label="Attendance" basePaths={['/hr/today', '/hr/admin/attendance', '/hr/admin/day-reports']}>
        <QLink to="/hr/today" icon="🟢" label="Today (who's in)" />
        <QLink to="/hr/admin/attendance" icon="🗓️" label="Daily log" />
        <QLink to="/hr/admin/attendance-register" icon="📋" label="Monthly register" />
        <QLink to="/hr/admin/day-reports" icon="📝" label="Day reports" />
      </NestedAccordion>
      <NestedAccordion id="h-leave" icon="🌴" label="Leave" basePaths={['/hr/leave-calendar', '/hr/leave-balances', '/hr/holidays']}>
        <QLink to="/hr/leave-calendar" icon="🗓️" label="Leave calendar" />
        <QLink to="/hr/leave-balances" icon="⚖️" label="Balances" />
        <QLink to="/hr/holidays" icon="🎉" label="Holidays" />
      </NestedAccordion>

      <SectionHeader label="Payroll" />
      <NestedAccordion id="h-pay" icon="💰" label="Payroll" basePaths={['/hr/admin/payroll', '/hr/loans', '/hr/statutory']}>
        <QLink to="/hr/admin/payroll" icon="💰" label="Payroll runs & payslips" />
        <QLink to="/hr/loans" icon="🏦" label="Loans & advances" />
        <QLink to="/hr/statutory" icon="📑" label="PF / ESI / PT report" />
      </NestedAccordion>

      <SectionHeader label="Approvals" />
      <NestedAccordion id="h-appr" icon="✅" label="Approvals" basePaths={['/hr/admin/leave', '/hr/admin/wfh', '/hr/admin/attendance-approvals', '/hr/expense-claims']}>
        <QLink to="/hr/admin/leave?status=pending" icon="📨" label="Leave requests" badge={needs?.leave_pending} badgeTone="amber" />
        <QLink to="/hr/admin/wfh" icon="🏠" label="Work from home" />
        <QLink to="/hr/admin/attendance-approvals" icon="🛠️" label="Corrections, overtime & missed clock-outs" badge={approvals} badgeTone="amber" />
        {canExpenses && <QLink to="/hr/expense-claims?scope=all" icon="🧾" label="Expense approvals" badge={needs?.expenses} badgeTone="amber" />}
      </NestedAccordion>

      <SectionHeader label="Reports" />
      <NestedAccordion id="h-reports" icon="📑" label="Reports" basePaths={['/hr/reports']}>
        <QLink to="/hr/reports?report=attendance-summary" icon="🕒" label="Attendance summary" />
        <QLink to="/hr/reports?report=daily-attendance" icon="📆" label="Day-by-day attendance" />
        <QLink to="/hr/reports?report=late-arrivals" icon="⏰" label="Late arrivals" />
        <QLink to="/hr/reports?report=absenteeism" icon="🚫" label="Absenteeism" />
        <QLink to="/hr/reports?report=overtime" icon="⏱️" label="Overtime" />
        <QLink to="/hr/reports?report=breaks" icon="☕" label="Breaks" />
        <QLink to="/hr/reports?report=leave-summary" icon="🌴" label="Leave taken" />
        <QLink to="/hr/reports?report=payroll-summary" icon="💰" label="Payroll by month" />
        <QLink to="/dashboard" icon="👤" label="Staff-wise HR (charts)" />
      </NestedAccordion>

      <SectionHeader label="Performance" />
      <QLink top to="/hr/goals" icon="📈" label="Goals & reviews" />

      <SectionHeader label="Settings" />
      <NestedAccordion id="h-set" icon="⚙️" label="HR settings" basePaths={['/hr/admin/break-types', '/hr/admin/leave-types', '/hr/admin/office']}>
        <QLink to="/hr/admin/office" icon="🏢" label="Office, shifts, geofence & payroll rules" />
        <QLink to="/hr/admin/leave-types" icon="🏷️" label="Leave types" />
        <QLink to="/hr/admin/break-types" icon="☕" label="Break types" />
      </NestedAccordion>

      <SectionHeader label="My self-service" />
      <NestedAccordion id="h-self" icon="🙋" label="My self-service" basePaths={['/hr/attendance', '/hr/payroll', '/hr/expense-claims']}>
        <QLink personal to="/hr/attendance" icon="🕒" label="My attendance" />
        <QLink personal to="/hr/attendance?tab=leave" icon="🌴" label="My leave" />
        <QLink to="/hr/payroll" icon="💰" label="My payroll" />
        <QLink to="/hr/expense-claims" icon="🧾" label="My expenses" />
      </NestedAccordion>

      <CommonTabs prefix="h" integrations={false} attendance={false} heading="Work" />
    </>
  )
}
