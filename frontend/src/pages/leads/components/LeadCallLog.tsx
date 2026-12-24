// "Log a call" on a lead — the data behind the daily sales-activity monitor (new-lead calls vs follow-up calls, conversions).
import { useCallback, useEffect, useRef, useState } from 'react'
import toast from 'react-hot-toast'
import { leadActivityApi } from '@/api'
import { api } from '@/api/client'
import { useLeadPriorities } from '@/hooks/useLeadPriorities'
import { Button } from '@/components/ui'
import { usePermission } from '@/store'
import { fmt, getError, priorityConfig } from '@/utils'

type Act = { id: number; kind: string; outcome: string | null; first: boolean; duration_seconds: number | null; notes: string | null; next_follow_up_at: string | null; happened_at: string; by: string | null }

const KINDS = [['call', '📞 Call'], ['whatsapp', '🟢 WhatsApp'], ['email', '✉️ Email'], ['meeting', '🤝 Meeting'], ['visit', '🏢 Visit'], ['note', '🗒️ Note'], ['other', '📝 Other']] as const
// The outcome choices (and whether "minutes" applies) follow what kind of contact it was — the same few values, worded for the kind.
const OUTCOME_LABELS: Record<string, Record<string, string>> = {
  call:    { connected: 'Spoke to them', interested: 'Interested', callback: 'Asked to call back', not_interested: 'Not interested', not_reachable: 'Not reachable / no answer', wrong_number: 'Wrong number' },
  message: { connected: 'Replied', interested: 'Interested', callback: 'Asked to message later', not_interested: 'Not interested', not_reachable: 'No reply', wrong_number: 'Wrong number' },
  whatsapp: { connected: 'Replied', interested: 'Interested', callback: 'Asked to message later', not_interested: 'Not interested', not_reachable: 'No reply', wrong_number: 'Wrong number' },
  email:   { connected: 'Replied', interested: 'Interested', callback: 'Asked to write later', not_interested: 'Not interested', not_reachable: 'No reply / bounced' },
  note:    { connected: 'Noted' },
  meeting: { connected: 'Met them', interested: 'Interested', callback: 'Asked to reschedule', not_interested: 'Not interested', not_reachable: 'No-show' },
  visit:   { connected: 'Visited / met', interested: 'Interested', callback: 'Asked to come later', not_interested: 'Not interested', not_reachable: 'Not found / closed' },
  other:   { connected: 'Done', interested: 'Interested', not_interested: 'Not interested' },
}
const MINUTES_LABEL: Record<string, string> = { call: 'Minutes on call', meeting: 'Minutes in meeting', visit: 'Minutes spent' }   // message / other: no minutes
const outcomesFor = (kind: string, only?: string[]): [string, string][] =>
  Object.entries(OUTCOME_LABELS[kind] ?? OUTCOME_LABELS.call).filter(([k]) => !only || only.includes(k))
const ALL_LABELS = Object.values(OUTCOME_LABELS).reduce((a, m) => ({ ...a, ...m }), {} as Record<string, string>)
const outcomeLabel = (o: string | null) => (o ? ALL_LABELS[o] ?? o : '')

/** `callSignal` goes up by one each time the staff taps "Phone call" on the lead: the form scrolls into view as a call, ready to log how it went. */
/**
 * `stage` = the pipeline step being moved to (set when this form opens from a tap on the pipeline): saving logs the call AND moves the lead
 * there, so the stage is never picked a second time. Without it the lead keeps its stage (a booked call-back moves it to Follow-up).
 * `compact` drops the lead cost and the call history (the popup).
 * `mode` shapes the popup's form for the stage: contact (kind, outcome, minutes), followup (next date required), lost (reason), reopen (just why it goes back).
 */
