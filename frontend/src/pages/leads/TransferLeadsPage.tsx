import { useCallback, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadAssignmentApi, leadHandoverApi, leadSwitchApi, type TransferRow } from '@/api'
import { Button, EmptyState, Spinner } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
import { getError } from '@/utils'
import TransferHowItWorks from './components/TransferHowItWorks'

const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'
const STATUS: Record<string, { label: string; tone: string }> = {
  active: { label: 'Covering now', tone: 'bg-blue-100 text-blue-700' }, permanent: { label: 'Transferred', tone: 'bg-green-100 text-green-700' },
  recalled: { label: 'Recalled', tone: 'bg-amber-100 text-amber-700' }, rolled_back: { label: 'Rolled back', tone: 'bg-amber-100 text-amber-700' },
  completed: { label: 'Completed', tone: 'bg-gray-100 text-gray-600' }, handed_on: { label: 'Handed on', tone: 'bg-gray-100 text-gray-600' },
  transferred: { label: 'Transferred', tone: 'bg-green-100 text-green-700' }, switched: { label: 'Switched', tone: 'bg-indigo-100 text-indigo-700' }, reassigned: { label: 'Reassigned', tone: 'bg-green-100 text-green-700' },
  superseded: { label: 'Superseded', tone: 'bg-gray-100 text-gray-500' }, to_decide: { label: 'Needs decision', tone: 'bg-rose-100 text-rose-700' },
}


type Section = { key: string; icon: string; title: string; hint: string; match: (r: TransferRow) => boolean }
const SECTIONS: Section[] = [
  { key: 'permanent', icon: '🔀', title: 'Transfer for good', hint: 'A manager moved the lead (and its open follow-ups) to someone for good.', match: (r) => r.source === 'handover' && r.type === 'permanent' },
  { key: 'temporary', icon: '🕒', title: 'Temporary assignments', hint: 'Covers for leave or absence — recalled when they end.', match: (r) => r.source === 'handover' && r.type === 'temporary' },
  { key: 'assignment', icon: '🧭', title: 'Assignment transfers', hint: 'An assigned lead transferred from one staff member to another.', match: (r) => r.source === 'assignment' },
  { key: 'switch', icon: '🔁', title: 'Switches', hint: 'Staff asked to move their leads to a colleague (approved or auto-approved).', match: (r) => r.source === 'switch' },
  { key: 'reassign', icon: '👤', title: 'Reassignments', hint: 'Manual assign, bulk switch, hand-over of someone’s leads, rebalancing.', match: (r) => r.source === 'reassign' },
]

