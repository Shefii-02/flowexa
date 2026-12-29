import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadHandoverApi, leadSwitchApi, type TransferRow } from '@/api'
import { useAppSelector } from '@/store'
import { EmptyState, Spinner } from '@/components/ui'
import { getError } from '@/utils'

const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'
const KIND: Record<string, string> = { handover: 'Transfer / cover', assignment: 'Transfer', switch: 'Switch', reassign: 'Reassignment' }

/** Staff history: one person's transfers and switches — leads sent away from them, received by them, and ordered by them — newest first. */
export default function TransferHistoryPage() {
  const me = useAppSelector((s: any) => s.auth?.user)
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [uid, setUid] = useState('')
  const [rows, setRows] = useState<TransferRow[]>([])
  const [summary, setSummary] = useState<{ sent_away: number; received: number; ordered: number } | null>(null)
  const [canAct, setCanAct] = useState(false)
  const [loading, setLoading] = useState(false)

  useEffect(() => { leadSwitchApi.staffOptions(true).then((r) => setStaff(r.data.data ?? [])).catch(() => {}) }, [])
  useEffect(() => { if (!uid && me?.id) setUid(String(me.id)) }, [me?.id, uid])

  const load = useCallback(() => {
    if (!uid) return
    setLoading(true)
    leadHandoverApi.list({ user: uid === 'all' ? undefined : +uid }).then((r) => { setRows(r.data.data); setSummary(r.data.summary); setCanAct(r.data.can_act) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [uid])
  useEffect(() => { load() }, [load])

  const role = (r: TransferRow) => uid === 'all' ? { t: 'Moved', c: 'bg-indigo-100 text-indigo-700' } : +uid === r.from?.id ? { t: 'Sent away', c: 'bg-amber-100 text-amber-700' } : +uid === r.to?.id ? { t: 'Received', c: 'bg-green-100 text-green-700' } : { t: 'Ordered', c: 'bg-gray-100 text-gray-600' }
  const options = staff.some((s) => String(s.id) === uid) || !me ? staff : [{ id: me.id, name: me.name }, ...staff]

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Transfer &amp; switch history</h1>
          <p className="text-sm text-gray-500">Leads moved away from, to, or by one person.</p></div>
        {(canAct || staff.length > 1) && <select className="input w-64" value={uid} onChange={(e) => setUid(e.target.value)} aria-label="Staff">{canAct && <option value="all">All staff</option>}{options.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>}
      </div>
      {summary && (
        <div className="grid grid-cols-3 gap-3">
          {([['Sent away', summary.sent_away], ['Received', summary.received], ['Ordered by them', summary.ordered]] as const).map(([l, n]) => (
            <div key={l} className="card p-3 text-center"><div className="text-2xl font-semibold text-gray-900">{n}</div><div className="text-xs text-gray-500">{l}</div></div>))}
        </div>
      )}
      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="🔀" title="No transfers or switches for this person" /> : (
        <div className="space-y-2">
          {rows.map((r) => { const k = role(r); return (
            <div key={r.key} className="card p-3 space-y-0.5">
              <div className="flex items-center gap-2 flex-wrap">
                <span className={`text-xs px-2 py-0.5 rounded-full ${k.c}`}>{k.t}</span>
                {r.can_open ? <Link to={`/crm/leads/${r.lead_id}`} className="font-medium text-gray-900 hover:underline">{r.lead_name}</Link> : <span className="font-medium text-gray-900">{r.lead_name}</span>}
                <span className="text-xs text-gray-400">{KIND[r.source]} · {r.status.replace('_', ' ')}</span>
              </div>
              <div className="text-sm text-gray-700">{r.from?.name ?? '—'} → {r.to?.name ?? '—'}{r.by ? <span className="text-gray-500"> · by {r.by.name}</span> : null}</div>
              <div className="text-sm text-gray-500">Why: {r.reason ? r.reason.replace(/_/g, ' ') : '—'}{r.notes ? ` — ${r.notes}` : ''}</div>
              <div className="text-xs text-gray-400">{when(r.starts_at ?? r.created_at)}{r.ended_at ? ` · ended ${when(r.ended_at)}` : ''}</div>
            </div>) })}
        </div>
      )}
    </div>
  )
}
