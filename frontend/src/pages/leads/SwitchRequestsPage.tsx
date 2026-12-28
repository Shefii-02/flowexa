import { useCallback, useEffect, useState } from 'react'
import { confirmDialog } from '@/lib/confirmDialog'
import toast from 'react-hot-toast'
import { leadSwitchApi, staffApi } from '@/api'
import { Button, EmptyState, Modal, Spinner } from '@/components/ui'
import { getError } from '@/utils'

const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'

type Req = {
  id: number; status: string; lead_count: number; lead_ids: number[]; lead_names: string[]; reason: string | null; review_note: string | null; moved_count: number | null; created_at: string; reviewed_at: string | null
  requester?: { name: string }; target?: { name: string }; reviewer?: { name: string } | null
}
const TONE: Record<string, string> = { pending: 'bg-amber-100 text-amber-700', approved: 'bg-green-100 text-green-700', rejected: 'bg-red-100 text-red-700', cancelled: 'bg-gray-100 text-gray-500' }

export default function SwitchRequestsPage() {
  const [rows, setRows] = useState<Req[]>([])
  const [canReview, setCanReview] = useState(false)
  const [loading, setLoading] = useState(true)
  const [status, setStatus] = useState('pending')
  const [deciding, setDeciding] = useState<{ req: Req; decision: 'approved' | 'rejected' } | null>(null)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [from, setFrom] = useState('')
  const [handing, setHanding] = useState(false)

  const load = useCallback(() => {
    setLoading(true)
    leadSwitchApi.list(status || undefined).then((r) => { setRows(r.data.data ?? []); setCanReview(!!r.data.can_review) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [status])
  useEffect(() => { load() }, [load])
  useEffect(() => { staffApi.performance().then((r) => setStaff(r.data.performance ?? [])).catch(() => leadSwitchApi.targets().then((r) => setStaff(r.data.data ?? [])).catch(() => {})) }, [])

  const decide = async () => {
    if (!deciding) return
    setBusy(true)
    try {
      const { data } = await leadSwitchApi.review(deciding.req.id, deciding.decision, note || undefined)
      toast.success(data.message); setDeciding(null); setNote(''); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const withdraw = async (r: Req) => { try { await leadSwitchApi.cancel(r.id); load() } catch (e) { toast.error(getError(e)) } }
  const handOver = async () => {
    const who = staff.find((s) => String(s.id) === from)?.name
    if (!from || !(await confirmDialog(`Hand ALL open leads and follow-ups of ${who} to the rest of the team now?`))) return
    setHanding(true)
    try { const { data } = await leadSwitchApi.handOver(+from, 'manual hand-over'); toast.success(data.message); setFrom('') } catch (e) { toast.error(getError(e)) } finally { setHanding(false) }
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Switch lead requests</h1>
          <p className="text-sm text-gray-500">{canReview ? 'Staff ask to move their leads to a colleague — approve to move them.' : 'Requests you sent to move your leads to a colleague.'}</p></div>
        <select className="input w-40" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="pending">Waiting</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="">All</option>
        </select>
      </div>

      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="🔁" title="No switch requests" /> : (
        <div className="space-y-3">
          {rows.map((r) => (
            <div key={r.id} className="card p-4 flex flex-wrap items-start justify-between gap-3">
              <div className="space-y-1 min-w-0">
                <div className="font-medium text-gray-900">{r.requester?.name} → {r.target?.name} <span className="text-gray-400 font-normal">· {r.lead_count} lead(s)</span>
                  <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${TONE[r.status] ?? ''}`}>{r.status}</span></div>
                <div className="text-sm text-gray-600">{r.lead_names.join(', ')}{r.lead_count > r.lead_names.length ? ` +${r.lead_count - r.lead_names.length} more` : ''}</div>
                <div className="text-sm text-gray-600">Why: {r.reason ? `“${r.reason}”` : '—'}</div>
                <div className="text-xs text-gray-400">Requested {when(r.created_at)}{r.status === 'approved' ? ` · last switched ${when(r.reviewed_at)}${r.reviewer ? ` by ${r.reviewer.name}` : ''} · ${r.moved_count ?? 0} moved` : r.reviewer ? ` · ${r.status} ${when(r.reviewed_at)} by ${r.reviewer.name}` : ''}{r.review_note ? ` — ${r.review_note}` : ''}</div>
              </div>
              <div className="flex gap-2 shrink-0">
                {r.status === 'pending' && canReview && <><Button size="sm" onClick={() => setDeciding({ req: r, decision: 'approved' })}>Approve</Button><Button size="sm" variant="danger" onClick={() => setDeciding({ req: r, decision: 'rejected' })}>Reject</Button></>}
                {r.status === 'pending' && !canReview && <Button size="sm" variant="secondary" onClick={() => withdraw(r)}>Withdraw</Button>}
              </div>
            </div>
          ))}
        </div>
      )}

      {canReview && (
        <div className="card p-4 space-y-2">
          <h2 className="font-semibold text-gray-800">Hand over someone's leads</h2>
          <p className="text-sm text-gray-500">Give all open leads and follow-ups of one person to colleagues who are present and under their lead limit (language speakers first). This also happens automatically when someone is deactivated.</p>
          <div className="flex gap-2 flex-wrap">
            <select className="input w-64" value={from} onChange={(e) => setFrom(e.target.value)}><option value="">Select employee…</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
            <Button variant="secondary" onClick={handOver} loading={handing} disabled={!from}>Hand over now</Button>
          </div>
        </div>
      )}

      <Modal open={!!deciding} onClose={() => setDeciding(null)} title={deciding?.decision === 'approved' ? 'Approve switch' : 'Reject switch'} size="sm">
        <div className="space-y-3">
          <p className="text-sm text-gray-600">{deciding?.decision === 'approved' ? `${deciding.req.lead_count} lead(s) move from ${deciding.req.requester?.name} to ${deciding.req.target?.name}.` : 'The leads stay where they are.'}</p>
          <textarea className="input w-full" rows={2} maxLength={255} placeholder="Note (optional)" value={note} onChange={(e) => setNote(e.target.value)} />
          <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setDeciding(null)}>Cancel</Button><Button onClick={decide} loading={busy}>{deciding?.decision === 'approved' ? 'Approve' : 'Reject'}</Button></div>
        </div>
      </Modal>
    </div>
  )
}
