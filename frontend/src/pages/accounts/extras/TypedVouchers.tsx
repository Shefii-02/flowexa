import AccountsPageFrame from '../components/AccountsPageFrame'
import { VouchersView } from '../vouchers/VouchersPage'

/** The voucher list pre-filtered to one type — Bills, Debit notes, Expenses. */
export const BillsPage = () => <AccountsPageFrame path="purchases/bills"><VouchersView initialType="purchase" /></AccountsPageFrame>
export const DebitNotesPage = () => <AccountsPageFrame path="purchases/debit-notes"><VouchersView initialType="debit_note" /></AccountsPageFrame>
export const ExpensesPage = () => <AccountsPageFrame path="purchases/expenses"><VouchersView initialType="expense" /></AccountsPageFrame>
