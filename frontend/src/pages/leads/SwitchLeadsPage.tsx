import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadSwitchApi } from '@/api'
import { EmptyState, Spinner } from '@/components/ui'
import { getError, stageConfig } from '@/utils'
import DateRangePicker from '@/components/ui/DateRangePicker'
import { Button } from '@/components/ui'
import TransferActionDrawer from './components/TransferActionDrawer'
import TransferHowItWorks from './components/TransferHowItWorks'

type Req = {
  id: number; status: string; lead_count: number; reason: string | null; review_note: string | null; moved_count: number | null; created_at: string; reviewed_at: string | null; auto?: boolean
  leads: { id: number; name: string; can_open?: boolean; phone?: string | null; stage?: string | null; created_at?: string | null; next_follow_up_at?: string | null; last_active_at?: string | null; current_owner?: string | null; original_owner?: string | null }[]; requester?: { name: string }; target?: { name: string }; reviewer?: { name: string } | null
}
const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'
const shortDate = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
const followTone = (iso: string) => { const k = (x: Date) => x.getFullYear() * 10000 + (x.getMonth() + 1) * 100 + x.getDate(); const a = k(new Date(iso)), b = k(new Date()); return a < b ? 'bg-red-100 text-red-700' : a === b ? 'bg-green-100 text-green-700' : 'bg-blue-100 text-blue-700' }
const TONE: Record<string, string> = { pending: 'bg-amber-100 text-amber-700', approved: 'bg-green-100 text-green-700', rejected: 'bg-red-100 text-red-700', cancelled: 'bg-gray-100 text-gray-500' }
const TABS: [string, string][] = [['', 'All'], ['pending', 'Waiting'], ['approved', 'Approved'], ['rejected', 'Rejected'], ['cancelled', 'Withdrawn']]

