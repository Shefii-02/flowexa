import { useCallback, useEffect, useMemo, useState } from 'react'
import toast from 'react-hot-toast'
import { leadApi, leadAssignmentApi, leadHandoverApi, leadSwitchApi, type HandoverCandidate } from '@/api'
import { useAppSelector, usePermission } from '@/store'
import { Button, Drawer, EmptyState, Spinner } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
import { useLeadStages } from '@/hooks/useLeadStages'
import { getError, stageConfig } from '@/utils'
import { HANDOVER_REASONS } from './LeadHandoverCard'

/** Which kind of move the drawer makes — the same five as the sidebar pages. */
export type TransferMode = 'permanent' | 'temporary' | 'assignment' | 'reassign' | 'switch'

const COPY: Record<TransferMode, { title: string; verb: string; hint: string }> = {
  permanent: { title: 'Transfer for good', verb: 'Transfer', hint: 'The chosen leads and their open follow-ups / tasks move to the new person for good. The original owner stays on record.' },
  temporary: { title: 'Temporary assignment', verb: 'Cover', hint: 'The new person covers the chosen leads until the end date, then they go back (or wait for a person, per Leads Settings).' },
  assignment: { title: 'Assignment transfer', verb: 'Transfer', hint: 'Transfers each lead’s open assignment to the new person — this is what counts as “Transferred away” on a staff member.' },
  reassign: { title: 'Reassign', verb: 'Reassign', hint: 'Plain re-assignment: the lead and its open follow-ups go to the new person, within their lead limit.' },
  switch: { title: 'Switch leads', verb: 'Switch', hint: 'Move leads to a colleague. Staff send a request (a manager approves it, or it happens at once when approval is not required); a manager can pick anyone’s leads and the switch happens now.' },
}
const when = (d?: string | null) => d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—'
const followTone = (iso: string) => { const k = (x: Date) => x.getFullYear() * 10000 + (x.getMonth() + 1) * 100 + x.getDate(); const a = k(new Date(iso)), b = k(new Date()); return a < b ? 'bg-red-100 text-red-700' : a === b ? 'bg-green-100 text-green-700' : 'bg-blue-100 text-blue-700' }
const plusDays = (n: number) => { const d = new Date(); d.setDate(d.getDate() + n); return d.toISOString().slice(0, 10) }

/**
 * Right-hand drawer used on every transfer page: pick who the leads are with (From), filter and tick the leads, say who takes them (To), why — and do it.
 * Switch leads is the staff member's own leads (From is fixed to them); every other kind is for a manager, who can pick any From.
 */
