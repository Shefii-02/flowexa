import { SectionHeader, NestedAccordion } from './primitives'
import { QLink } from './SalesShortMenu'
import { CommonTabs } from './CommonTabs'
import { usePermissionAny } from '@/store'

// ── HR team menu ──────────────────────────────────────────────────────────────
// Organised by HR work — People, Attendance, Leave, Payroll, Settings — with the person's own attendance / leave / payroll tucked into a
// collapsed "My self-service". Sales pages (targets, sales activity, incentives, installment rules) and marketing tools stay out.
export function HrNav() {
  const canExpenses = usePermissionAny(['accounts.manage', 'hr.manage'])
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
      <NestedAccordion id="h-att" icon="🕒" label="Attendance" basePaths={['/hr/admin/attendance', '/hr/admin/staff-availability', '/hr/admin/day-reports']}>
        <QLink to="/hr/admin/staff-availability" icon="🟢" label="Today (live board)" />
        <QLink to="/hr/admin/attendance" icon="🗓️" label="Daily log" />
        <QLink to="/hr/admin/attendance-register" icon="📋" label="Monthly register" />
        <QLink to="/hr/admin/attendance-approvals" icon="✅" label="Approvals" />
        <QLink to="/hr/admin/day-reports" icon="📝" label="Day reports" />
      </NestedAccordion>
      <NestedAccordion id="h-leave" icon="🌴" label="Leave" basePaths={['/hr/admin/leave', '/hr/leave-calendar', '/hr/leave-balances', '/hr/holidays']}>
        <QLink to="/hr/admin/leave" icon="📨" label="Requests" />
        <QLink to="/hr/leave-calendar" icon="🗓️" label="Leave calendar" />
        <QLink to="/hr/leave-balances" icon="⚖️" label="Balances" />
        <QLink to="/hr/holidays" icon="🎉" label="Holidays" />
      </NestedAccordion>

      <SectionHeader label="Payroll" />
      <NestedAccordion id="h-pay" icon="💰" label="Payroll" basePaths={['/hr/admin/payroll', '/hr/expense-claims', '/hr/loans', '/hr/statutory']}>
        <QLink to="/hr/admin/payroll" icon="💰" label="Payroll runs & payslips" />
        {canExpenses && <QLink to="/hr/expense-claims?scope=all" icon="🧾" label="Expense approvals" />}
        <QLink to="/hr/loans" icon="🏦" label="Loans & advances" />
        <QLink to="/hr/statutory" icon="📑" label="PF / ESI / PT report" />
      </NestedAccordion>
      <SectionHeader label="Performance" />
      <QLink top to="/hr/goals" icon="📈" label="Goals & reviews" />

      <SectionHeader label="Settings" />
      <NestedAccordion id="h-set" icon="⚙️" label="HR settings" basePaths={['/hr/admin/break-types', '/hr/admin/leave-types', '/hr/admin/office']}>
        <QLink to="/hr/admin/office" icon="🏢" label="Office, shifts & geofence" />
        <QLink to="/hr/admin/leave-types" icon="🏷️" label="Leave types" />
        <QLink to="/hr/admin/break-types" icon="☕" label="Break types" />
      </NestedAccordion>

      <CommonTabs prefix="h" integrations={false} />

      <SectionHeader label="My self-service" />
      <NestedAccordion id="h-self" icon="🙋" label="My self-service" basePaths={['/hr/attendance', '/hr/payroll', '/hr/expense-claims']}>
        <QLink to="/hr/attendance" icon="🕒" label="My attendance" />
        <QLink to="/hr/attendance?tab=leave" icon="🌴" label="My leave" />
        <QLink to="/hr/payroll" icon="💰" label="My payroll" />
        <QLink to="/hr/expense-claims" icon="🧾" label="My expenses" />
      </NestedAccordion>
    </>
  )
}
