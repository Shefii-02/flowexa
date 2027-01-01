// HR Administration → Work from home: approve or reject the team's requests (several dates each).
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { usePermissionAny } from '@/store'
import { PageHeader, Modal, err, inp } from './hrShared'

type Req = { id: number; status: string; reason: string | null; review_note: string | null; dates: { date: string }[]; user?: { id: number; name: string } | null; reviewer?: { name: string } | null }
const FILTERS = [['pending', 'Waiting'], ['approved', 'Approved'], ['rejected', 'Rejected'], ['', 'All']] as const
const label = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })
const STATUS: Record<string, string> = { pending: 'bg-amber-50 text-amber-700', approved: 'bg-green-50 text-green-700', rejected: 'bg-red-50 text-red-700', cancelled: 'bg-gray-100 text-gray-500' }

export default function HrWfhRequestsPage() {
  const allowed = usePermissionAny(['hr.leave.approve', 'hr.manage'])
  const [status, setStatus] = useState<string>(() => new URLSearchParams(window.location.search).get('status') ?? 'pending')
  const [rows, setRows] = useState<Req[]>([])
  const [loading, setLoading] = useState(true)
  const [deciding, setDeciding] = useState<{ r: Req; decision: 'approved' | 'rejected' } | null>(null)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    setLoading(true)
    api.get('/hr/wfh', { params: { scope: 'team', status: status || undefined } }).then((r) => setRows(r.data?.data ?? [])).catch((e) => toast.error(err(e))).finally(() => setLoading(false))
  }, [status])
  useEffect(() => { load() }, [load])

  const decide = async () => {
    if (!deciding) return
    setBusy(true)
    try {
      await api.post(`/hr/wfh/${deciding.r.id}/review`, { decision: deciding.decision, note: note.trim() || undefined })
      toast.success(deciding.decision === 'approved' ? 'Approved' : 'Rejected'); setDeciding(null); setNote(''); load()
    } catch (e: any) { toast.error(e?.response?.data?.errors?.decision?.[0] ?? e?.response?.data?.errors?.dates?.[0] ?? err(e)) } finally { setBusy(false) }
  }

  if (!allowed) return <div className="p-6 text-sm text-gray-500">You do not have permission to review work-from-home requests.</div>
  return (
    <div className="p-6 mx-auto space-y-5">
      <PageHeader icon="🏠" title="Work from home" sub="Approve or reject the dates your team asked to work from home. Set the monthly limit in Office Details." />
      <div className="flex gap-1 border-b border-gray-200">
        {FILTERS.map(([k, l]) => (
          <button key={k} onClick={() => setStatus(k)} className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px ${status === k ? 'border-indigo-500 text-indigo-600' : 'border-transparent text-gray-500'}`}>{l}</button>))}
      </div>
      {loading ? <p className="text-sm text-gray-400">Loading…</p> : rows.length === 0 ? <div className="rounded-2xl border border-dashed border-gray-200 p-10 text-center text-sm text-gray-400">Nothing here.</div> : (
        <div className="grid gap-3 lg:grid-cols-2">
          {rows.map((r) => (
            <div key={r.id} className="rounded-2xl border border-gray-200 bg-white p-4" data-testid="wfh-request">
              <div className="flex items-start justify-between gap-3">
                <div><p className="text-sm font-semibold text-gray-900">{r.user?.name ?? 'Staff'}</p><p className="text-xs text-gray-400">{r.dates.length} day{r.dates.length > 1 ? 's' : ''}</p></div>
                <span className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold capitalize ${STATUS[r.status] ?? ''}`}>{r.status}</span>
              </div>
              <div className="mt-2 flex flex-wrap gap-1.5">{r.dates.map((d) => <span key={d.date} className="rounded-md bg-gray-100 px-2 py-0.5 text-xs text-gray-700">{label(d.date)}</span>)}</div>
              {r.reason && <p className="mt-2 text-xs text-gray-500">“{r.reason}”</p>}
              {r.review_note && <p className="mt-1 text-xs text-gray-500">{r.reviewer?.name ?? 'Reviewer'}: {r.review_note}</p>}
              {r.status === 'pending' && (
                <div className="mt-3 flex gap-2">
                  <button onClick={() => { setDeciding({ r, decision: 'approved' }); setNote('') }} className="rounded-lg bg-green-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-green-700">Approve</button>
                  <button onClick={() => { setDeciding({ r, decision: 'rejected' }); setNote('') }} className="rounded-lg bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-600 hover:bg-red-100">Reject</button>
                </div>)}
            </div>))}
        </div>)}
      {deciding && (
        <Modal title={`${deciding.decision === 'approved' ? 'Approve' : 'Reject'} — ${deciding.r.user?.name ?? 'request'}`} onClose={() => setDeciding(null)}>
          <div className="space-y-3">
            <p className="text-sm text-gray-600">{deciding.r.dates.map((d) => label(d.date)).join(', ')}</p>
            <textarea className={`${inp} w-full`} rows={2} maxLength={500} placeholder={deciding.decision === 'rejected' ? 'Reason (optional)' : 'Note (optional)'} value={note} onChange={(e) => setNote(e.target.value)} />
            <div className="flex justify-end gap-2">
              <button onClick={() => setDeciding(null)} className="px-3 py-2 text-sm text-gray-500">Cancel</button>
              <button onClick={decide} disabled={busy} className={`rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:opacity-50 ${deciding.decision === 'approved' ? 'bg-green-600' : 'bg-red-600'}`}>{busy ? 'Saving…' : deciding.decision === 'approved' ? 'Approve' : 'Reject'}</button>
            </div>
          </div>
        </Modal>)}
    </div>
  )
}
