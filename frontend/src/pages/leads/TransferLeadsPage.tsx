import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadAssignmentApi, leadHandoverApi, leadSwitchApi, staffApi, type TransferRow } from '@/api'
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
  const [type, setType] = useState<'permanent' | 'temporary'>('permanent')
  const [q, setQ] = useState('')
  const [fromUser, setFromUser] = useState('')
  const [toUser, setToUser] = useState('')
  const [reason, setReason] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  useEffect(() => { staffApi.performance().then((r) => setStaff(r.data.performance ?? [])).catch(() => leadSwitchApi.targets().then((r) => setStaff(r.data.data ?? [])).catch(() => {})) }, [])
  const [busy, setBusy] = useState<number | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    leadHandoverApi.list({ status: status || undefined, type, q: q.trim() || undefined, from_user: fromUser ? +fromUser : undefined, to_user: toUser ? +toUser : undefined, reason: reason || undefined, date_from: dateFrom || undefined, date_to: dateTo || undefined }).then((r) => { setRows(r.data.data); setCanAct(r.data.can_act) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [status, type, q, fromUser, toUser, reason, dateFrom, dateTo])
  useEffect(() => { load() }, [load])

  const act = async (r: TransferRow, kind: 'recall' | 'rollback' | 'original') => {
    if (!(await confirmDialog(kind === 'original' ? `Send ${r.lead_name} (and its open follow-ups) back to ${r.original_owner?.name}, the original owner?` : kind === 'recall' ? `End the cover and hand ${r.lead_name} back to ${r.from?.name ?? 'the owner'}?` : `Roll back this transfer? ${r.lead_name} goes back to ${r.from?.name}.`))) return
    setBusy(r.id)
    try { const { data } = await (kind === 'original' ? leadHandoverApi.returnToOriginal(r.lead_id) : kind === 'recall' ? leadHandoverApi.recall(r.id) : r.source === 'assignment' ? leadAssignmentApi.restore(r.id).then(() => ({ data: { message: 'Transfer rolled back.' } })) : leadHandoverApi.rollback(r.id)); toast.success(data.message); load() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(null) }
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Transfer leads</h1>
          <p className="text-sm text-gray-500">{canAct ? 'Every transfer and cover in the company.' : 'Transfers you sent, received or ordered.'}</p></div>
        <select className="input w-48" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">All statuses</option>
          {type === 'temporary'
            ? <><option value="active">Covering now</option><option value="to_decide">Needs decision</option><option value="recalled">Recalled</option><option value="handed_on">Handed on</option><option value="completed">Completed</option></>
            : <><option value="permanent">Transferred</option><option value="transferred">Transferred (assignment)</option><option value="switched">Switched</option><option value="reassigned">Reassigned</option><option value="rolled_back">Rolled back</option></>}
        </select>
      </div>
      <div className="flex gap-2" role="tablist">
        {([['permanent', '🔀 Transfers'], ['temporary', '🕒 Temporary assignments']] as const).map(([k, label]) => (
          <button key={k} role="tab" aria-selected={type === k} onClick={() => { setType(k); setStatus('') }}
            className={`px-3.5 py-1.5 rounded-full text-sm border ${type === k ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'}`}>{label}</button>))}
      </div>
      <div className="card p-3 grid grid-cols-2 md:grid-cols-4 lg:grid-cols-7 gap-2">
        <input className="input col-span-2 lg:col-span-1" placeholder="Search lead…" value={q} onChange={(e) => setQ(e.target.value)} />
        <select className="input" value={fromUser} onChange={(e) => setFromUser(e.target.value)}><option value="">From: anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
        <select className="input" value={toUser} onChange={(e) => setToUser(e.target.value)}><option value="">To: anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
        <select className="input" value={reason} onChange={(e) => setReason(e.target.value)}><option value="">Any reason</option>{['staff_on_leave', 'staff_absent', 'staff_unavailable', 'workload', 'admin_decision', 'left_company', 'other'].map((x) => <option key={x} value={x}>{x.replace(/_/g, ' ')}</option>)}</select>
        <input type="date" className="input" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} aria-label="From date" />
        <input type="date" className="input" value={dateTo} onChange={(e) => setDateTo(e.target.value)} aria-label="To date" />
        <button className="text-sm text-gray-500 hover:text-gray-800" onClick={() => { setQ(''); setFromUser(''); setToUser(''); setReason(''); setDateFrom(''); setDateTo(''); setStatus('') }}>Clear filters</button>
      </div>
      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="🔀" title={type === 'temporary' ? 'No temporary assignments' : 'No transfers yet'} /> : (
        <div className="space-y-3">
          {rows.map((r) => { const st = STATUS[r.status] ?? { label: r.status, tone: 'bg-gray-100 text-gray-600' }; return (
            <div key={r.key} className="card p-4 flex flex-wrap items-start justify-between gap-3">
              <div className="space-y-1 min-w-0">
                <div className="font-medium text-gray-900"><Link to={`/crm/leads/${r.lead_id}`} className="hover:underline">{r.lead_name}</Link>
                  <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${st.tone}`}>{st.label}</span>
                  <span className="ml-1 text-xs text-gray-400">{r.type === 'temporary' ? 'temporary cover' : r.source === 'switch' ? 'switch request' : r.source === 'reassign' ? 'reassignment' : 'transfer'}</span></div>
                <div className="text-sm text-gray-700">From <b>{r.from?.name ?? '—'}</b> → To <b>{r.to?.name ?? '—'}</b>{r.by ? <span className="text-gray-500"> · ordered by {r.by.name}</span> : null}</div>
                <div className="text-xs text-gray-500">Original owner: <b>{r.original_owner?.name ?? '—'}</b> <span className="text-gray-400">(never changes)</span> · Current owner: <b>{r.current_owner?.name ?? '—'}</b></div>
                <div className="text-sm text-gray-500">Why: {r.reason ? r.reason.replace(/_/g, ' ') : '—'}{r.notes ? ` — ${r.notes}` : ''}{r.tasks ? ` · ${r.tasks} follow-up(s) moved` : ''}</div>
                <div className="text-xs text-gray-400">Transferred {when(r.starts_at ?? r.created_at)}{r.ends_at ? ` · cover until ${when(r.ends_at)}` : ''}{r.ended_at ? ` · ended ${when(r.ended_at)}${r.ended_by ? ` by ${r.ended_by.name}` : ''}` : ''}</div>
              </div>
              <div className="flex gap-2 shrink-0">
                {r.can_recall && <Button size="sm" variant="secondary" loading={busy === r.id} onClick={() => act(r, 'recall')}>Recall (roll back)</Button>}
                {r.can_return_original && <Button size="sm" variant="secondary" loading={busy === r.id} onClick={() => act(r, 'original')}>Back to original owner</Button>}
                {r.can_rollback && <Button size="sm" variant="secondary" loading={busy === r.id} onClick={() => act(r, 'rollback')}>Roll back</Button>}
              </div>
            </div>) })}
        </div>
      )}
    </div>
  )
}
