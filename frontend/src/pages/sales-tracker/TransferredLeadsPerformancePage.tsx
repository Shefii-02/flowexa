import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadHandoverApi, leadSwitchApi, type TransferRow } from '@/api'
import { EmptyState, Spinner } from '@/components/ui'
import DateRangePicker from '@/components/ui/DateRangePicker'
import { getError } from '@/utils'
import { TRANSFER_SECTIONS } from '@/pages/leads/components/transferSections'

const shortDate = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
const money = (v: number | string | null) => v == null || v === '' ? '—' : `₹${Number(v).toLocaleString('en-IN')}`
const ADMISSION: Record<string, { label: string; cls: string }> = {
  pending: { label: 'Verification pending', cls: 'bg-amber-100 text-amber-700' },
  approved: { label: 'Approved', cls: 'bg-green-100 text-green-700' },
  rejected: { label: 'Rejected', cls: 'bg-red-100 text-red-700' },
}

/** Sales performance → Transferred Leads: every lead that changed hands, with what came of it (stage, sale, verification), filterable by staff, kind, stage and date. */
export default function TransferredLeadsPerformancePage() {
  const [rows, setRows] = useState<TransferRow[]>([])
  const [loading, setLoading] = useState(true)
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [q, setQ] = useState('')
  const [fromUser, setFromUser] = useState('')
  const [toUser, setToUser] = useState('')
  const [kind, setKind] = useState('')
  const [stage, setStage] = useState('')
  const [adm, setAdm] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')

  useEffect(() => { leadSwitchApi.staffOptions(true).then((r) => setStaff(r.data.data ?? [])).catch(() => {}) }, [])
  const load = useCallback(() => {
    setLoading(true)
    leadHandoverApi.list({ q: q.trim() || undefined, from_user: fromUser ? +fromUser : undefined, to_user: toUser ? +toUser : undefined, lead_stage: stage || undefined, date_from: from || undefined, date_to: to || undefined })
      .then((r) => setRows(r.data.data)).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [q, fromUser, toUser, stage, from, to])
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t) }, [load])

  const kindOf = (r: TransferRow) => TRANSFER_SECTIONS.find((s) => s.match(r))
  const list = useMemo(() => rows.filter((r) => (!kind || kindOf(r)?.key === kind) && (!adm || (adm === 'none' ? !r.admission_status : r.admission_status === adm))), [rows, kind, adm])
  const won = list.filter((r) => r.lead_stage === 'enrolled')
  const wonValue = won.reduce((a, r) => a + Number(r.sale_value ?? 0), 0)

  return (
    <div className="space-y-5">
      <div><h1 className="text-xl font-bold text-gray-900">Transferred leads</h1>
        <p className="text-sm text-gray-500">Every lead that moved between staff and what became of it — use the filters to see who passed leads on, who received them and how many were won.</p></div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div className="card p-3 text-center"><div className="text-2xl font-semibold text-gray-900">{list.length}</div><div className="text-xs text-gray-500">Transfers</div></div>
        <div className="card p-3 text-center"><div className="text-2xl font-semibold text-gray-900">{new Set(list.map((r) => r.lead_id)).size}</div><div className="text-xs text-gray-500">Leads moved</div></div>
        <div className="card p-3 text-center"><div className="text-2xl font-semibold text-green-700">{new Set(won.map((r) => r.lead_id)).size}</div><div className="text-xs text-gray-500">Won after transfer</div></div>
        <div className="card p-3 text-center"><div className="text-2xl font-semibold text-gray-900">{money(wonValue)}</div><div className="text-xs text-gray-500">Won value</div></div>
      </div>

      <div className="card p-3 grid grid-cols-2 md:grid-cols-4 gap-3 items-end">
        <label className="block text-xs text-gray-500 col-span-2 md:col-span-1">Search lead<input className="input mt-1 w-full" placeholder="Name / mobile…" value={q} onChange={(e) => setQ(e.target.value)} /></label>
        <label className="block text-xs text-gray-500">Transferred from<select className="input mt-1 w-full" value={fromUser} onChange={(e) => setFromUser(e.target.value)}><option value="">Anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
        <label className="block text-xs text-gray-500">Transferred to<select className="input mt-1 w-full" value={toUser} onChange={(e) => setToUser(e.target.value)}><option value="">Anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
        <label className="block text-xs text-gray-500">Kind of move<select className="input mt-1 w-full" value={kind} onChange={(e) => setKind(e.target.value)}><option value="">All kinds</option>{TRANSFER_SECTIONS.map((s) => <option key={s.key} value={s.key}>{s.title}</option>)}</select></label>
        <label className="block text-xs text-gray-500">Lead stage<select className="input mt-1 w-full" value={stage} onChange={(e) => setStage(e.target.value)}><option value="">Any stage</option><option value="enrolled">Won</option><option value="lost">Lost</option><option value="new">New</option><option value="contacted">Contacted</option><option value="follow_up">Follow-up</option></select></label>
        <label className="block text-xs text-gray-500">Verification<select className="input mt-1 w-full" value={adm} onChange={(e) => setAdm(e.target.value)}><option value="">Any</option><option value="pending">Pending</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="none">Not a sale</option></select></label>
        <div><DateRangePicker label="Moved between" from={from} to={to} onChange={(f, t) => { setFrom(f); setTo(t) }} /></div>
        <button className="text-sm text-gray-500 hover:text-gray-800 text-left pb-2" onClick={() => { setQ(''); setFromUser(''); setToUser(''); setKind(''); setStage(''); setAdm(''); setFrom(''); setTo('') }}>Clear filters</button>
      </div>

      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : list.length === 0 ? <EmptyState icon="🔀" title="No transferred leads match" /> : (
        <div className="card overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-gray-50 text-left text-xs text-gray-500"><tr><th className="p-3">Lead</th><th className="p-3">Kind</th><th className="p-3">From</th><th className="p-3">To</th><th className="p-3">Moved on</th><th className="p-3">Stage</th><th className="p-3">Closed by</th><th className="p-3">Won on</th><th className="p-3 text-right">Deal value</th><th className="p-3">Verification</th></tr></thead>
            <tbody className="divide-y divide-gray-100">
              {list.map((r) => { const k = kindOf(r); return (
                <tr key={r.key}>
                  <td className="p-3"><div className="font-medium text-gray-900">{r.can_open ? <Link to={`/crm/leads/${r.lead_id}`} className="hover:underline">{r.lead_name}</Link> : r.lead_name}</div><div className="text-xs text-gray-400">{r.lead_phone ?? '—'}</div></td>
                  <td className="p-3 text-xs text-gray-700">{k ? `${k.icon} ${k.title}` : '—'}</td>
                  <td className="p-3 text-gray-700">{r.from?.name ?? '—'}</td>
                  <td className="p-3 font-medium text-gray-900">{r.to?.name ?? '—'}</td>
                  <td className="p-3 text-xs text-gray-500">{shortDate(r.starts_at ?? r.created_at)}</td>
                  <td className="p-3 text-xs"><span className={`rounded-full px-2 py-0.5 font-medium ${r.lead_stage === 'enrolled' ? 'bg-green-100 text-green-700' : r.lead_stage === 'lost' ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600'}`}>{r.lead_stage === 'enrolled' ? 'Won' : (r.lead_stage ?? '—').replace('_', ' ')}</span></td>
                  <td className="p-3 text-gray-700">{r.closer ?? <span className="text-gray-300">—</span>}</td>
                  <td className="p-3 text-xs text-gray-500">{shortDate(r.enrolled_at)}</td>
                  <td className="p-3 text-right text-gray-700">{money(r.sale_value)}</td>
                  <td className="p-3">{r.admission_status ? <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${ADMISSION[r.admission_status].cls}`}>{ADMISSION[r.admission_status].label}</span> : '—'}</td>
                </tr>) })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}
