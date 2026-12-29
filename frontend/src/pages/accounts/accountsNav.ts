// The Accounts pages, one entry each: drives the sidebar and each page's breadcrumb/title (the routes themselves are in App.tsx).
// `group` puts a page under a collapsible sidebar heading (Sales ▸ Quotations …); `path` is relative to /accounts.
export type AccountsNavItem = {
  path: string; icon: string; label: string; desc: string
  group?: string; groupIcon?: string
  needs?: 'payroll' | 'manage'
}

export const ACCOUNTS_NAV: AccountsNavItem[] = [
  { path: '', icon: '📊', label: 'Dashboard', desc: 'Income, expenses and GST at a glance.' },

  { path: 'sales/quotations', group: 'Sales', groupIcon: '💼', icon: '📝', label: 'Quotations',       desc: 'Quotations you have sent and their status.' },
  { path: 'sales/invoices',   group: 'Sales', groupIcon: '💼', icon: '🧾', label: 'Invoices',         desc: 'Sales invoices.' },
  { path: 'sales/credit',     group: 'Sales', groupIcon: '💼', icon: '🏦', label: 'Customer credit',  desc: 'Credit notes and customer balances.' },

  { path: 'vouchers', icon: '🧾', label: 'Vouchers', desc: 'Every sales, purchase, receipt, payment and journal entry.' },

  { path: 'payments/receivable',         group: 'Payments', groupIcon: '💳', icon: '📥', label: 'Receivable',          desc: 'Invoices customers still owe you — and the installments customers pay on admissions: what is overdue, due today and coming up.' },
  { path: 'payments/receivable-ageing',  group: 'Payments', groupIcon: '💳', icon: '⏳', label: 'Receivable ageing',   desc: 'Customer dues by how overdue they are.' },
  { path: 'payments/payable',            group: 'Payments', groupIcon: '💳', icon: '📤', label: 'Payable',             desc: 'Bills you still owe suppliers.' },
  { path: 'payments/payable-ageing',     group: 'Payments', groupIcon: '💳', icon: '⌛', label: 'Payable ageing',      desc: 'Supplier dues by how overdue they are.' },
  { path: 'payments/customer-advances',  group: 'Payments', groupIcon: '💳', icon: '💼', label: 'Customer advances',   desc: 'Money received before an invoice exists.' },
  { path: 'payments/supplier-advances',  group: 'Payments', groupIcon: '💳', icon: '🤝', label: 'Supplier advances',   desc: 'Money paid before a bill arrived.' },
  { path: 'payments/report',             group: 'Payments', groupIcon: '💳', icon: '📑', label: 'Payment report',      desc: 'Receipts and payments over a period.' },

  { path: 'lead-sales',     group: 'Sales', groupIcon: '💼', icon: '🎓', label: 'Lead sales',               desc: 'What the sales team converted — per staff member: collected, still owed, overdue and confirmed.' },
  { path: 'confirmations',  group: 'Sales', groupIcon: '💼', icon: '✅', label: 'Admission confirmations',  desc: 'Converted leads waiting to be confirmed, with what the customer has paid so far.' },

  { path: 'customers', icon: '🧑‍💼', label: 'Customers', desc: 'Who owes you, what is overdue and their credit terms — plus customers paying in installments, with dues and follow-ups.' },
  { path: 'suppliers', icon: '🏭', label: 'Suppliers', desc: 'Who you owe, what is overdue and their terms.' },
  { path: 'purchases/purchase-orders', icon: '📋', label: 'Purchase orders', desc: 'Orders to suppliers — receive one as a bill.' },
  { path: 'purchases/bills', icon: '🛒', label: 'Bills', desc: 'Purchase bills from suppliers.' },
  { path: 'purchases/debit-notes', icon: '↪️', label: 'Debit notes', desc: 'Purchase returns and supplier adjustments.' },
  { path: 'purchases/expenses', icon: '💸', label: 'Expenses', desc: 'Day-to-day expenses.' },
  { path: 'cheques', icon: '🧾', label: 'Cheques / PDC', desc: 'Cheques and post-dated cheques, received and issued.' },
  { path: 'recurring', icon: '🔁', label: 'Recurring', desc: 'Invoices and bills created automatically on a schedule.' },
  { path: 'reminders', icon: '💬', label: 'Payment reminders', desc: 'Reminders for overdue customers — sent only after you approve.' },
  { path: 'approvals', icon: '✅', label: 'Approvals', desc: 'Vouchers waiting for a second person to approve.' },
  { path: 'returns-calendar', icon: '📅', label: 'Returns calendar', desc: 'GST return due dates, what is filed and what is next.' },
  { path: 'export', icon: '⬇️', label: 'Export to Excel / Tally', desc: 'Download vouchers for your accountant or Tally.' },
  { path: 'ledgers',    icon: '📒', label: 'Chart of accounts', desc: 'Your ledgers and account groups.' },
  { path: 'items',      icon: '📦', label: 'Items',             desc: 'Products, services and stock.' },
  { path: 'assets',     icon: '🏢', label: 'Fixed assets',      desc: 'Assets, depreciation and disposals.' },
  { path: 'adjusting',  icon: '🔧', label: 'Adjusting entries', desc: 'Period-end adjustments and their reversals.' },
  { path: 'petty-cash', icon: '🪙', label: 'Petty cash',        desc: 'Top-ups and small spends.' },

  { path: 'payroll/runs',      group: 'Payroll', groupIcon: '👥', icon: '🗓️', label: 'Monthly payroll',          desc: 'Open, review, post and pay a month’s salaries.', needs: 'payroll' },
  { path: 'payroll/employees', group: 'Payroll', groupIcon: '👥', icon: '👤', label: 'Employees & settlement',   desc: 'Employee salary details and final settlements.', needs: 'payroll' },

  { path: 'bank-import', icon: '🏦', label: 'Bank import', desc: 'Import a bank statement and match it to your books for reconciliation.' },
  { path: 'budgets',  icon: '🎯', label: 'Budgets',   desc: 'Set monthly budgets and compare them with actuals.' },
  { path: 'reports',  icon: '📑', label: 'Reports',   desc: 'Trial balance, profit & loss, balance sheet and more.' },
  { path: 'gst',      icon: '🏛️', label: 'GST',       desc: 'GST summaries, returns and e-invoice checks.' },
  { path: 'year-end', icon: '🔒', label: 'Year-end',  desc: 'Close or reopen a financial year.' },
  { path: 'opening-balances', icon: '⚖️', label: 'Opening balances', desc: 'Check that the opening balances tally — and fix any difference.', needs: 'manage' },
  { path: 'settings', icon: '⚙️', label: 'Settings',  desc: 'Accounting preferences and numbering.', needs: 'manage' },
]
