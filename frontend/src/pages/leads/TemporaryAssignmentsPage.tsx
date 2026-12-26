// Temporary assignments: what waits for the owner's approval, what is covered right now, and the history of every assignment — three separate lists.
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { coverListApi, leadHandoverApi, type CoverRow } from '@/api'
import { Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import { usePermission } from '@/store'

const TABS = [['pending', 'Waiting for approval'], ['active', 'Active now'], ['history', 'History']] as const
const day = (iso: string | null) => (iso ? fmt.date(iso as any) : '—')
const STATUS: Record<string, string> = { pending: 'bg-amber-50 text-amber-700', active: 'bg-emerald-50 text-emerald-700', to_decide: 'bg-amber-50 text-amber-700', rejected: 'bg-red-50 text-red-700', recalled: 'bg-gray-100 text-gray-600', handed_on: 'bg-sky-50 text-sky-700', kept: 'bg-indigo-50 text-indigo-700', permanent: 'bg-indigo-50 text-indigo-700', superseded: 'bg-gray-100 text-gray-600', completed: 'bg-gray-100 text-gray-600' }

export default function TemporaryAssignmentsPage() {
  const canManage = usePermission('leads.manage')
  const [tab, setTab] = useState<(typeof TABS)[number][0]>('active')
  const [rows, setRows] = useState<CoverRow[] | null>(null)
  const [pending, setPending] = useState(0)
  const [canApprove, setCanApprove] = useState(false)
  const [staff, setStaff] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [people, setPeople] = useState<{ id: number; name: string }[]>([])
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    setRows(null)
    coverListApi.list(tab, { staff: staff || undefined, from: from || undefined, to: to || undefined })
      .then((r) => { setRows(r.data.rows); setPending(r.data.counts.pending); setCanApprove(r.data.can_approve) }).catch((e) => { toast.error(getError(e)); setRows([]) })
  }, [tab, staff, from, to])
  useEffect(load, [load])
  useEffect(() => { api.get('/staff/performance').then((r) => setPeople(r.data.performance ?? [])).catch(() => undefined) }, [])

  const run = async (fn: () => Promise<unknown>, ok: string) => { setBusy(true); try { await fn(); toast.success(ok); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) } }
  const ask = (msg: string) => window.prompt(msg)?.trim() || ''

  return (
    <div className="space-y-4">
      <div><h1 className="page-title">Temporary assignments</h1><p className="page-sub">Leads handed to someone else for a while — during leave or absence. The original owner never changes. Whether an assignment needs approval is set in Leads Settings.</p></div>
      <div className="flex flex-wrap items-end gap-2">
        <div className="flex gap-1 border-b border-gray-200">{TABS.map(([k, l]) => <button key={k} type="button" onClick={() => setTab(k)} className={`px-3 py-1.5 text-sm -mb-px border-b-2 ${tab === k ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>{l}{k === 'pending' && pending > 0 ? <span className="ml-1 rounded-full bg-rose-600 px-1.5 text-[10px] text-white">{pending}</span> : null}</button>)}</div>
        <select className="select w-44" value={staff} onChange={(e) => setStaff(e.target.value)}><option value="">All staff</option>{people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
        <label className="text-xs text-gray-500">From<input type="date" className="input block" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="text-xs text-gray-500">To<input type="date" className="input block" value={to} onChange={(e) => setTo(e.target.value)} /></label>
      </div>

      {!rows ? <div className="card p-6"><Spinner /></div> : (
        <div className="card overflow-x-auto">
          <table className="w-full text-xs"><thead><tr className="text-left text-gray-500"><th className="p-2">Lead</th><th className="p-2">Original owner</th><th className="p-2">Covered by</th><th className="p-2">From</th><th className="p-2">Until</th><th className="p-2">Status</th><th className="p-2">Reason</th><th className="p-2">Asked by</th><th className="p-2" /></tr></thead>
            <tbody>
              {rows.length === 0 && <tr><td colSpan={9} className="p-8 text-center text-gray-400">{tab === 'pending' ? 'Nothing is waiting for approval.' : tab === 'active' ? 'No lead is covered right now.' : 'No past assignments in this range.'}</td></tr>}
              {rows.map((r) => (
                <tr key={`${r.kind}${r.id}`} className="border-t border-gray-100 align-top">
                  <td className="p-2 font-medium"><Link className="text-brand-600 hover:underline" to={`/crm/leads/${r.lead_id}`}>{r.lead_name}</Link></td>
                  <td className="p-2">{r.original_owner?.name ?? '—'}</td><td className="p-2">{r.to?.name ?? '—'}{r.type === 'permanent' && <span className="ml-1 rounded bg-indigo-50 px-1 text-[10px] text-indigo-700">permanent</span>}</td>
                  <td className="p-2 whitespace-nowrap">{r.kind === 'request' ? '—' : day(r.starts_at)}</td><td className="p-2 whitespace-nowrap">{day(r.ended_at ?? r.ends_at)}{r.due ? <span className="ml-1 text-amber-600">due</span> : ''}</td>
                  <td className="p-2"><span className={`rounded px-1.5 py-0.5 ${STATUS[r.status] ?? 'bg-gray-100 text-gray-600'}`}>{r.status.replace('_', ' ')}</span>{r.decision_note && <p className="mt-0.5 text-gray-400">{r.decision_note}{r.decided_by ? ` — ${r.decided_by.name}` : ''}</p>}</td>
                  <td className="p-2 max-w-[220px]">{r.reason?.replace(/_/g, ' ') ?? ''}{r.notes ? <p className="text-gray-400 truncate" title={r.notes}>{r.notes}</p> : null}</td><td className="p-2">{r.requested_by?.name ?? '—'}</td>
                  <td className="p-2 whitespace-nowrap space-x-2">
                    {r.kind === 'request' && r.status === 'pending' && canApprove && <><button type="button" disabled={busy} className="text-emerald-700 hover:underline" onClick={() => void run(() => coverListApi.approve(r.id), 'Approved — assignment started')}>Approve</button>
                      <button type="button" disabled={busy} className="text-red-600 hover:underline" onClick={() => { const n = ask('Why is it rejected? (required)'); if (n) void run(() => coverListApi.reject(r.id, n), 'Rejected') }}>Reject</button></>}
                    {r.kind === 'request' && r.status === 'pending' && !canApprove && <span className="text-gray-400">Waiting for the owner</span>}
                    {r.kind === 'handover' && ['active', 'to_decide'].includes(r.status) && canManage && <><button type="button" disabled={busy} className="text-brand-600 hover:underline" onClick={() => void run(() => leadHandoverApi.recall(r.id), 'Handed back')}>Recall</button>
                      <button type="button" disabled={busy} className="text-gray-600 hover:underline" onClick={() => { const e = window.prompt('Extend until (YYYY-MM-DD)')?.trim(); if (e) void run(() => leadHandoverApi.extend(r.id, e), 'Extended') }}>Extend</button></>}
                  </td>
                </tr>))}
            </tbody></table>
        </div>
      )}
    </div>
  )
}