/** Transfer Leads: the five kinds of transfer in one accordion — each section lists its rows (from, to, who ordered it, why, when, status) with recall / roll back / back-to-original actions. */
export default function TransferLeadsPage({ kind }: { kind?: string }) {
  const single = kind ? SECTIONS.find((x) => x.key === kind) ?? null : null
  const [rows, setRows] = useState<TransferRow[]>([])
  const [canAct, setCanAct] = useState(false)
  const [loading, setLoading] = useState(true)
  const [status, setStatus] = useState('')
  const [params] = useSearchParams()
  const want = params.get('type')   // a sidebar link (?type=temporary …) opens just that section
  const [open, setOpen] = useState<Record<string, boolean>>(want ? { [want]: true } : {})   // accordion: any number of sections open; the first one with rows opens by itself
  const [touched, setTouched] = useState(!!want)
  useEffect(() => { if (want) { setOpen({ [want]: true }); setTouched(true) } else { setTouched(false); setOpen({}) } }, [want])
  const [q, setQ] = useState('')
  const [fromUser, setFromUser] = useState('')
  const [toUser, setToUser] = useState('')
  const [reason, setReason] = useState('')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  useEffect(() => { leadSwitchApi.staffOptions().then((r) => setStaff(r.data.data ?? [])).catch(() => {}) }, [])
  const [busy, setBusy] = useState<string | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    leadHandoverApi.list({ status: status || undefined, q: q.trim() || undefined, from_user: fromUser ? +fromUser : undefined, to_user: toUser ? +toUser : undefined, reason: reason || undefined, date_from: dateFrom || undefined, date_to: dateTo || undefined }).then((r) => { setRows(r.data.data); setCanAct(r.data.can_act) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [status, q, fromUser, toUser, reason, dateFrom, dateTo])
  useEffect(() => { load() }, [load])

  const act = async (r: TransferRow, kind: 'recall' | 'rollback' | 'original') => {
    if (!(await confirmDialog(kind === 'original' ? `Send ${r.lead_name} (and its open follow-ups) back to ${r.original_owner?.name}, the original owner?` : kind === 'recall' ? `End the cover and hand ${r.lead_name} back to ${r.from?.name ?? 'the owner'}?` : `Roll back this transfer? ${r.lead_name} goes back to ${r.from?.name}.`))) return
    setBusy(r.key)
    try { const { data } = await (kind === 'original' ? leadHandoverApi.returnToOriginal(r.lead_id) : kind === 'recall' ? leadHandoverApi.recall(r.id) : r.source === 'assignment' ? leadAssignmentApi.restore(r.id).then(() => ({ data: { message: 'Transfer rolled back.' } })) : leadHandoverApi.rollback(r.id)); toast.success(data.message); load() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(null) }
  }

  const RowList = ({ list, bordered }: { list: TransferRow[]; bordered?: boolean }) => (
    <div className={`divide-y divide-gray-100 ${bordered ? 'border-t border-gray-100' : ''}`}>
      {list.map((r) => { const st = STATUS[r.status] ?? { label: r.status, tone: 'bg-gray-100 text-gray-600' }; return (
        <div key={r.key} className="flex flex-wrap items-start justify-between gap-3 px-4 py-3">
          <div className="space-y-1 min-w-0">
            <div className="font-medium text-gray-900">{r.can_open ? <Link to={`/crm/leads/${r.lead_id}`} className="hover:underline">{r.lead_name}</Link> : r.lead_name}
              <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${st.tone}`}>{st.label}</span></div>
            <div className="text-sm text-gray-700">From <b>{r.from?.name ?? '—'}</b> → To <b>{r.to?.name ?? '—'}</b>{r.by ? <span className="text-gray-500"> · ordered by {r.by.name}</span> : null}</div>
            <div className="text-xs text-gray-500">Original owner: <b>{r.original_owner?.name ?? '—'}</b> <span className="text-gray-400">(never changes)</span> · Current owner: <b>{r.current_owner?.name ?? '—'}</b></div>
            <div className="text-sm text-gray-500">Why: {r.reason ? r.reason.replace(/_/g, ' ') : '—'}{r.notes ? ` — ${r.notes}` : ''}{r.tasks ? ` · ${r.tasks} follow-up(s) moved` : ''}</div>
            <div className="text-xs text-gray-400">{when(r.starts_at ?? r.created_at)}{r.ends_at ? ` · cover until ${when(r.ends_at)}` : ''}{r.ended_at ? ` · ended ${when(r.ended_at)}${r.ended_by ? ` by ${r.ended_by.name}` : ''}` : ''}</div>
          </div>
          <div className="flex flex-wrap gap-2 shrink-0">
            {r.can_recall && <Button size="sm" variant="secondary" loading={busy === r.key} onClick={() => act(r, 'recall')}>Recall (roll back)</Button>}
            {r.can_rollback && <Button size="sm" variant="secondary" loading={busy === r.key} onClick={() => act(r, 'rollback')}>Roll back</Button>}
            {r.can_return_original && <Button size="sm" variant="secondary" loading={busy === r.key} onClick={() => act(r, 'original')}>Back to original owner</Button>}
            {r.source === 'switch' && <Link to="/crm/leads/switch-leads" className="text-xs text-brand-600 hover:underline self-center">Open in Switch Leads →</Link>}
          </div>
        </div>) })}
    </div>
  )

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">{single ? `${single.icon} ${single.title}` : 'Transfer leads'}{single && <span className="ml-2 align-middle"><TransferHowItWorks kind={single.key} /></span>}</h1>
          <p className="text-sm text-gray-500">{single ? single.hint : canAct ? 'Every transfer and cover in the company.' : 'Transfers you sent, received or ordered.'}</p></div>
        <select className="input w-48" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">All statuses</option>
          {Object.entries(STATUS).filter(([k]) => k !== 'superseded').map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
        </select>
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
      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : single ? (
        rows.filter(single.match).length === 0 ? <EmptyState icon={single.icon} title={`No ${single.title.toLowerCase()} yet`} /> : <div className="card overflow-hidden"><RowList list={rows.filter(single.match)} /></div>
      ) : rows.length === 0 ? <EmptyState icon="🔀" title="No transfers yet" /> : (
        <div className="space-y-3">
          {SECTIONS.map((sec) => {
            const list = rows.filter(sec.match)
            const firstFilled = SECTIONS.find((x) => rows.some(x.match))?.key
            const isOpen = touched ? !!open[sec.key] : sec.key === firstFilled
            return (
              <section key={sec.key} className="card overflow-hidden">
                <button type="button" aria-expanded={isOpen} className="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-gray-50"
                  onClick={() => { const cur = touched ? open : { [firstFilled ?? '']: true }; setTouched(true); setOpen({ ...cur, [sec.key]: !isOpen }) }}>
                  <span className="text-lg">{sec.icon}</span>
                  <span className="min-w-0 flex-1"><span className="block text-sm font-semibold text-gray-900">{sec.title}</span><span className="block text-xs text-gray-400">{sec.hint}</span></span>
                  <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${list.length ? 'bg-indigo-100 text-indigo-700' : 'bg-gray-100 text-gray-400'}`}>{list.length}</span>
                  <span className="text-gray-400">{isOpen ? '▾' : '▸'}</span>
                </button>
                {isOpen && (list.length === 0 ? <p className="border-t border-gray-100 px-4 py-6 text-center text-sm text-gray-400">Nothing here{status || q || fromUser || toUser || reason || dateFrom || dateTo ? ' for these filters' : ' yet'}.</p> : (
                  <RowList list={list} bordered />
                ))}
              </section>
            )
          })}
        </div>
      )}
    </div>
  )
}
