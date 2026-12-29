import AccountsPageFrame from '../components/AccountsPageFrame'
import { Tracker } from './Tracker'
import LeadDuesPanel from '../leadsales/LeadDuesPanel'

/** /accounts/payments/receivable */
export default function ReceivablePage() {
  return (
    <AccountsPageFrame path="payments/receivable">
      <div className="space-y-8">
        <LeadDuesPanel title="Customers paying in installments — dues &amp; upcoming payments" />
        <Tracker kind="receivable" fixedView="invoices" />
      </div>
    </AccountsPageFrame>
  )
}
