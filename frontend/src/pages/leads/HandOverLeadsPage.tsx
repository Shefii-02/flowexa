import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadHandoverApi, leadSwitchApi, type HandoverCandidate, type TransferRow } from '@/api'
import { Button, EmptyState, Spinner } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
import { useLeadStages } from '@/hooks/useLeadStages'
import { stageConfig, getError } from '@/utils'
import { HANDOVER_REASONS } from './components/LeadHandoverCard'

const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'
const day = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }) : '—'
const todayStr = () => new Date().toISOString().slice(0, 10)
type Staff = { id: number; name: string }

/** Follow-up colour by day: earlier than today = red (overdue), today = green, tomorrow or later = blue. */
const followTone = (iso: string): { cls: string; label: string } => {
  const d = new Date(iso); const t = new Date()
  const key = (x: Date) => x.getFullYear() * 10000 + (x.getMonth() + 1) * 100 + x.getDate()
  if (key(d) < key(t)) return { cls: 'bg-red-100 text-red-700', label: 'Overdue' }
  if (key(d) === key(t)) return { cls: 'bg-green-100 text-green-700', label: 'Today' }
  return { cls: 'bg-blue-100 text-blue-700', label: 'Upcoming' }
}

/** Hand Over Leads: 1) pick a person, filter their leads by status and tick the ones to move, 2) say to whom / how / why and confirm, 3) later recall or roll back — one at a time or several. */
export default function HandOverLeadsPage() {
  const { stages } = useLeadStages()
  const openStages = (stages ?? []).filter((s) => s.type === 'open')
  const [staff, setStaff] = useState<Staff[]>([])
  useEffect(() => { leadSwitchApi.staffOptions().then((r) => setStaff(r.data.data ?? [])).catch(() => {}) }, [])

  // ── 1 · the leads ──
  const [from, setFrom] = useState('')
  const [stage, setStage] = useState('all')
  const [q, setQ] = useState('')
  const [sort, setSort] = useState('created')
  const [dir, setDir] = useState<'asc' | 'desc'>('desc')
  const [cands, setCands] = useState<HandoverCandidate[]>([])
  const [byStage, setByStage] = useState<Record<string, number>>({})
  const [openTasks, setOpenTasks] = useState(0)
  const [loadingC, setLoadingC] = useState(false)
  const [picked, setPicked] = useState<Set<number>>(new Set())

  const loadCands = useCallback(() => {
    if (!from) { setCands([]); setByStage({}); setOpenTasks(0); setPicked(new Set()); return }
    setLoadingC(true)
    leadHandoverApi.candidates({ from_user_id: +from, stage, q: q.trim() || undefined, sort, dir })
      .then((r) => { setCands(r.data.data); setByStage(r.data.by_stage ?? {}); setOpenTasks(r.data.open_tasks); setPicked((p) => new Set([...p].filter((id) => r.data.data.some((c) => c.id === id)))) })
      .catch((e) => toast.error(getError(e))).finally(() => setLoadingC(false))
  }, [from, stage, q, sort, dir])
  useEffect(() => { loadCands() }, [loadCands])
  const totalAll = Object.values(byStage).reduce((a, b) => a + Number(b), 0)
  const allPicked = cands.length > 0 && cands.every((c) => picked.has(c.id))
  const toggle = (id: number) => setPicked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n })
  const pickedTasks = cands.filter((c) => picked.has(c.id)).reduce((a, c) => a + c.open_tasks, 0)

  // ── 2 · the hand-over ──
  const [to, setTo] = useState('')
  const [type, setType] = useState<'temporary' | 'permanent'>('temporary')
  const [endsOn, setEndsOn] = useState(() => { const d = new Date(); d.setDate(d.getDate() + 3); return d.toISOString().slice(0, 10) })
  const [moveLead, setMoveLead] = useState(true)
  const [reason, setReason] = useState('staff_on_leave')
  const [notes, setNotes] = useState('')
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState<{ message: string; skipped: { lead_id: number; why: string }[] } | null>(null)
  const nameOf = (id: string) => staff.find((s) => String(s.id) === id)?.name ?? '—'

  const handOver = async () => {
    if (picked.size === 0 || !to) return
    const typeText = type === 'temporary' ? `temporarily until ${day(endsOn)}${moveLead ? '' : ' (follow-ups only — the leads stay with their owner)'}` : 'for good'
    const ok = await confirmDialog(`Hand over ${picked.size} lead(s) from ${nameOf(from)} to ${nameOf(to)} ${typeText}?\n\n${pickedTasks} open follow-up(s) / task(s) move with them and disappear from ${nameOf(from)}'s My Day. Reason: ${HANDOVER_REASONS[reason] ?? reason}.`)
    if (!ok) return
    setBusy(true); setResult(null)
    try {
      const { data } = await leadHandoverApi.bulk({ lead_ids: [...picked], to_user_id: +to, type, ends_on: type === 'temporary' ? endsOn : undefined, reason, notes: notes.trim() || undefined, move_lead: type === 'temporary' ? moveLead : true })
      toast.success(data.message); setResult({ message: data.message, skipped: data.skipped }); setPicked(new Set()); loadCands(); loadDone()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  // ── 3 · handed over: recall / roll back ──
  const [dFrom, setDFrom] = useState('')
  const [dStatus, setDStatus] = useState('')
  const [dQ, setDQ] = useState('')
  const [dSort, setDSort] = useState('new')
  const [done, setDone] = useState<TransferRow[]>([])
  const [loadingD, setLoadingD] = useState(true)
  const [dPicked, setDPicked] = useState<Set<number>>(new Set())
  const [undoing, setUndoing] = useState(false)
  const loadDone = useCallback(() => {
    setLoadingD(true)
    leadHandoverApi.list({ from_user: dFrom ? +dFrom : undefined, q: dQ.trim() || undefined, status: dStatus || undefined })
      .then((r) => { const rows = r.data.data.filter((x) => x.source === 'handover' && (x.can_recall || x.can_rollback)); setDone(rows); setDPicked((p) => new Set([...p].filter((id) => rows.some((x) => x.id === id)))) })
      .catch((e) => toast.error(getError(e))).finally(() => setLoadingD(false))
  }, [dFrom, dQ, dStatus])
  useEffect(() => { loadDone() }, [loadDone])
  const doneSorted = useMemo(() => {
    const by: Record<string, (a: TransferRow, b: TransferRow) => number> = {
      new: (a, b) => +new Date(b.starts_at ?? b.created_at ?? 0) - +new Date(a.starts_at ?? a.created_at ?? 0),
      old: (a, b) => +new Date(a.starts_at ?? a.created_at ?? 0) - +new Date(b.starts_at ?? b.created_at ?? 0),
      lead: (a, b) => a.lead_name.localeCompare(b.lead_name),
      to: (a, b) => (a.to?.name ?? '').localeCompare(b.to?.name ?? ''),
      ends: (a, b) => +new Date(a.ends_at ?? '9999-01-01') - +new Date(b.ends_at ?? '9999-01-01'),
    }
    return [...done].sort(by[dSort])
  }, [done, dSort])
  const allDPicked = doneSorted.length > 0 && doneSorted.every((x) => dPicked.has(x.id))
  const dToggle = (id: number) => setDPicked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n })
  const undo = async (ids: number[]) => {
    if (ids.length === 0 || !(await confirmDialog(`Hand ${ids.length} lead(s) back to ${ids.length === 1 ? 'the previous person' : 'their previous people'}? Their open follow-ups and tasks go back too.`))) return
    setUndoing(true)
    try { const { data } = await leadHandoverApi.bulkUndo(ids); toast.success(data.message); if (data.skipped.length) toast.error(data.skipped.map((s) => s.why).slice(0, 2).join(' · ')); setDPicked(new Set()); loadDone(); loadCands() }
    catch (e) { toast.error(getError(e)) } finally { setUndoing(false) }
  }

  // ── automatic hand-over of everything (kept from before) ──
  const [autoFrom, setAutoFrom] = useState('')
  const [autoBusy, setAutoBusy] = useState(false)
  const autoHandOver = async () => {
    if (!autoFrom || !(await confirmDialog(`Hand ALL open leads and follow-ups of ${nameOf(autoFrom)} to the rest of the team now?`))) return
    setAutoBusy(true)
    try { const { data } = await leadSwitchApi.handOver(+autoFrom, 'manual hand-over'); toast.success(data.message); setAutoFrom(''); loadCands(); loadDone() } catch (e) { toast.error(getError(e)) } finally { setAutoBusy(false) }
  }

  const stageLabel = (k: string) => stageConfig[k]?.label ?? k
  return (
    <div className="space-y-5">
      <div><h1 className="text-xl font-bold text-gray-900">Hand over leads</h1>
        <p className="text-sm text-gray-500">Pick a person, choose the leads, say who takes them and why. Open follow-ups and tasks move with the leads, so they leave the old person’s My Day. <Link to="/crm/leads/transfers/temporary" className="text-brand-600 hover:underline">See all covers →</Link></p></div>

      {/* 1 · pick */}
      <section className="card p-4 space-y-3">
        <h2 className="text-sm font-semibold text-gray-800">1 · Pick the leads</h2>
        <div className="grid grid-cols-2 md:grid-cols-5 gap-2">
          <select className="input col-span-2 md:col-span-1" value={from} onChange={(e) => { setFrom(e.target.value); setStage('all'); setPicked(new Set()) }}><option value="">Hand over from…</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
          <select className="input" value={stage} onChange={(e) => setStage(e.target.value)} disabled={!from}>
            <option value="all">All statuses ({totalAll})</option>
            {openStages.map((s) => <option key={s.key} value={s.key}>{s.label} ({byStage[s.key] ?? 0})</option>)}
          </select>
          <input className="input" placeholder="Search name / phone…" value={q} onChange={(e) => setQ(e.target.value)} disabled={!from} />
          <select className="input" value={sort} onChange={(e) => setSort(e.target.value)} disabled={!from}>
            <option value="created">Sort: created</option><option value="name">Sort: name</option><option value="stage">Sort: status</option><option value="next_follow_up">Sort: next follow-up</option><option value="tasks">Sort: open tasks</option>
          </select>
          <button className="input text-sm text-gray-600 hover:bg-gray-50" onClick={() => setDir(dir === 'asc' ? 'desc' : 'asc')} disabled={!from}>{dir === 'asc' ? '↑ Ascending' : '↓ Descending'}</button>
        </div>
        {!from ? <p className="py-6 text-center text-sm text-gray-400">Choose who the leads are with.</p> : loadingC ? <div className="flex justify-center py-8"><Spinner /></div> : cands.length === 0 ? <EmptyState icon="🎯" title="No open leads for this filter" /> : (
          <>
            <div className="flex flex-wrap items-center gap-3 text-sm">
              <label className="inline-flex items-center gap-2"><input type="checkbox" checked={allPicked} onChange={() => setPicked(allPicked ? new Set() : new Set(cands.map((c) => c.id)))} /> Select all {cands.length}</label>
              <span className="text-gray-500">{cands.length} lead(s) · {openTasks} open follow-up(s)/task(s)</span>
              <span className="font-medium text-indigo-700">{picked.size} selected{picked.size ? ` · ${pickedTasks} follow-up(s)/task(s) will move` : ''}</span>
              {picked.size > 0 && <button className="text-xs text-gray-500 hover:underline" onClick={() => setPicked(new Set())}>Clear selection</button>}
              <span className="ml-auto flex items-center gap-1.5 text-[11px]"><span className="rounded-full bg-red-100 px-2 py-0.5 text-red-700">Overdue</span><span className="rounded-full bg-green-100 px-2 py-0.5 text-green-700">Today</span><span className="rounded-full bg-blue-100 px-2 py-0.5 text-blue-700">Tomorrow +</span></span>
            </div>
            <div className="max-h-96 overflow-auto rounded-lg border border-gray-100">
              <table className="w-full text-sm">
                <thead className="sticky top-0 bg-gray-50 text-left text-xs text-gray-500"><tr><th className="w-8 p-2" /><th className="p-2">Lead</th><th className="p-2">Status</th><th className="p-2">Next follow-up</th><th className="p-2 text-right">Open tasks</th><th className="p-2">Created</th></tr></thead>
                <tbody className="divide-y divide-gray-50">
                  {cands.map((c) => (
                    <tr key={c.id} className={`cursor-pointer hover:bg-gray-50 ${picked.has(c.id) ? 'bg-indigo-50/50' : ''}`} onClick={() => toggle(c.id)}>
                      <td className="p-2"><input type="checkbox" checked={picked.has(c.id)} onChange={() => toggle(c.id)} onClick={(e) => e.stopPropagation()} /></td>
                      <td className="p-2"><span className="font-medium text-gray-900">{c.name}</span>{c.phone && <span className="ml-2 text-xs text-gray-400">{c.phone}</span>}</td>
                      <td className="p-2 text-xs text-gray-600">{stageLabel(c.stage)}</td>
                      <td className="p-2 text-xs">{c.next_follow_up_at ? <span title={followTone(c.next_follow_up_at).label} className={`inline-block rounded-full px-2 py-0.5 font-medium ${followTone(c.next_follow_up_at).cls}`}>{when(c.next_follow_up_at)}</span> : <span className="text-gray-300">—</span>}</td>
                      <td className="p-2 text-right text-xs text-gray-600">{c.open_tasks}</td>
                      <td className="p-2 text-xs text-gray-400">{day(c.created_at)}</td>
                    </tr>))}
                </tbody>
              </table>
            </div>
          </>
        )}
      </section>

      {/* 2 · hand over */}
      <section className="card p-4 space-y-3">
        <h2 className="text-sm font-semibold text-gray-800">2 · Hand over to</h2>
        <div className="grid grid-cols-2 md:grid-cols-4 gap-2">
          <select className="input" value={to} onChange={(e) => setTo(e.target.value)}><option value="">To staff…</option>{staff.filter((s) => String(s.id) !== from).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
          <select className="input" value={type} onChange={(e) => setType(e.target.value as 'temporary' | 'permanent')}><option value="temporary">Temporary (cover)</option><option value="permanent">Permanent (transfer for good)</option></select>
          <select className="input" value={reason} onChange={(e) => setReason(e.target.value)}>{Object.entries(HANDOVER_REASONS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select>
          {type === 'temporary' && <input type="date" className="input" min={todayStr()} value={endsOn} onChange={(e) => setEndsOn(e.target.value)} aria-label="Cover ends on" />}
        </div>
        {type === 'temporary' && <label className="inline-flex items-center gap-2 text-sm text-gray-600"><input type="checkbox" checked={moveLead} onChange={(e) => setMoveLead(e.target.checked)} /> Move the lead too <span className="text-xs text-gray-400">(untick: only the follow-ups go, the lead stays with its owner)</span></label>}
        <input className="input w-full" placeholder="Note (optional)" maxLength={1000} value={notes} onChange={(e) => setNotes(e.target.value)} />
        <div className="flex items-center gap-3">
          <Button onClick={handOver} loading={busy} disabled={picked.size === 0 || !to}>Hand over {picked.size || ''} selected…</Button>
          {(picked.size === 0 || !to) && <span className="text-xs text-gray-400">{picked.size === 0 ? 'Tick some leads above, ' : ''}{!to ? 'choose who takes them.' : ''}</span>}
        </div>
        {result && (
          <div className="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">{result.message}
            {result.skipped.length > 0 && <ul className="mt-1 list-disc pl-5 text-xs text-amber-700">{result.skipped.slice(0, 5).map((s) => <li key={s.lead_id}>Lead #{s.lead_id}: {s.why}</li>)}</ul>}</div>
        )}
      </section>

      {/* 3 · recall / roll back */}
      <section className="card p-4 space-y-3">
        <h2 className="text-sm font-semibold text-gray-800">3 · Handed over — recall or roll back</h2>
        <div className="grid grid-cols-2 md:grid-cols-5 gap-2">
          <select className="input" value={dFrom} onChange={(e) => setDFrom(e.target.value)}><option value="">From: anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
          <select className="input" value={dStatus} onChange={(e) => setDStatus(e.target.value)}><option value="">Covers + transfers</option><option value="active">Covering now</option><option value="permanent">Transferred for good</option></select>
          <input className="input" placeholder="Search lead…" value={dQ} onChange={(e) => setDQ(e.target.value)} />
          <select className="input" value={dSort} onChange={(e) => setDSort(e.target.value)}><option value="new">Newest first</option><option value="old">Oldest first</option><option value="lead">Lead name</option><option value="to">Handed to</option><option value="ends">Cover ends soonest</option></select>
          <Button variant="secondary" onClick={() => undo([...dPicked])} loading={undoing} disabled={dPicked.size === 0}>Recall / roll back {dPicked.size || ''}</Button>
        </div>
        {loadingD ? <div className="flex justify-center py-8"><Spinner /></div> : doneSorted.length === 0 ? <EmptyState icon="↩️" title="Nothing to recall" /> : (
          <>
            <label className="inline-flex items-center gap-2 text-sm"><input type="checkbox" checked={allDPicked} onChange={() => setDPicked(allDPicked ? new Set() : new Set(doneSorted.map((x) => x.id)))} /> Select all {doneSorted.length}</label>
            <div className="divide-y divide-gray-100 rounded-lg border border-gray-100">
              {doneSorted.map((x) => (
                <div key={x.key} className={`flex items-start gap-3 p-3 ${dPicked.has(x.id) ? 'bg-indigo-50/50' : ''}`}>
                  <input type="checkbox" className="mt-1" checked={dPicked.has(x.id)} onChange={() => dToggle(x.id)} />
                  <div className="min-w-0 flex-1 text-sm">
                    <div className="font-medium text-gray-900">{x.lead_name} <span className="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">{x.type === 'temporary' ? 'cover' : 'transferred for good'}</span></div>
                    <div className="text-gray-700">{x.from?.name ?? '—'} → <b>{x.to?.name ?? '—'}</b>{x.reason ? <span className="text-gray-500"> · {HANDOVER_REASONS[x.reason] ?? x.reason.replace(/_/g, ' ')}</span> : null}</div>
                    <div className="text-xs text-gray-400">{when(x.starts_at ?? x.created_at)}{x.ends_at ? ` · until ${when(x.ends_at)}` : ''}{x.tasks ? ` · ${x.tasks} follow-up(s)/task(s) moved` : ''}</div>
                  </div>
                  <Button size="sm" variant="secondary" disabled={undoing} onClick={() => undo([x.id])}>{x.type === 'temporary' ? 'Recall' : 'Roll back'}</Button>
                </div>))}
            </div>
          </>
        )}
      </section>

      {/* automatic */}
      <section className="card p-4 space-y-2">
        <h2 className="text-sm font-semibold text-gray-800">Or hand over everything to the team automatically</h2>
        <p className="text-sm text-gray-500">Gives all open leads and follow-ups of one person to colleagues who are present and under their lead limit (language speakers first). This also happens automatically when someone is deactivated.</p>
        <div className="flex gap-2 flex-wrap">
          <select className="input w-64" value={autoFrom} onChange={(e) => setAutoFrom(e.target.value)}><option value="">Select employee…</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
          <Button variant="secondary" onClick={autoHandOver} loading={autoBusy} disabled={!autoFrom}>Hand over now</Button>
        </div>
      </section>
    </div>
  )
}