/** Switch Leads: the full list of every switch request with details (leads, from → to, why, when requested, last switched, by whom) — filter by status, staff, dates or text. Approving stays in Review & Approvals. */
export default function SwitchLeadsPage() {
  const [rows, setRows] = useState<Req[]>([])
  const [counts, setCounts] = useState<Record<string, number>>({})
  const [canReview, setCanReview] = useState(false)
  const [loading, setLoading] = useState(true)
  const [status, setStatus] = useState('')
  const [q, setQ] = useState('')
  const [fromUser, setFromUser] = useState('')
  const [toUser, setToUser] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [open, setOpen] = useState<number | null>(null)
  const [drawer, setDrawer] = useState(false)

  useEffect(() => { leadSwitchApi.staffOptions(true).then((r) => setStaff(r.data.data ?? [])).catch(() => {}) }, [])
  const load = useCallback(() => {
    setLoading(true)
    leadSwitchApi.list({ status: status || undefined, q: q.trim() || undefined, from_user: fromUser ? +fromUser : undefined, to_user: toUser ? +toUser : undefined, date_from: dateFrom || undefined, date_to: dateTo || undefined })
      .then((r) => { setRows(r.data.data ?? []); setCounts(r.data.counts ?? {}); setCanReview(!!r.data.can_review) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [status, q, fromUser, toUser, dateFrom, dateTo])
  useEffect(() => { load() }, [load])
  const total = Object.values(counts).reduce((a, b) => a + Number(b), 0)

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Switch leads <span className="ml-1 align-middle"><TransferHowItWorks kind="switch" /></span></h1>
          <p className="text-sm text-gray-500">{canReview ? 'Every switch request in the company.' : 'The switch requests you sent.'}</p></div>
        <Button onClick={() => setDrawer(true)}>➕ New switch</Button>
        {canReview && (counts.pending ?? 0) > 0 && <Link to="/crm/leads/switch-requests" className="text-sm text-brand-600 hover:underline">{counts.pending} waiting for approval → Review &amp; Approvals</Link>}
      </div>

      <div className="flex gap-2 flex-wrap" role="tablist">
        {TABS.map(([k, label]) => (
          <button key={k} role="tab" aria-selected={status === k} onClick={() => setStatus(k)}
            className={`px-3.5 py-1.5 rounded-full text-sm border ${status === k ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'}`}>{label} <span className="opacity-70">{k ? (counts[k] ?? 0) : total}</span></button>))}
      </div>

      <div className="card p-3 grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-3 items-end">
        <label className="block text-xs text-gray-500 col-span-2 lg:col-span-1">Search<input className="input mt-1 w-full" placeholder="Lead, staff, reason…" value={q} onChange={(e) => setQ(e.target.value)} /></label>
        <label className="block text-xs text-gray-500">From staff<select className="input mt-1 w-full" value={fromUser} onChange={(e) => setFromUser(e.target.value)}><option value="">Anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
        <label className="block text-xs text-gray-500">To staff<select className="input mt-1 w-full" value={toUser} onChange={(e) => setToUser(e.target.value)}><option value="">Anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
        <div><DateRangePicker label="Requested between" from={dateFrom} to={dateTo} onChange={(f, t) => { setDateFrom(f); setDateTo(t) }} /></div>
        <button className="text-sm text-gray-500 hover:text-gray-800 text-left pb-2" onClick={() => { setQ(''); setFromUser(''); setToUser(''); setDateFrom(''); setDateTo(''); setStatus('') }}>Clear filters</button>
      </div>
      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="🔁" title="No switch requests" /> : (
        <div className="space-y-3">
          {rows.map((r) => (
            <div key={r.id} className="card p-4 space-y-1">
              <div className="flex items-center justify-between gap-3 flex-wrap">
                <div className="font-medium text-gray-900">{r.requester?.name} → {r.target?.name} <span className="text-gray-400 font-normal">· {r.lead_count} lead(s)</span>
                  <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${TONE[r.status] ?? ''}`}>{r.status === 'approved' && r.auto ? 'auto-approved' : r.status === 'cancelled' ? 'withdrawn' : r.status}</span></div>
                <button className="text-xs text-brand-600 hover:underline" onClick={() => setOpen(open === r.id ? null : r.id)}>{open === r.id ? 'Hide leads' : `Show leads (${r.lead_count})`}</button>
              </div>
              <div className="text-sm text-gray-600">Why: {r.reason ? `“${r.reason}”` : '—'}</div>
              <div className="text-xs text-gray-400">Requested {when(r.created_at)}{r.status === 'approved' ? ` · last switched ${when(r.reviewed_at)}${r.reviewer ? ` by ${r.reviewer.name}` : ''} · ${r.moved_count ?? 0} of ${r.lead_count} moved` : r.reviewer ? ` · ${r.status} ${when(r.reviewed_at)} by ${r.reviewer.name}` : ''}{r.review_note ? ` — ${r.review_note}` : ''}</div>
              {open === r.id && (
                <div className="mt-2 overflow-x-auto rounded-lg border border-gray-100">
                  <table className="w-full text-xs">
                    <thead className="bg-gray-50 text-left text-gray-500"><tr><th className="p-2">Lead</th><th className="p-2">Mobile</th><th className="p-2">Status</th><th className="p-2">Next follow-up</th><th className="p-2">Created</th><th className="p-2">Last active</th><th className="p-2">Original → current owner</th></tr></thead>
                    <tbody className="divide-y divide-gray-50">
                      {r.leads.map((l) => (
                        <tr key={l.id}>
                          <td className="p-2 font-medium text-gray-800">{l.can_open ? <Link to={`/crm/leads/${l.id}`} className="hover:underline">{l.name}</Link> : l.name}</td>
                          <td className="p-2 text-gray-600">{l.phone ?? '—'}</td>
                          <td className="p-2 text-gray-600">{l.stage ? (stageConfig[l.stage]?.label ?? l.stage) : '—'}</td>
                          <td className="p-2">{l.next_follow_up_at ? <span className={`rounded-full px-1.5 py-0.5 font-medium ${followTone(l.next_follow_up_at)}`}>{when(l.next_follow_up_at)}</span> : <span className="text-gray-300">—</span>}</td>
                          <td className="p-2 text-gray-500">{shortDate(l.created_at)}</td>
                          <td className="p-2 text-gray-500">{shortDate(l.last_active_at)}</td>
                          <td className="p-2 text-gray-600">{l.original_owner ?? '—'} → <b>{l.current_owner ?? '—'}</b></td>
                        </tr>))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          ))}
        </div>
      )}
      <TransferActionDrawer mode="switch" open={drawer} onClose={() => setDrawer(false)} onDone={load} />
    </div>
  )
}
