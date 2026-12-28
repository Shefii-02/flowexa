import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadSwitchApi } from '@/api'
import { Button, EmptyState, Modal, Spinner } from '@/components/ui'
import { getError } from '@/utils'

const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'

type Req = {
  id: number; status: string; lead_count: number; lead_ids: number[]; auto?: boolean; lead_names: string[]; reason: string | null; review_note: string | null; moved_count: number | null; created_at: string; reviewed_at: string | null
  requester?: { name: string }; target?: { name: string }; reviewer?: { name: string } | null
}
const TONE: Record<string, string> = { pending: 'bg-amber-100 text-amber-700', approved: 'bg-green-100 text-green-700', rejected: 'bg-red-100 text-red-700', cancelled: 'bg-gray-100 text-gray-500' }

export default function SwitchRequestsPage() {
  const [rows, setRows] = useState<Req[]>([])
  const [canReview, setCanReview] = useState(false)
  const [needsApproval, setNeedsApproval] = useState(true)
  const [loading, setLoading] = useState(true)
  const [status, setStatus] = useState('pending')
  const [deciding, setDeciding] = useState<{ req: Req; decision: 'approved' | 'rejected' } | null>(null)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    setLoading(true)
    leadSwitchApi.list(status || undefined).then((r) => { setRows(r.data.data ?? []); setCanReview(!!r.data.can_review); setNeedsApproval(r.data.needs_approval !== false) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [status])
  useEffect(() => { load() }, [load])

  const decide = async () => {
    if (!deciding) return
    setBusy(true)
    try {
      const { data } = await leadSwitchApi.review(deciding.req.id, deciding.decision, note || undefined)
      toast.success(data.message); setDeciding(null); setNote(''); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const withdraw = async (r: Req) => { try { await leadSwitchApi.cancel(r.id); load() } catch (e) { toast.error(getError(e)) } }

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Switch lead requests</h1>
          <p className="text-sm text-gray-500">{canReview ? 'Staff ask to move their leads to a colleague — approve to move them.' : 'Requests you sent to move your leads to a colleague.'}</p></div>
        <select className="input w-40" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="pending">Waiting</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="cancelled">Withdrawn</option><option value="">All</option>
        </select>
      </div>

      <div className="text-xs text-gray-500">{needsApproval ? 'Approval is required: switch requests wait here for a manager.' : 'Approval is not required: switches happen at once and are listed here as auto-approved.'}{canReview && <> Change this in Leads Settings.</>}</div>
      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="🔁" title="No switch requests" /> : (
        <div className="space-y-3">
          {rows.map((r) => (
            <div key={r.id} className="card p-4 flex flex-wrap items-start justify-between gap-3">
              <div className="space-y-1 min-w-0">
                <div className="font-medium text-gray-900">{r.requester?.name} → {r.target?.name} <span className="text-gray-400 font-normal">· {r.lead_count} lead(s)</span>
                  <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${TONE[r.status] ?? ''}`}>{r.status === 'approved' && r.auto ? 'auto-approved' : r.status === 'cancelled' ? 'withdrawn' : r.status}</span></div>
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
