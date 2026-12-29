import { Fragment, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { accountsLeadSalesApi, type CustomerDue } from '@/api'
import { EmptyState, Spinner } from '@/components/ui'
import { getError } from '@/utils'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
const day = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—'
const CONF: Record<string, { label: string; cls: string }> = { pending: { label: '⏳ Confirmation pending', cls: 'bg-amber-100 text-amber-700' }, approved: { label: '✓ Confirmed', cls: 'bg-green-100 text-green-700' }, rejected: { label: '✕ Rejected', cls: 'bg-red-100 text-red-700' } }
const VIEWS: [string, string][] = [['overdue', 'Overdue'], ['today', 'Due today'], ['upcoming', 'Upcoming'], ['all', 'All']]

/**
 * Customers who converted and pay in installments, for the accounts team: what they owe, what is overdue, the next dues, who follows them up and whether the admission is
 * confirmed. Open a row for its instalments. Embedded on the Receivable and Customers pages.
 */
export default function LeadDuesPanel({ staffId, title = 'Customers paying in installments' }: { staffId?: number; title?: string }) {
  const [view, setView] = useState('overdue')
  const [rows, setRows] = useState<CustomerDue[]>([])
  const [sum, setSum] = useState<Record<string, number>>({})
  const [loading, setLoading] = useState(true)
  const [open, setOpen] = useState<number | null>(null)
  useEffect(() => {
    setLoading(true)
    accountsLeadSalesApi.dues({ view, staff_id: staffId }).then((r) => { setRows(r.data.data); setSum(r.data.summary) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [view, staffId])

  return (
    <section className="space-y-3" data-testid="lead-dues-panel">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-gray-800">{title}</h2>
        <Link to="/accounts/lead-sales" className="text-xs text-brand-600 hover:underline">Lead sales report →</Link>
      </div>
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <button type="button" onClick={() => setView('overdue')} className="card p-3 text-left"><div className="text-xs text-gray-500">Overdue</div><div className="text-xl font-semibold text-red-600">{inr(sum.overdue_amount ?? 0)}</div><div className="text-[11px] text-gray-400">{sum.overdue_customers ?? 0} customer(s)</div></button>
        <button type="button" onClick={() => setView('today')} className="card p-3 text-left"><div className="text-xs text-gray-500">Due today</div><div className="text-xl font-semibold text-green-600">{inr(sum.today_amount ?? 0)}</div></button>
        <button type="button" onClick={() => setView('upcoming')} className="card p-3 text-left"><div className="text-xs text-gray-500">Next 30 days</div><div className="text-xl font-semibold text-blue-600">{inr(sum.upcoming_amount ?? 0)}</div></button>
        <button type="button" onClick={() => setView('all')} className="card p-3 text-left"><div className="text-xs text-gray-500">Customers with a balance</div><div className="text-xl font-semibold text-gray-900">{sum.customers ?? 0}</div></button>
      </div>
      <div className="flex gap-2" role="tablist">
        {VIEWS.map(([k, label]) => <button key={k} role="tab" aria-selected={view === k} onClick={() => setView(k)} className={`rounded-full border px-3 py-1 text-sm ${view === k ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'}`}>{label}</button>)}
      </div>
      {loading ? <div className="flex justify-center py-8"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="💰" title="Nothing here" /> : (
        <div className="card overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-gray-50 text-left text-xs text-gray-500"><tr><th className="p-3">Customer</th><th className="p-3">Product</th><th className="p-3">Staff</th><th className="p-3 text-right">Deal</th><th className="p-3 text-right">Paid</th><th className="p-3 text-right">Balance</th><th className="p-3">Next due</th><th className="p-3">Follow-up</th><th className="p-3">Confirmation</th></tr></thead>
            <tbody className="divide-y divide-gray-100">
              {rows.map((c) => (
                <Fragment key={c.lead_id}>
                  <tr className="cursor-pointer hover:bg-gray-50" onClick={() => setOpen(open === c.lead_id ? null : c.lead_id)}>
                    <td className="p-3"><div className="font-medium text-gray-900">{c.customer ?? '—'}</div><div className="text-xs text-gray-400">{c.phone ?? ''}</div></td>
                    <td className="p-3 text-xs text-gray-600">{c.product ?? '—'}<div className="text-[11px] text-gray-400">enrolled {day(c.enrolled_at)}</div></td>
                    <td className="p-3 text-xs text-gray-600">{c.staff ?? '—'}</td>
                    <td className="p-3 text-right text-gray-700">{inr(c.deal_value)}</td>
                    <td className="p-3 text-right text-gray-700">{inr(c.paid)}</td>
                    <td className="p-3 text-right"><b>{inr(c.balance)}</b>{c.overdue_amount > 0 && <div className="text-[11px] font-medium text-red-600">{inr(c.overdue_amount)} overdue · {c.days_overdue}d</div>}</td>
                    <td className="p-3 text-xs">{c.next_due ? <><span className={c.next_due.date < new Date().toISOString().slice(0, 10) ? 'font-medium text-red-600' : 'text-gray-700'}>{day(c.next_due.date)}</span><div className="text-gray-400">#{c.next_due.seq} · {inr(c.next_due.amount)}</div></> : '—'}</td>
                    <td className="p-3 text-xs text-gray-600">{c.promised_on && <div className="text-indigo-600">promised {day(c.promised_on)}</div>}<div>last {when(c.last_followup_at)}</div><div className="text-gray-400">next {when(c.next_followup_at)}</div></td>
                    <td className="p-3"><span className={`rounded-full px-2 py-0.5 text-xs font-medium ${CONF[c.confirmation].cls}`}>{CONF[c.confirmation].label}</span></td>
                  </tr>
                  {open === c.lead_id && (
                    <tr className="bg-gray-50/60"><td colSpan={9} className="p-3">
                      <div className="flex flex-wrap gap-2">
                        {c.installments.map((i) => (
                          <div key={i.seq} className={`min-w-[120px] rounded-lg border bg-white px-3 py-2 text-xs ${i.status === 'paid' ? 'border-green-200' : i.overdue ? 'border-red-300' : 'border-gray-200'}`}>
                            <div className="font-medium text-gray-700">#{i.seq} · {day(i.due_date)}</div>
                            <div className="text-gray-900">{inr(i.amount)}</div>
                            <div className={i.status === 'paid' ? 'text-green-600' : i.overdue ? 'text-red-600' : 'text-gray-500'}>{i.status === 'paid' ? 'paid' : i.status === 'waived' ? 'waived' : `${inr(i.balance)} due${i.overdue ? ' · overdue' : ''}`}</div>
                          </div>))}
                      </div>
                      <div className="mt-2 text-xs"><Link to={`/crm/leads/${c.lead_id}?tab=installments`} className="text-brand-600 hover:underline">Open the lead and its installments →</Link></div>
                    </td></tr>
                  )}
                </Fragment>))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )
}
