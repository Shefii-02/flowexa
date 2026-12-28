import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadAssignmentApi, leadHandoverApi, type TransferRow } from '@/api'
import { Button, EmptyState, Spinner } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
import { getError } from '@/utils'

const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'
const STATUS: Record<string, { label: string; tone: string }> = {
  active: { label: 'Covering now', tone: 'bg-blue-100 text-blue-700' }, permanent: { label: 'Transferred', tone: 'bg-green-100 text-green-700' },
  recalled: { label: 'Recalled', tone: 'bg-amber-100 text-amber-700' }, rolled_back: { label: 'Rolled back', tone: 'bg-amber-100 text-amber-700' },
  completed: { label: 'Completed', tone: 'bg-gray-100 text-gray-600' }, handed_on: { label: 'Handed on', tone: 'bg-gray-100 text-gray-600' },
  transferred: { label: 'Transferred', tone: 'bg-green-100 text-green-700' }, switched: { label: 'Switched', tone: 'bg-indigo-100 text-indigo-700' }, reassigned: { label: 'Reassigned', tone: 'bg-green-100 text-green-700' },
  superseded: { label: 'Superseded', tone: 'bg-gray-100 text-gray-500' }, to_decide: { label: 'Needs decision', tone: 'bg-rose-100 text-rose-700' },
}

/** Transfer Leads: every transfer and temporary cover — from, to, who ordered it, why, when and its status — with recall (cover) or rollback (permanent). */
export default function TransferLeadsPage() {
  const [rows, setRows] = useState<TransferRow[]>([])
  const [canAct, setCanAct] = useState(false)
  const [loading, setLoading] = useState(true)
  const [status, setStatus] = useState('')
  const [type, setType] = useState('')
  const [busy, setBusy] = useState<number | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    leadHandoverApi.list({ status: status || undefined, type: type || undefined }).then((r) => { setRows(r.data.data); setCanAct(r.data.can_act) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [status, type])
  useEffect(() => { load() }, [load])

  const act = async (r: TransferRow, kind: 'recall' | 'rollback') => {
    if (!(await confirmDialog(kind === 'recall' ? `End the cover and hand ${r.lead_name} back to ${r.from?.name ?? 'the owner'}?` : `Roll back this transfer? ${r.lead_name} goes back to ${r.from?.name}.`))) return
    setBusy(r.id)
    try { const { data } = await (kind === 'recall' ? leadHandoverApi.recall(r.id) : r.source === 'assignment' ? leadAssignmentApi.restore(r.id).then(() => ({ data: { message: 'Transfer rolled back.' } })) : leadHandoverApi.rollback(r.id)); toast.success(data.message); load() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(null) }
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Transfer leads</h1>
          <p className="text-sm text-gray-500">{canAct ? 'Every transfer and cover in the company.' : 'Transfers you sent, received or ordered.'}</p></div>
        <div className="flex gap-2">
          <select className="input w-40" value={type} onChange={(e) => setType(e.target.value)}><option value="">All types</option><option value="permanent">Transfer</option><option value="temporary">Temporary cover</option></select>
          <select className="input w-40" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">All statuses</option><option value="permanent">Transferred</option><option value="transferred">Transferred (assignment)</option><option value="switched">Switched</option><option value="reassigned">Reassigned</option><option value="active">Covering now</option><option value="recalled">Recalled</option><option value="rolled_back">Rolled back</option></select>
        </div>
      </div>
      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="🔀" title="No transfers yet" /> : (
        <div className="space-y-3">
          {rows.map((r) => { const st = STATUS[r.status] ?? { label: r.status, tone: 'bg-gray-100 text-gray-600' }; return (
            <div key={r.key} className="card p-4 flex flex-wrap items-start justify-between gap-3">
              <div className="space-y-1 min-w-0">
                <div className="font-medium text-gray-900"><Link to={`/crm/leads/${r.lead_id}`} className="hover:underline">{r.lead_name}</Link>
                  <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${st.tone}`}>{st.label}</span>
                  <span className="ml-1 text-xs text-gray-400">{r.type === 'temporary' ? 'temporary cover' : r.source === 'switch' ? 'switch request' : r.source === 'reassign' ? 'reassignment' : 'transfer'}</span></div>
                <div className="text-sm text-gray-700">From <b>{r.from?.name ?? '—'}</b> → To <b>{r.to?.name ?? '—'}</b>{r.by ? <span className="text-gray-500"> · ordered by {r.by.name}</span> : null}</div>
                <div className="text-sm text-gray-500">Why: {r.reason ? r.reason.replace(/_/g, ' ') : '—'}{r.notes ? ` — ${r.notes}` : ''}{r.tasks ? ` · ${r.tasks} follow-up(s) moved` : ''}</div>
                <div className="text-xs text-gray-400">Transferred {when(r.starts_at ?? r.created_at)}{r.ends_at ? ` · cover until ${when(r.ends_at)}` : ''}{r.ended_at ? ` · ended ${when(r.ended_at)}${r.ended_by ? ` by ${r.ended_by.name}` : ''}` : ''}</div>
              </div>
              <div className="flex gap-2 shrink-0">
                {r.can_recall && <Button size="sm" variant="secondary" loading={busy === r.id} onClick={() => act(r, 'recall')}>Recall</Button>}
                {r.can_rollback && <Button size="sm" variant="secondary" loading={busy === r.id} onClick={() => act(r, 'rollback')}>Roll back</Button>}
              </div>
            </div>) })}
        </div>
      )}
    </div>
  )
}