export default function LeadCallLog({ leadId, cost, onChanged, callSignal = 0, stage, stageLabel, compact, mode, onSaved }: { leadId: number; cost?: string | number | null; onChanged?: () => void; callSignal?: number; stage?: string; stageLabel?: string; compact?: boolean; mode?: 'contact' | 'followup' | 'lost' | 'reopen'; onSaved?: (r: { stage: string }) => void }) {
  const root = useRef<HTMLDivElement>(null)
  const outcomeRef = useRef<HTMLSelectElement>(null)
  const [justCalled, setJustCalled] = useState(false)
  const canCost = usePermission('leads.manage')
  const [rows, setRows] = useState<Act[]>([])
  const { keys: PRIORITIES } = useLeadPriorities()
  const [f, setF] = useState({ kind: 'call', outcome: '', minutes: '', notes: '', next: '', priority: 'medium' })
  const [openFollowUp, setOpenFollowUp] = useState<{ due_at: string | null; description: string | null } | null>(null)   // the lead's live follow-up task, if any
  const [closeFu, setCloseFu] = useState<'' | 'yes' | 'no'>('')   // going back a stage with a live follow-up: close it or keep it — asked, never assumed
  const stageNow = stage ?? ''
  const quiet = mode === 'lost' || mode === 'reopen'            // closing / sending back is not a call — it must not count in the calls numbers
  const showKind = !quiet && mode !== 'followup'
  const showOutcome = mode !== 'reopen'
  const showMinutes = !quiet && mode !== 'followup' && !!MINUTES_LABEL[f.kind]
  // the lead's follow-up has its own card beside this one, and the lead cost is set when it converts — so the plain log asks for neither;
  // the Follow up step (a date is the point of it, required) and the Contacted step (optional) show the next-follow-up date
  const showNext = mode === 'followup' || mode === 'contact'
  const outcomeOpts = outcomesFor(quiet || mode === 'followup' ? 'call' : f.kind, mode === 'lost' ? ['not_interested', 'wrong_number', 'not_reachable'] : mode === 'followup' ? ['callback', 'interested', 'not_reachable'] : undefined)
  const [busy, setBusy] = useState(false)
  const [costVal, setCostVal] = useState(cost == null ? '' : String(cost))

  useEffect(() => {
    if (!callSignal) return
    setF(x => ({ ...x, kind: 'call' })); setJustCalled(true)
    root.current?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    const t = setTimeout(() => outcomeRef.current?.focus({ preventScroll: true }), 400)
    return () => clearTimeout(t)
  }, [callSignal])

  const load = useCallback(() => { leadActivityApi.list(leadId).then(r => setRows(r.data.data ?? [])).catch(() => {}) }, [leadId])
  useEffect(() => { load() }, [load])
  useEffect(() => {
    api.get('/crm/tasks', { params: { tab: 'followup', lead_id: leadId, status: 'open' } }).then((r) => setOpenFollowUp((r.data.data ?? [])[0] ?? null)).catch(() => setOpenFollowUp(null))
  }, [leadId])
  useEffect(() => { setCostVal(cost == null ? '' : String(cost)) }, [cost])

  const save = async () => {
    if ((mode === 'lost' || stageNow === 'lost') && !f.notes.trim()) { toast.error('Write in the notes why this lead is being closed as lost.'); return }
    if (mode === 'reopen' && !f.notes.trim()) { toast.error('Write in the notes why this lead is going back a stage.'); return }
    if (mode === 'reopen' && openFollowUp && !closeFu) { toast.error('Choose whether to close the pending follow-up or keep it.'); return }
    if (mode === 'followup' && !f.next) { toast.error('Pick the next follow-up date.'); return }
    setBusy(true)
    try {
      const res = await leadActivityApi.log(leadId, {
        kind: quiet ? 'other' : f.kind, outcome: f.outcome || undefined, notes: f.notes || undefined, stage: stageNow || undefined,
        duration_seconds: showMinutes && f.minutes ? Math.round(Number(f.minutes) * 60) : undefined,
        close_followups: mode === 'reopen' && openFollowUp ? closeFu === 'yes' : undefined,
        next_follow_up_at: f.next || undefined,   // as picked — see LeadFollowUps priority: f.next ? f.priority : undefined,
      })
      toast.success(stageNow ? `Moved to ${stageLabel ?? stageNow}.` : 'Logged.')
      const gone: { due_at: string | null; note: string | null }[] = res.data?.cancelled ?? []
      if (gone.length) toast(`⚠️ The earlier follow-up${gone.length > 1 ? 's were' : ' was'} cancelled: ${gone.map((g) => `${g.due_at ? fmt.date(g.due_at) : 'no date'}${g.note ? ` — “${g.note}”` : ''}`).join('; ')}`, { duration: 7000 })
      setCloseFu(''); setJustCalled(false); setF({ kind: 'call', outcome: '', minutes: '', notes: '', next: '', priority: f.priority }); load(); onChanged?.()
      api.get('/crm/tasks', { params: { tab: 'followup', lead_id: leadId, status: 'open' } }).then((r) => setOpenFollowUp((r.data.data ?? [])[0] ?? null)).catch(() => undefined)
      onSaved?.({ stage: res.data?.data?.stage ?? stageNow })
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const saveCost = async () => {
    try { await leadActivityApi.setCost(leadId, costVal === '' ? null : Number(costVal)); toast.success('Lead cost saved.'); onChanged?.() } catch (e) { toast.error(getError(e)) }
  }

  const sel = 'border border-gray-300 rounded-lg px-2 py-1.5 text-sm bg-white'
  return (
    <div ref={root} className={`card p-5 space-y-4 transition-shadow ${justCalled ? 'ring-2 ring-green-400' : ''}`}>
      {justCalled && <p className="rounded-lg bg-green-50 px-3 py-2 text-xs text-green-800">📞 Call started — when you're done, note how it went and save it here.</p>}
      <div className="flex items-center justify-between gap-3 flex-wrap">
        <p className="text-sm font-semibold text-gray-800">{mode ? 'Log it' : 'Log a call'}</p>
        {false && canCost && !compact && (
          <label className="flex items-center gap-2 text-xs text-gray-500" title="What this lead cost to get (ad spend etc.). Used for cost per converted lead.">
            Lead cost ₹
            <input type="number" min={0} className="w-24 border border-gray-300 rounded-lg px-2 py-1 text-sm" value={costVal} onChange={e => setCostVal(e.target.value)} onBlur={saveCost} placeholder="default" />
          </label>
        )}
      </div>
      <div className={`grid gap-2 ${[showKind, showOutcome, showMinutes].filter(Boolean).length >= 3 ? 'grid-cols-3' : 'grid-cols-2'}`}>
        {showKind && <select className={sel} value={f.kind} onChange={e => setF({ ...f, kind: e.target.value, outcome: outcomesFor(e.target.value).some(([k]) => k === f.outcome) ? f.outcome : '', minutes: MINUTES_LABEL[e.target.value] ? f.minutes : '' })}>{KINDS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>}
        {showOutcome && (
          <select ref={outcomeRef} className={sel} value={f.outcome} onChange={e => setF({ ...f, outcome: e.target.value })}>
            <option value="">{mode === 'lost' ? '— why lost? —' : '— outcome —'}</option>
            {outcomeOpts.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </select>
        )}
        {showMinutes && <input type="number" min={0} step="0.5" className={sel} placeholder={MINUTES_LABEL[f.kind]} value={f.minutes} onChange={e => setF({ ...f, minutes: e.target.value })} />}
      </div>
      <textarea className="textarea w-full" rows={2} placeholder={mode === 'reopen' ? 'Why is this lead going back a stage? (required)' : mode === 'lost' ? 'Why is it lost? (required — saved as the reason)' : mode === 'followup' ? 'What should the follow-up cover?' : 'What was discussed?'} value={f.notes} onChange={e => setF({ ...f, notes: e.target.value })} />
      {mode === 'reopen' && openFollowUp && (
        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 space-y-1.5" data-testid="rollback-followup-ask">
          <p>⚠️ This lead has a pending follow-up{openFollowUp.due_at ? ` on ${fmt.date(openFollowUp.due_at)}` : ''}{openFollowUp.description ? ` (“${openFollowUp.description}”)` : ''}. Close it as the lead goes back?</p>
          <label className="flex items-center gap-2 cursor-pointer"><input type="radio" name="closeFu" checked={closeFu === 'yes'} onChange={() => setCloseFu('yes')} />Yes — close the pending follow-up(s)</label>
          <label className="flex items-center gap-2 cursor-pointer"><input type="radio" name="closeFu" checked={closeFu === 'no'} onChange={() => setCloseFu('no')} />No — keep them</label>
        </div>
      )}
      {showNext && f.next && openFollowUp && (
        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" data-testid="followup-warning">
          ⚠️ This lead already has a follow-up{openFollowUp.due_at ? ` on ${fmt.date(openFollowUp.due_at)}` : ''}{openFollowUp.description ? ` (“${openFollowUp.description}”)` : ''}.
          Saving this next follow-up will <b>cancel</b> it — a lead keeps one live follow-up.
        </div>
      )}
      <div className="flex items-end gap-3 flex-wrap">
        {showNext && <label className="text-xs text-gray-500">{mode === 'followup' ? 'Follow-up date & time (required)' : 'Next follow-up (optional)'}
          <input type="datetime-local" className={`block mt-1 ${sel}`} value={f.next} onChange={e => setF({ ...f, next: e.target.value })} />
        </label>}
        {showNext && f.next && (
          <label className="text-xs text-gray-500">Priority
            <select className={`block mt-1 ${sel}`} value={f.priority} onChange={e => setF({ ...f, priority: e.target.value })}>{PRIORITIES.map(k => <option key={k} value={k}>{priorityConfig[k].label}</option>)}</select>
          </label>
        )}
        <Button onClick={save} loading={busy} disabled={!stageNow && !f.outcome && !f.notes && f.kind === 'call'}>{stageNow ? `Save & move to ${stageLabel ?? stageNow}` : 'Save'}</Button>
        <span className="text-[11px] text-gray-400">The first one on a lead counts as a new-lead call; later ones are follow-ups.</span>
      </div>
      {rows.length > 0 && !compact && (
        <div className="max-h-64 overflow-y-auto divide-y divide-gray-50 border-t border-gray-100 pt-2">
          {rows.map(a => (
            <div key={a.id} className="py-2 text-xs flex gap-3">
              <span className="w-24 text-gray-400 shrink-0">{fmt.relative(a.happened_at)}</span>
              <span className="flex-1 text-gray-700">
                <b>{KINDS.find(k => k[0] === a.kind)?.[1] ?? a.kind}</b>{a.first && <span className="ml-1 rounded bg-indigo-50 text-indigo-700 px-1.5">new-lead call</span>}
                {a.outcome && <> · {outcomeLabel(a.outcome)}</>}{a.duration_seconds ? <> · {Math.round(a.duration_seconds / 60)} min</> : null}
                {a.notes && <span className="block text-gray-500 whitespace-pre-wrap">{a.notes}</span>}
                {a.next_follow_up_at && <span className="block text-amber-600">Follow up: {new Date(a.next_follow_up_at).toLocaleString()}</span>}
              </span>
              {a.by && <span className="text-gray-400">{a.by}</span>}
            </div>
          ))}
        </div>
      )}
    </div>
  )
}