export default function TransferActionDrawer({ mode, open, onClose, onDone }: { mode: TransferMode; open: boolean; onClose: () => void; onDone: () => void }) {
  const me = useAppSelector((s: any) => s.auth?.user)
  const copy = COPY[mode]
  const isSwitch = mode === 'switch'
  const isManager = usePermission('leads.manage') || ['owner', 'company_admin'].includes(me?.role?.name)   // a manager picks ANY staff member in Switch too and it happens at once
  const fixedFrom = isSwitch && !isManager   // everyone else switches only their own leads
  const { stages } = useLeadStages()
  const openStages = (stages ?? []).filter((s) => s.type === 'open')

  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [targets, setTargets] = useState<{ id: number; name: string }[]>([])
  const [from, setFrom] = useState('')
  const [stage, setStage] = useState('all')
  const [q, setQ] = useState('')
  const [cands, setCands] = useState<HandoverCandidate[]>([])
  const [byStage, setByStage] = useState<Record<string, number>>({})
  const [loading, setLoading] = useState(false)
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [to, setTo] = useState('')
  const [reason, setReason] = useState(isSwitch || mode === 'assignment' ? '' : 'admin_decision')
  const [endsOn, setEndsOn] = useState(plusDays(3))
  const [moveLead, setMoveLead] = useState(true)
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState<{ message: string; skipped: { lead_id: number; why: string }[] } | null>(null)

  useEffect(() => {
    if (!open) return
    leadSwitchApi.staffOptions().then((r) => setStaff(r.data.data ?? [])).catch(() => {})
    leadSwitchApi.targets().then((r) => setTargets(r.data.data ?? [])).catch(() => {})
    if (fixedFrom && me?.id) setFrom(String(me.id))
    if (isSwitch && isManager && me?.id) setFrom((f) => f || String(me.id))
    setPicked(new Set()); setResult(null); setTo(''); setStage('all'); setQ('')
  }, [open, isSwitch, fixedFrom, isManager, me?.id])

  const loadLeads = useCallback(() => {
    if (!open || !from) { setCands([]); setByStage({}); return }
    setLoading(true)
    const req = isSwitch
      ? leadApi.list({ assigned_to: +from, open: 1, per_page: 100, search: q.trim() || undefined, stage: stage === 'all' ? undefined : stage }).then((r) => {
          const rows: any[] = r.data?.data ?? []
          setCands(rows.map((l) => ({ id: l.id, name: l.contact?.name || l.contact?.phone || `Lead #${l.id}`, phone: l.contact?.phone ?? null, stage: l.stage, open_tasks: 0, next_follow_up_at: l.next_follow_up_at ?? null, created_at: l.created_at })))
          setByStage({})
        })
      : leadHandoverApi.candidates({ from_user_id: +from, stage, q: q.trim() || undefined }).then((r) => { setCands(r.data.data); setByStage(r.data.by_stage ?? {}) })
    req.catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [open, from, stage, q, isSwitch])
  useEffect(() => { loadLeads() }, [loadLeads])

  const toOptions = useMemo(() => (isSwitch && !isManager ? targets : staff).filter((s) => String(s.id) !== from), [isSwitch, isManager, targets, staff, from])
  const allPicked = cands.length > 0 && cands.every((c) => picked.has(c.id))
  const toggle = (id: number) => setPicked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n })
  const nameOf = (id: string, list = staff) => list.find((s) => String(s.id) === id)?.name ?? '—'
  const tasks = cands.filter((c) => picked.has(c.id)).reduce((a, c) => a + c.open_tasks, 0)
  const ready = picked.size > 0 && !!to && (!isSwitch || reason.trim().length > 0)

  const run = async () => {
    if (!ready) return
    const ids = [...picked]
    const what = mode === 'temporary' ? `temporarily until ${endsOn}${moveLead ? '' : ' (follow-ups only)'}` : mode === 'switch' ? (isManager && me?.id && +from !== me.id ? 'now (you approve it as a manager)' : 'as a switch request') : 'now'
    if (!(await confirmDialog(`${copy.verb} ${ids.length} lead(s) from ${nameOf(from)} to ${nameOf(to, isSwitch ? targets : staff)} ${what}?${mode === 'switch' ? '' : `\n\n${tasks} open follow-up(s) / task(s) move with them and leave ${nameOf(from)}'s My Day.`}`))) return
    setBusy(true); setResult(null)
    try {
      let message = ''; let skipped: { lead_id: number; why: string }[] = []
      if (mode === 'permanent' || mode === 'temporary') {
        const { data } = await leadHandoverApi.bulk({ lead_ids: ids, to_user_id: +to, type: mode, ends_on: mode === 'temporary' ? endsOn : undefined, reason, move_lead: mode === 'temporary' ? moveLead : true })
        message = data.message; skipped = data.skipped
      } else if (mode === 'assignment') {
        const { data } = await leadAssignmentApi.transferBulk(ids, +to, reason.trim() || undefined); message = data.message; skipped = data.skipped
      } else if (mode === 'reassign') {
        const { data } = await leadApi.bulkAssign(ids, [+to]); message = data.message
      } else {
        const { data } = await leadSwitchApi.request({ lead_ids: ids, to_user_id: +to, reason: reason.trim(), ...(me?.id && +from !== me.id ? { from_user_id: +from } : {}) }); message = data.message
      }
      toast.success(message); setResult({ message, skipped }); setPicked(new Set()); loadLeads(); onDone()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  return (
    <Drawer open={open} onClose={onClose} title={copy.title} size="xl">
      <div className="space-y-4 text-sm">
        <p className="text-gray-500">{copy.hint}</p>

        <section className="space-y-2">
          <h3 className="text-xs font-semibold uppercase tracking-wide text-gray-500">1 · From — pick the leads</h3>
          <div className="grid grid-cols-2 gap-2">
            {fixedFrom
              ? <div className="input flex items-center bg-gray-50 text-gray-700">{me?.name ?? 'You'} <span className="ml-1 text-xs text-gray-400">(your leads)</span></div>
              : <select className="input" value={from} onChange={(e) => { setFrom(e.target.value); setStage('all'); setPicked(new Set()) }}><option value="">From staff…</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>}
            <select className="input" value={stage} onChange={(e) => setStage(e.target.value)} disabled={!from}>
              <option value="all">All statuses{!isSwitch ? ` (${Object.values(byStage).reduce((a, b) => a + Number(b), 0)})` : ''}</option>
              {openStages.map((s) => <option key={s.key} value={s.key}>{s.label}{!isSwitch ? ` (${byStage[s.key] ?? 0})` : ''}</option>)}
            </select>
            <input className="input col-span-2" placeholder="Search name / phone…" value={q} onChange={(e) => setQ(e.target.value)} disabled={!from} />
          </div>
          {!from ? <p className="py-4 text-center text-gray-400">Choose who the leads are with.</p> : loading ? <div className="flex justify-center py-6"><Spinner /></div> : cands.length === 0 ? <EmptyState icon="🎯" title="No open leads for this filter" /> : (
            <>
              <div className="flex flex-wrap items-center gap-3">
                <label className="inline-flex items-center gap-2"><input type="checkbox" checked={allPicked} onChange={() => setPicked(allPicked ? new Set() : new Set(cands.map((c) => c.id)))} /> Select all {cands.length}</label>
                <span className="font-medium text-indigo-700">{picked.size} selected{!isSwitch && picked.size ? ` · ${tasks} follow-up(s)/task(s) move too` : ''}</span>
                {picked.size > 0 && <button className="text-xs text-gray-500 hover:underline" onClick={() => setPicked(new Set())}>Clear</button>}
              </div>
              <div className="max-h-72 overflow-auto rounded-lg border border-gray-100">
                <table className="w-full text-xs">
                  <thead className="sticky top-0 bg-gray-50 text-left text-gray-500"><tr><th className="w-8 p-2" /><th className="p-2">Lead</th><th className="p-2">Status</th><th className="p-2">Next follow-up</th></tr></thead>
                  <tbody className="divide-y divide-gray-50">
                    {cands.map((c) => (
                      <tr key={c.id} className={`cursor-pointer hover:bg-gray-50 ${picked.has(c.id) ? 'bg-indigo-50/50' : ''}`} onClick={() => toggle(c.id)}>
                        <td className="p-2"><input type="checkbox" checked={picked.has(c.id)} onChange={() => toggle(c.id)} onClick={(e) => e.stopPropagation()} /></td>
                        <td className="p-2"><span className="font-medium text-gray-900">{c.name}</span>{c.phone && <span className="ml-2 text-gray-400">{c.phone}</span>}</td>
                        <td className="p-2"><span className={`badge ${stageConfig[c.stage]?.badge ?? 'badge-gray'}`}>{stageConfig[c.stage]?.label ?? c.stage}</span></td>
                        <td className="p-2">{c.next_follow_up_at ? <span className={`rounded-full px-1.5 py-0.5 font-medium ${followTone(c.next_follow_up_at)}`}>{when(c.next_follow_up_at)}</span> : <span className="text-gray-300">—</span>}</td>
                      </tr>))}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </section>

        <section className="space-y-2">
          <h3 className="text-xs font-semibold uppercase tracking-wide text-gray-500">2 · To — who takes them</h3>
          <div className="grid grid-cols-2 gap-2">
            <select className="input" value={to} onChange={(e) => setTo(e.target.value)}><option value="">To staff…</option>{toOptions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
            {(mode === 'permanent' || mode === 'temporary') && <select className="input" value={reason} onChange={(e) => setReason(e.target.value)}>{Object.entries(HANDOVER_REASONS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select>}
            {mode === 'temporary' && <input type="date" className="input" min={plusDays(0)} value={endsOn} onChange={(e) => setEndsOn(e.target.value)} aria-label="Cover ends on" />}
          </div>
          {mode === 'temporary' && <label className="inline-flex items-center gap-2 text-gray-600"><input type="checkbox" checked={moveLead} onChange={(e) => setMoveLead(e.target.checked)} /> Move the lead too <span className="text-xs text-gray-400">(untick: only follow-ups go)</span></label>}
          {(mode === 'assignment' || mode === 'switch') && <input className="input w-full" placeholder={isSwitch ? 'Reason (required)' : 'Reason (optional)'} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />}
        </section>

        <div className="flex items-center gap-3">
          <Button onClick={run} loading={busy} disabled={!ready}>{copy.verb} {picked.size || ''} selected…</Button>
          {!ready && <span className="text-xs text-gray-400">{picked.size === 0 ? 'Tick some leads, ' : ''}{!to ? 'choose who takes them' : ''}{isSwitch && !reason.trim() ? ', give a reason' : ''}.</span>}
        </div>
        {result && (
          <div className="rounded-lg border border-green-200 bg-green-50 p-3 text-green-800">{result.message}
            {result.skipped.length > 0 && <ul className="mt-1 list-disc pl-5 text-xs text-amber-700">{result.skipped.slice(0, 5).map((s) => <li key={s.lead_id}>Lead #{s.lead_id}: {s.why}</li>)}</ul>}</div>
        )}
      </div>
    </Drawer>
  )
}
