import { SectionHeader, NestedAccordion } from './primitives'
import { QLink } from './SalesShortMenu'
import { usePermission } from '@/store'
import { ACCOUNT_REPORT_GROUPS } from '@/pages/accounts/accountsNav'

// ── Accounts team menu ────────────────────────────────────────────────────────
// Grouped by an accountant's work: Sales, Purchases, Receipts & payments, Banking, Accounting (Vouchers and the Chart of accounts together), Payroll, Reports, Tax, Setup,
// then the person's own self-service. No short links, sticky notes, team chat, "Ask in portal" or wallet warning — those are in the full menu.
export function AccountsNav() {
  const canPayroll = usePermission('accounts.payroll')
  const canManage = usePermission('accounts.manage')
  return (
    <>
      <QLink top to="/dashboard" icon="🏠" label="Finance Home" />

      <SectionHeader label="Sales" />
      <NestedAccordion id="ac-sales" icon="💼" label="Sales" basePaths={['/accounts/sales', '/accounts/lead-sales', '/accounts/confirmations', '/accounts/payments/customer-advances', '/accounts/customers', '/accounts/recurring', '/accounts/reminders']}>
        <QLink to="/accounts/customers" icon="🧑‍💼" label="Customers" />
        <QLink to="/accounts/lead-sales" icon="🎓" label="Lead sales" />
        <QLink to="/accounts/confirmations" icon="✅" label="Admission confirmations" />
        <QLink to="/accounts/sales/quotations" icon="📝" label="Quotations" />
        <QLink to="/accounts/sales/invoices" icon="🧾" label="Invoices" />
        <QLink to="/accounts/sales/credit" icon="🏦" label="Customer credit & notes" />
        <QLink to="/accounts/payments/customer-advances" icon="💼" label="Customer advances" />
        <QLink to="/accounts/recurring" icon="🔁" label="Recurring invoices" />
        <QLink to="/accounts/reminders" icon="💬" label="Payment reminders" />
      </NestedAccordion>

      <SectionHeader label="Purchases" />
      <NestedAccordion id="ac-buy" icon="🛒" label="Purchases" basePaths={['/accounts/payments/supplier-advances', '/accounts/payments/payable-ageing', '/accounts/purchases', '/accounts/suppliers']}>
        <QLink to="/accounts/suppliers" icon="🏭" label="Suppliers" />
        <QLink to="/accounts/purchases/purchase-orders" icon="📋" label="Purchase orders" />
        <QLink to="/accounts/purchases/bills" icon="🛒" label="Bills" />
        <QLink to="/accounts/purchases/debit-notes" icon="↪️" label="Debit notes" />
        <QLink to="/accounts/purchases/expenses" icon="💸" label="Expenses" />
        <QLink to="/accounts/payments/supplier-advances" icon="🤝" label="Supplier advances" />
        <QLink to="/accounts/payments/payable-ageing" icon="⌛" label="Payable ageing" />
      </NestedAccordion>

      <SectionHeader label="Receipts & payments" />
      <NestedAccordion id="ac-pay" icon="💳" label="Receipts & payments" basePaths={['/accounts/payments/receivable', '/accounts/payments/payable', '/accounts/payments/report', '/accounts/petty-cash', '/accounts/cheques', '/accounts/approvals']}>
        <QLink to="/accounts/cheques" icon="🧾" label="Cheques / PDC" />
        <QLink to="/accounts/approvals" icon="✅" label="Approvals" />
        <QLink to="/accounts/payments/receivable" icon="📥" label="Receivable" />
        <QLink to="/accounts/payments/receivable-ageing" icon="⏳" label="Receivable ageing" />
        <QLink to="/accounts/payments/payable" icon="📤" label="Payable" />
        <QLink to="/accounts/payments/report" icon="📑" label="Payment report" />
        <QLink to="/accounts/petty-cash" icon="🪙" label="Petty cash" />
      </NestedAccordion>

      <SectionHeader label="Banking" />
      <QLink top to="/accounts/bank-import" icon="🏦" label="Bank import & reconciliation" />

      <SectionHeader label="Accounting" />
      <NestedAccordion id="ac-books" icon="📒" label="Accounting" basePaths={['/accounts/vouchers', '/accounts/adjusting', '/accounts/assets', '/accounts/budgets']}>
        <QLink to="/accounts/vouchers" icon="🧾" label="Vouchers" />
        <QLink to="/accounts/adjusting" icon="🔧" label="Adjusting entries" />
        <QLink to="/accounts/assets" icon="🏢" label="Fixed assets" />
        <QLink to="/accounts/budgets" icon="🎯" label="Budgets" />
      </NestedAccordion>

      {canPayroll && <>
        <SectionHeader label="Payroll" />
        <NestedAccordion id="ac-payroll" icon="👥" label="Payroll" basePaths={['/accounts/payroll']}>
          <QLink to="/accounts/payroll/runs" icon="🗓️" label="Monthly payroll" />
          <QLink to="/accounts/payroll/employees" icon="👤" label="Employees & settlement" />
        </NestedAccordion>
      </>}

      <SectionHeader label="Reports & tax" />
      <QLink top to="/accounts/reports" icon="📑" label="All reports" />
      {ACCOUNT_REPORT_GROUPS.map(g => (
        <NestedAccordion key={g.title} id={`ac-rep-${g.title.toLowerCase().replace(/[^a-z]+/g, '-')}`} icon="📊" label={g.title} basePaths={['/accounts/reports']}>
          {g.items.map(([k, label]) => <QLink key={k} to={`/accounts/reports?report=${k}`} icon="•" label={label} />)}
        </NestedAccordion>
      ))}
      <QLink top to="/accounts/gst" icon="🏛️" label="GST" />
      <QLink top to="/accounts/returns-calendar" icon="📅" label="Returns calendar" />
      <QLink top to="/accounts/export" icon="⬇️" label="Export to Excel / Tally" />

      <SectionHeader label="Setup" />
      <NestedAccordion id="ac-setup" icon="⚙️" label="Setup" basePaths={['/accounts/settings', '/accounts/ledgers', '/accounts/items', '/accounts/opening-balances', '/accounts/year-end']}>
        {canManage && <QLink to="/accounts/settings" icon="⚙️" label="Accounting settings" />}
        <QLink to="/accounts/ledgers" icon="📒" label="Chart of accounts & groups" />
        <QLink to="/accounts/items" icon="📦" label="Items" />
        {canManage && <QLink to="/accounts/opening-balances" icon="⚖️" label="Opening balances" />}
        {canManage && <QLink to="/accounts/year-end" icon="🔒" label="Financial year & year-end" />}
      </NestedAccordion>

      <SectionHeader label="My self-service" />
      <NestedAccordion id="ac-self" icon="🙋" label="My self-service" basePaths={['/hr/attendance', '/hr/payroll']}>
        <QLink personal to="/hr/attendance" icon="🕒" label="My attendance" />
        <QLink personal to="/hr/attendance?tab=leave" icon="🌴" label="My leave" />
        <QLink to="/hr/payroll" icon="💰" label="My payroll" />
      </NestedAccordion>
    </>
  )
}
