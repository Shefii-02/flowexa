// The Accounts pages, one entry each: drives the sidebar and each page's breadcrumb/title (the routes themselves are in App.tsx).
// `group` puts a page under a collapsible sidebar heading (Sales ▸ Quotations …); `path` is relative to /accounts.
export type AccountsNavItem = {
  path: string; icon: string; label: string; desc: string
  group?: string; groupIcon?: string
  needs?: 'payroll' | 'manage'
}

export const ACCOUNTS_NAV: AccountsNavItem[] = [
  { path: '', icon: '📊', label: 'Dashboard', desc: 'Income, expenses and GST at a glance.' },
  { path: 'sales/quotations', group: 'Sales', groupIcon: '💼',  icon: '📝', label: 'Quotations',       desc: 'Quotations you have sent and their status.' },
  { path: 'sales/invoices', group: 'Sales', groupIcon: '💼',  icon: '🧾', label: 'Invoices',         desc: 'Sales invoices.' },
  { path: 'sales/credit', group: 'Sales', groupIcon: '💼',  icon: '🏦', label: 'Customer credit',  desc: 'Credit notes and customer balances.' },
  { path: 'lead-sales', group: 'Sales', groupIcon: '💼',  icon: '🎓', label: 'Lead sales',               desc: 'What the sales team converted — per staff member: collected, still owed, overdue and confirmed.' },
  { path: 'confirmations', group: 'Sales', groupIcon: '💼',  icon: '✅', label: 'Admission confirmations',  desc: 'Converted leads waiting to be confirmed, with what the customer has paid so far.' },
  { path: 'customers', group: 'Sales', groupIcon: '💼', icon: '🧑‍💼', label: 'Customers', desc: 'Who owes you, what is overdue and their credit terms — plus customers paying in installments, with dues and follow-ups.' },
  { path: 'recurring', group: 'Sales', groupIcon: '💼', icon: '🔁', label: 'Recurring', desc: 'Invoices and bills created automatically on a schedule.' },
  { path: 'reminders', group: 'Sales', groupIcon: '💼', icon: '💬', label: 'Payment reminders', desc: 'Reminders for overdue customers — sent only after you approve.' },
  { path: 'suppliers', group: 'Purchases', groupIcon: '🛒', icon: '🏭', label: 'Suppliers', desc: 'Who you owe, what is overdue and their terms.' },
  { path: 'purchases/purchase-orders', group: 'Purchases', groupIcon: '🛒', icon: '📋', label: 'Purchase orders', desc: 'Orders to suppliers — receive one as a bill.' },
  { path: 'purchases/bills', group: 'Purchases', groupIcon: '🛒', icon: '🛒', label: 'Bills', desc: 'Purchase bills from suppliers.' },
  { path: 'purchases/debit-notes', group: 'Purchases', groupIcon: '🛒', icon: '↪️', label: 'Debit notes', desc: 'Purchase returns and supplier adjustments.' },
  { path: 'purchases/expenses', group: 'Purchases', groupIcon: '🛒', icon: '💸', label: 'Expenses', desc: 'Day-to-day expenses.' },
  { path: 'payments/receivable', group: 'Payments', groupIcon: '💳',  icon: '📥', label: 'Receivable',          desc: 'Invoices customers still owe you — and the installments customers pay on admissions: what is overdue, due today and coming up.' },
  { path: 'payments/receivable-ageing', group: 'Payments', groupIcon: '💳',  icon: '⏳', label: 'Receivable ageing',   desc: 'Customer dues by how overdue they are.' },
  { path: 'payments/payable', group: 'Payments', groupIcon: '💳',  icon: '📤', label: 'Payable',             desc: 'Bills you still owe suppliers.' },
  { path: 'payments/payable-ageing', group: 'Payments', groupIcon: '💳',  icon: '⌛', label: 'Payable ageing',      desc: 'Supplier dues by how overdue they are.' },
  { path: 'payments/customer-advances', group: 'Payments', groupIcon: '💳',  icon: '💼', label: 'Customer advances',   desc: 'Money received before an invoice exists.' },
  { path: 'payments/supplier-advances', group: 'Payments', groupIcon: '💳',  icon: '🤝', label: 'Supplier advances',   desc: 'Money paid before a bill arrived.' },
  { path: 'payments/report', group: 'Payments', groupIcon: '💳',  icon: '📑', label: 'Payment report',      desc: 'Receipts and payments over a period.' },
  { path: 'cheques', group: 'Payments', groupIcon: '💳', icon: '🧾', label: 'Cheques / PDC', desc: 'Cheques and post-dated cheques, received and issued.' },
  { path: 'petty-cash', group: 'Payments', groupIcon: '💳', icon: '🪙', label: 'Petty cash',        desc: 'Top-ups and small spends.' },
  { path: 'approvals', group: 'Payments', groupIcon: '💳', icon: '✅', label: 'Approvals', desc: 'Vouchers waiting for a second person to approve.' },
  { path: 'vouchers', group: 'Accounting', groupIcon: '📒', icon: '🧾', label: 'Vouchers', desc: 'Every sales, purchase, receipt, payment and journal entry.' },
  { path: 'adjusting', group: 'Accounting', groupIcon: '📒',  icon: '🔧', label: 'Adjusting entries', desc: 'Period-end adjustments and their reversals.' },
  { path: 'assets', group: 'Accounting', groupIcon: '📒',     icon: '🏢', label: 'Fixed assets',      desc: 'Assets, depreciation and disposals.' },
  { path: 'budgets', group: 'Accounting', groupIcon: '📒',  icon: '🎯', label: 'Budgets',   desc: 'Set monthly budgets and compare them with actuals.' },
  { path: 'bank-import', group: 'Accounting', groupIcon: '📒', icon: '🏦', label: 'Bank import', desc: 'Import a bank statement and match it to your books for reconciliation.' },
  { path: 'payroll/runs', group: 'Payroll', groupIcon: '👥',  icon: '🗓️', label: 'Monthly payroll',          desc: 'Open, review, post and pay a month’s salaries.', needs: 'payroll' },
  { path: 'payroll/employees', group: 'Payroll', groupIcon: '👥',  icon: '👤', label: 'Employees & settlement',   desc: 'Employee salary details and final settlements.', needs: 'payroll' },
  { path: 'reports', group: 'Reports & tax', groupIcon: '📑',  icon: '📑', label: 'Reports',   desc: 'Trial balance, profit & loss, balance sheet and more.' },
  { path: 'gst', group: 'Reports & tax', groupIcon: '📑',      icon: '🏛️', label: 'GST',       desc: 'GST summaries, returns and e-invoice checks.' },
  { path: 'returns-calendar', group: 'Reports & tax', groupIcon: '📑', icon: '📅', label: 'Returns calendar', desc: 'GST return due dates, what is filed and what is next.' },
  { path: 'export', group: 'Reports & tax', groupIcon: '📑', icon: '⬇️', label: 'Export to Excel / Tally', desc: 'Download vouchers for your accountant or Tally.' },
  { path: 'settings', group: 'Setup', groupIcon: '⚙️', icon: '⚙️', label: 'Settings',  desc: 'Accounting preferences and numbering.', needs: 'manage' },
  { path: 'ledgers', group: 'Setup', groupIcon: '⚙️',    icon: '📒', label: 'Chart of accounts & groups', desc: 'Your ledgers, and the account groups each one is assigned to.' },
  { path: 'items', group: 'Setup', groupIcon: '⚙️',      icon: '📦', label: 'Items',             desc: 'Products, services and stock.' },
  { path: 'opening-balances', group: 'Setup', groupIcon: '⚙️', icon: '⚖️', label: 'Opening balances', desc: 'Check that the opening balances tally — and fix any difference.', needs: 'manage' },
  { path: 'year-end', group: 'Setup', groupIcon: '⚙️', icon: '🔒', label: 'Year-end',  desc: 'Close or reopen a financial year.' },
]

/** The Accounts reports, grouped — the Reports page's own menu and the sidebar both read this one list ([report key, label]). */
export const ACCOUNT_REPORT_GROUPS: { title: string; items: [string, string][] }[] = [
  { title: 'Financial statements', items: [['profit-loss', 'Profit & Loss'], ['comparison', 'Year comparison'], ['balance-sheet', 'Balance Sheet'], ['cash-flow', 'Cash flow statement'], ['trial-balance', 'Trial Balance'], ['chart', 'Chart of accounts']] },
  { title: 'Customers & suppliers', items: [['receivables', 'Receivables'], ['ageing-receivable', 'Receivables ageing'], ['payables', 'Payables'], ['ageing-payable', 'Payables ageing']] },
  { title: 'Books & banking', items: [['day-book', 'Day Book'], ['ledger', 'Ledger Statement'], ['bank-reconciliation', 'Bank Reconciliation']] },
  { title: 'Tax', items: [['tds', 'TDS']] },
]
