import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import toast from 'react-hot-toast'
import { accountsLeadSalesApi, type LeadSaleRow, type StaffSales } from '@/api'
import { EmptyState, Spinner } from '@/components/ui'
import DateRangePicker from '@/components/ui/DateRangePicker'
import { getError } from '@/utils'
import AccountsPageFrame from '../components/AccountsPageFrame'
import LeadDuesPanel from './LeadDuesPanel'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
const day = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
const CONF: Record<string, { label: string; cls: string }> = { pending: { label: '⏳ Pending', cls: 'bg-amber-100 text-amber-700' }, approved: { label: '✓ Confirmed', cls: 'bg-green-100 text-green-700' }, rejected: { label: '✕ Rejected', cls: 'bg-red-100 text-red-700' } }
const iso = (d: Date) => d.toISOString().slice(0, 10)

/**
 * Accounts → Lead sales: what the sales team converted in a period, per staff member (the cards are their landing pages — /accounts/lead-sales/staff/:id), with what was collected,
 * what is still owed and overdue, and whether each admission is confirmed.
 */
export default function LeadSalesReportPage() {
  const { staffId } = useParams()
  const nav = useNavigate()
  const first = new Date(); first.setDate(1)
  const [from, setFrom] = useState(iso(first))
  const [to, setTo] = useState(iso(new Date(first.getFullYear(), first.getMonth() + 1, 0)))
  const [status, setStatus] = useState('')
  const [data, setData] = useState<{ totals: Record<string, number>; by_staff: StaffSales[]; data: LeadSaleRow[] } | null>(null)
  const [loading, setLoading] = useState(true)
  const load = useCallback(() => {
    setLoading(true)
    accountsLeadSalesApi.report({ from, to, status: status || undefined, staff_id: staffId ? +staffId : undefined }).then((r) => setData(r.data)).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [from, to, status, staffId])
  useEffect(() => { load() }, [load])
  const t = data?.totals ?? {}
  const staffName = staffId ? data?.by_staff[0]?.staff ?? '' : ''

  return (
    <AccountsPageFrame path="lead-sales">
      <div className="space-y-4">
        <div className="flex flex-wrap items-end gap-3">
          <DateRangePicker label="Enrolled between" from={from} to={to} onChange={(f, tt) => { setFrom(f); setTo(tt) }} />
          <label className="block text-xs text-gray-500">Confirmation<select className="input mt-1" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">All</option><option value="pending">Pending</option><option value="approved">Confirmed</option><option value="rejected">Rejected</option></select></label>
          {staffId && <button className="text-sm text-brand-600 hover:underline pb-2" onClick={() => nav('/accounts/lead-sales')}>← All staff{staffName ? ` · ${staffName}` : ''}</button>}
          <Link to="/accounts/confirmations" className="ml-auto text-sm text-brand-600 hover:underline pb-2">Admission confirmations →</Link>
        </div>

        {loading || !data ? <div className="flex justify-center py-12"><Spinner /></div> : (
          <>
            <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
              {([['Admissions', String(t.admissions ?? 0), 'text-gray-900'], ['Deal value', inr(t.deal_value), 'text-gray-900'], ['Collected', inr(t.collected), 'text-green-600'], ['Still owed', inr(t.balance), 'text-amber-600'], ['Overdue', inr(t.overdue), 'text-red-600']] as const).map(([l, v, c]) => (
                <div key={l} className="card p-3"><div className="text-xs text-gray-500">{l}</div><div className={`text-xl font-semibold ${c}`}>{v}</div></div>))}
            </div>
            <p className="text-xs text-gray-500">Confirmed {t.approved ?? 0} · pending {t.pending ?? 0} · rejected {t.rejected ?? 0}</p>

            {!staffId && data.by_staff.length > 0 && (
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                {data.by_staff.map((s) => (
                  <Link key={s.staff_id ?? 'none'} to={s.staff_id ? `/accounts/lead-sales/staff/${s.staff_id}` : '#'} className="card p-3 hover:ring-2 hover:ring-brand-300">
                    <div className="flex items-center justify-between"><span className="font-medium text-gray-900">{s.staff}</span><span className="text-xs text-gray-400">{s.admissions} admission(s)</span></div>
                    <div className="mt-1 text-lg font-semibold">{inr(s.deal_value)}</div>
                    <div className="text-xs text-gray-500">collected <b className="text-green-600">{inr(s.collected)}</b> · owed <b className="text-amber-600">{inr(s.balance)}</b>{s.overdue > 0 && <> · <b className="text-red-600">{inr(s.overdue)} overdue</b></>}</div>
                    <div className="mt-1 text-[11px] text-gray-400">{s.approved} confirmed · {s.pending} pending</div>
                  </Link>))}
              </div>
            )}

            {data.data.length === 0 ? <EmptyState icon="🎓" title="No admissions in this period" /> : (
              <div className="card overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-gray-50 text-left text-xs text-gray-500"><tr><th className="p-3">Customer</th><th className="p-3">Product</th><th className="p-3">Staff</th><th className="p-3">Enrolled</th><th className="p-3 text-right">Deal</th><th className="p-3">Payment</th><th className="p-3 text-right">Collected</th><th className="p-3 text-right">Owed</th><th className="p-3">Next due</th><th className="p-3">Confirmation</th></tr></thead>
                  <tbody className="divide-y divide-gray-100">
                    {data.data.map((r) => (
                      <tr key={r.lead_id}>
                        <td className="p-3"><Link to={`/crm/leads/${r.lead_id}`} className="font-medium text-gray-900 hover:underline">{r.customer ?? '—'}</Link><div className="text-xs text-gray-400">{r.phone ?? ''}</div></td>
                        <td className="p-3 text-xs text-gray-600">{r.product ?? '—'}</td>
                        <td className="p-3 text-xs">{r.staff_id ? <Link to={`/accounts/lead-sales/staff/${r.staff_id}`} className="text-brand-600 hover:underline">{r.staff}</Link> : '—'}</td>
                        <td className="p-3 text-xs text-gray-500">{day(r.enrolled_at)}</td>
                        <td className="p-3 text-right">{inr(r.deal_value)}</td>
                        <td className="p-3 text-xs">{r.mode === 'installment' ? <span className="rounded-full bg-amber-50 px-2 py-0.5 text-amber-700">Installments</span> : <span className="rounded-full bg-green-50 px-2 py-0.5 text-green-700">Full</span>}</td>
                        <td className="p-3 text-right text-green-700">{inr(r.collected)}</td>
                        <td className="p-3 text-right">{r.balance > 0 ? <b>{inr(r.balance)}</b> : <span className="text-gray-300">—</span>}{r.overdue > 0 && <div className="text-[11px] font-medium text-red-600">{inr(r.overdue)} overdue</div>}</td>
                        <td className="p-3 text-xs">{r.next_due ? <>{day(r.next_due.date)}<div className="text-gray-400">#{r.next_due.seq} · {inr(r.next_due.amount)}</div></> : '—'}</td>
                        <td className="p-3"><span className={`rounded-full px-2 py-0.5 text-xs font-medium ${CONF[r.confirmation].cls}`}>{CONF[r.confirmation].label}</span></td>
                      </tr>))}
                  </tbody>
                </table>
              </div>
            )}
            <LeadDuesPanel staffId={staffId ? +staffId : undefined} title={staffId ? `${staffName || 'This staff member'} — customers with installments due` : 'Installments due from these customers'} />
          </>
        )}
      </div>
    </AccountsPageFrame>
  )
}
