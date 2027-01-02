import { Link } from 'react-router-dom'
import { useCallback, useEffect, useState } from 'react'
import { leadAssignmentApi, staffApi } from '@/api'
import { getError } from '@/utils'
import { useAssignMethods } from '@/store'
import StaffScopePicker, { needsStaff, type StaffOpt, type StaffScope } from './components/StaffScopePicker'
import toast from 'react-hot-toast'
import RoutingRulesPanel from './components/RoutingRulesPanel'
import AutoAssignRunsPanel from './components/AutoAssignRunsPanel'
import NotAttendedPanel from './components/NotAttendedPanel'
import EligibleStaffPanel from './components/EligibleStaffPanel'
import LeadSourcesPanel from './components/LeadSourcesPanel'
import LeadSheetPanel from './components/LeadSheetPanel'
import VerticalTabs, { type VTab } from '@/components/layout/VerticalTabs'
import { PageSkeleton } from '@/components/ui'


type Rule = Record<string, any>

/** The Weighted algorithm's factors. A factor whose box is unticked has weight 0 and is not considered at all. */
const PEOPLE_FACTORS = [['weight_availability', 'Availability', 'Who is online and free right now'], ['weight_max_leads', 'Capacity', 'Who has room under their lead limit'], ['weight_performance', 'Performance', 'Who converts more of their leads'], ['weight_workload', 'Workload', 'Who holds fewer leads']] as const
const TIME_FACTORS = [['weight_response', 'Reply speed', 'Who usually replies fastest (their average first-reply time)'], ['weight_idle', 'Idle time', 'Who has waited longest since their last lead, so everyone gets a fair turn']] as const
const WEIGHT_KEYS = [...PEOPLE_FACTORS, ...TIME_FACTORS].map(f => f[0]) as readonly string[]
/** Notification mode: choose one. Each option says exactly what it does. ('hybrid' is an older saved value that behaves like 'notify one at a time'.) */
const NOTIFY_MODES = [
  { key: 'uber', plan: 'uber', title: 'Notify one at a time', what: 'The top pick is asked first. If they decline, or do not answer in the accept time, the lead moves to the next best agent.', facts: ['Notifies the agent', 'Agent must Accept or Decline', 'Moves to the next agent after a decline or the accept time'] },
  { key: 'auto', plan: 'auto', title: 'Assign directly and notify', what: 'The top pick gets the lead straight away, with no accept step, and is told about it.', facts: ['Notifies the agent', 'No accept step: assigned at once'] },
  { key: 'silent', plan: 'auto', title: 'Assign directly, tell nobody', what: 'The top pick gets the lead straight away and nobody is notified. They find it in their leads.', facts: ['No notification', 'No accept step: assigned at once'] },
] as const

/** How long the top scorer gets to accept before the lead moves on. */
const ACCEPT_CHOICES = [[30, '30 seconds'], [60, '1 minute'], [120, '2 minutes'], [300, '5 minutes'], [600, '10 minutes']] as const

export default function AssignmentRulesPage() {
  const allowedMethods = useAssignMethods()   // which assignment modes the plan includes
  const can = (m: string) => allowedMethods.includes(m)
  const [rule, setRule] = useState<Rule | null>(null)
  const [saving, setSaving] = useState(false)
  const [running, setRunning] = useState(false)
  const [savedTick, setSavedTick] = useState(0)   // bumps on every save so the live eligible list re-evaluates at once
  type RunCondition = { name: string; ok: boolean; detail: string }
  type RunResult = { at: Date; message: string; routed: number; found: number; durationMs: number; conditions: RunCondition[] }
  const [lastRun, setLastRun] = useState<RunResult | null>(null)   // what the last Run now did, with each condition met or not
  const [staffList, setStaffList] = useState<StaffOpt[]>([])
  useEffect(() => { staffApi.performance().then(r => setStaffList(r.data.performance ?? [])).catch(() => {}) }, [])

  const load = useCallback(async () => {
    const r = await leadAssignmentApi.getRule()
    setRule(r.data?.data ?? r.data)
  }, [])
  useEffect(() => { load() }, [load])

  const set = (k: string, v: unknown) => setRule(r => ({ ...r, [k]: v }))

  /** Tick or untick one weighted-algorithm factor: the ticked ones share 100% (steps of 5), an unticked one has weight 0 and is not considered. */
  const toggleFactor = (k: string, checked: boolean) => setRule(r => {
    const ticked = WEIGHT_KEYS.filter(x => x === k ? checked : (Number(r?.[x]) || 0) > 0)
    if (ticked.length === 0) { toast.error('Keep at least one factor ticked'); return r }
    const base = Math.floor(100 / ticked.length / 5) * 5
    const next: Record<string, number> = {}
    WEIGHT_KEYS.forEach(x => { next[x] = ticked.includes(x) ? base : 0 })
    next[ticked[0]] += 100 - base * ticked.length
    return { ...r, ...next }
  })

  const totalWeight = WEIGHT_KEYS.reduce((n, k) => n + (Number(rule?.[k]) || 0), 0)
  const weightsOk = rule?.strategy !== 'algorithm' || totalWeight === 100
  const scope: StaffScope = (rule?.staff_scope ?? 'all') as StaffScope
  const staffOk = !needsStaff(scope) || (rule?.staff_ids ?? []).length > 0

  const save = async () => {
    if (!rule) return
    setSaving(true)
    try {
      await leadAssignmentApi.saveRule(rule)
      toast.success('Assignment rules saved')
      setSavedTick(t => t + 1)
      load()
    } catch (e) { toast.error(getError(e)) }
    finally { setSaving(false) }
  }

  const runNow = async () => {
    setRunning(true)
    try {
      const r = await leadAssignmentApi.runNow()
      const d = r.data ?? {}
      setLastRun({ at: new Date(), message: d.message ?? 'Auto-assign run finished', routed: d.routed ?? 0, found: d.found ?? 0, durationMs: d.duration_ms ?? 0, conditions: d.conditions ?? [] })
      toast.success(`${d.routed ?? 0} lead(s) routed${d.found === 0 ? ((d.skipped_off_source ?? 0) > 0 ? ` — ${d.skipped_off_source} unassigned lead(s) are from switched-off sources, skipped on purpose` : ' — nothing was waiting') : ''} · ${d.duration_ms ?? 0} ms`)
      setRule((cur: Rule | null) => ({ ...cur, ...r.data?.data }))
    } catch (e) { toast.error(getError(e)) }
    finally { setRunning(false) }
  }

  if (!rule) return <PageSkeleton />

  const card = 'bg-white rounded-xl border border-gray-200 p-6 space-y-4'
  const input = 'w-full border border-gray-300 rounded-lg px-3 py-2 text-sm'

  const autoOn = rule.auto_assign_enabled !== false   // no saved value = the default, on
  const algo = (rule.strategy ?? 'algorithm') === 'algorithm'
  const notifying = rule.notification_mode === 'uber' || rule.notification_mode === 'hybrid'
  const tabs: VTab[] = [
    { id: 'routing',    icon: '🧭', label: 'Routing',                   desc: 'How the next lead picks its staff member' },
    { id: 'not-attended', icon: '⏰', label: 'Not attended leads', desc: 'Take leads back from staff who do not pick them up — new, transferred and missed' },
    { id: 'eligible',   icon: '✅', label: 'Eligible staff (live)',     desc: 'Who can take the next lead now, and why others cannot' },
    { id: 'sources',    icon: '🔌', label: 'Lead sources',              desc: 'Switch incoming channels on or off' },
    { id: 'run-report', icon: '📋', label: 'Auto-assign report', desc: 'What each run placed, and why the rest were left' },
    { id: 'routing-rules', icon: '🎯', label: 'Category & campaign routing', desc: 'Send chosen leads only to chosen staff' },
    { id: 'weights',    icon: '⚖️', label: 'Algorithm weights',         desc: 'How agents are scored', hidden: !algo, badge: totalWeight === 100 ? undefined : '⚠' },
    { id: 'sla',        icon: '⏱️', label: 'Response SLA & AI handoff', desc: 'Reply time limits and when AI takes over' },
    { id: 'notify',     icon: '🔔', label: 'Notification settings',     desc: 'Gaps, timeouts and how many staff to try', hidden: !notifying },
    { id: 'duplicates', icon: '♻️', label: 'Duplicate handling',        desc: 'What happens when a lead comes in twice' },
  ]

  return (
    <div className="p-6 space-y-6">
      <div>
        <h1 className="text-xl font-bold text-gray-900">Assignment Rules</h1>
        <p className="text-sm text-gray-500 mt-1">How incoming leads are routed to staff</p>
      </div>

      <VerticalTabs tabs={tabs} defaultId="routing" backLabel="Assignment rules" showTitle={false}
        footer={(
          <div className="flex items-center justify-end gap-3">
            {!weightsOk && <span className="text-xs text-red-500">Algorithm weights must total 100%.</span>}
            {!staffOk && <span className="text-xs text-red-500">Pick at least one employee.</span>}
            <button onClick={save} disabled={saving || !weightsOk || !staffOk}
              className="px-8 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium disabled:opacity-50">
              {saving ? 'Saving…' : 'Save Rules'}
            </button>
          </div>
        )}>
        {(id) => (
          <>
            {id === 'routing' && (
      <section className={card}>
        <h2 className="font-semibold text-gray-800">Routing</h2>
        <p className="text-sm text-gray-500">How the next lead picks its staff member. Everything below follows exactly what is ticked.</p>

        {/* 1 · master switch */}
        <label className="flex items-start gap-2 rounded-lg border border-gray-200 p-3 text-sm">
          <input type="checkbox" className="mt-0.5" checked={autoOn} disabled={!can('algorithm') && !can('round_robin') && !can('uber') && !can('auto')} onChange={e => set('auto_assign_enabled', e.target.checked)} />
          <span><b>Auto-assign new leads</b>{!can('algorithm') && !can('round_robin') && !can('uber') && !can('auto') ? ' (not in your plan — leads are assigned manually)' : ''}
            <span className="block text-xs text-gray-500">Ticked: new leads are assigned by the rules below. Unticked: nothing is assigned and nobody is notified; staff pick leads up by hand.</span></span>
        </label>
        {!autoOn && <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">Auto-assign is off, so new leads are not assigned and no staff are notified or offered AI chats. The settings below apply only when it is on.</p>}

        <fieldset disabled={!autoOn} className="space-y-4 disabled:opacity-60">
          {/* 2 · who can receive */}
          <div className="rounded-lg border border-gray-200 p-4">
            <StaffScopePicker scope={scope} staffIds={rule.staff_ids ?? []} staff={staffList}
              onChange={(sc, ids) => setRule(r => ({ ...r, staff_scope: sc, staff_ids: ids }))} />
            <p className="mt-2 text-xs text-gray-400">This is the default pool. A Category &amp; campaign routing rule that matches a lead uses its own staff choice instead.</p>
          </div>

          {/* 3 · method, with its tick-box conditions */}
          <div className="space-y-2">
            <p className="text-sm font-medium text-gray-800">Routing method <span className="font-normal text-gray-400">(choose one, then tick its conditions)</span></p>
            {(['algorithm', 'round_robin'] as const).map(m => {
              const picked = (rule.strategy ?? 'algorithm') === m
              return (
                <div key={m} className={`rounded-lg border p-3 ${picked ? 'border-brand-300 bg-brand-50/40' : 'border-gray-200'}`}>
                  <label className={`flex items-start gap-2 text-sm ${can(m) ? 'cursor-pointer' : 'cursor-not-allowed opacity-50'}`} title={can(m) ? undefined : 'Not included in your plan'}>
                    <input type="radio" name="strategy" disabled={!can(m)} checked={picked} onChange={() => set('strategy', m)} className="mt-0.5" />
                    <span>{m === 'algorithm'
                      ? <><b>Weighted algorithm</b> — score every agent on the ticked conditions and offer the lead to the top scorer first</>
                      : <><b>Simple round robin</b> — take turns, using the ticked conditions to decide whose turn it is</>}</span>
                  </label>
                  {picked && m === 'algorithm' && (
                    <div className="mt-2 ml-6 space-y-2">
                      <p className="text-xs text-gray-500">Tick the conditions that count (the ticked ones share 100%; tune the shares in the <b>Algorithm weights</b> tab):</p>
                      <div className="grid gap-1.5 sm:grid-cols-2">
                        {[...PEOPLE_FACTORS, ...TIME_FACTORS].map(([k, label, hint]) => (
                          <label key={k} className="flex items-start gap-2 text-sm text-gray-700" title={hint}>
                            <input type="checkbox" className="mt-0.5" checked={(Number(rule[k]) || 0) > 0} onChange={e => toggleFactor(k, e.target.checked)} />
                            <span>{label} <span className="text-xs text-gray-400">{(TIME_FACTORS as readonly (readonly string[])[]).some(f => f[0] === k) ? '· time' : ''}</span></span>
                          </label>
                        ))}
                      </div>
                    </div>
                  )}
                  {picked && m === 'round_robin' && (
                    <div className="mt-2 ml-6 space-y-1.5">
                      <p className="text-xs text-gray-500">Tick the conditions that count:</p>
                      {([['rr_check_available', 'Available only — staff who are online / available'], ['rr_check_load', 'Least-loaded first — fewest leads today'], ['rr_check_idle', 'Longest idle next — the one who has waited longest']] as const).map(([k, label]) => (
                        <label key={k} className="flex items-center gap-2 text-sm text-gray-700">
                          <input type="checkbox" checked={rule[k] !== false && rule[k] !== 0} onChange={e => {
                            const on = (x: string) => rule[x] !== false && rule[x] !== 0
                            const stillTicked = (['rr_check_available', 'rr_check_load', 'rr_check_idle'] as const).filter(x => x === k ? e.target.checked : on(x)).length
                            if (stillTicked === 0) { toast.error('Keep at least one round robin condition ticked, or every lead would go to the same person'); return }
                            set(k, e.target.checked)
                          }} />{label}
                        </label>
                      ))}
                    </div>
                  )}
                </div>
              )
            })}
          </div>

          {/* rules for everyone */}
          <div className="rounded-lg border border-gray-200 p-3 space-y-1.5">
            <p className="text-sm font-medium text-gray-800">Rules for everyone <span className="font-normal text-gray-400">(tick any)</span></p>
            <label className="flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" className="mt-0.5" checked={rule.use_staff_weightage !== false && rule.use_staff_weightage !== 0} onChange={e => set('use_staff_weightage', e.target.checked)} />
              <span>Use staff weightage (1–10) — a weight-5 person is offered more leads than a weight-1 colleague</span></label>
            <label className="flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" className="mt-0.5" checked={(rule.duplicate_action ?? 'assign_same_staff') === 'assign_same_staff'} onChange={e => set('duplicate_action', e.target.checked ? 'assign_same_staff' : 'create_new')} />
              <span>Give a repeat customer to their previous agent — when that agent can still take it</span></label>
            <label className="flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" className="mt-0.5" checked={!!rule.same_number_same_staff} onChange={e => set('same_number_same_staff', e.target.checked)} />
              <span>Same number comes again — give it to the staff it was already shared with (priority). Off = normal assignment. Used when that staff can still take it, within the duplicate window.</span></label>
            <label className="flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" className="mt-0.5" checked={!rule.assign_outside_hours} onChange={e => set('assign_outside_hours', !e.target.checked)} />
              <span>Only assign inside working hours — a lead that arrives after hours waits (the AI agent engages) until the next working period. Run now and the Auto assign button ignore working hours.</span></label>
            <label className="flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" className="mt-0.5" checked={rule.skip_absent_staff !== false && rule.skip_absent_staff !== 0} onChange={e => set('skip_absent_staff', e.target.checked)} />
              <span>Skip people on leave or not clocked in — when HR auto-availability is on</span></label>
            <p className="text-xs text-gray-400">A person at their lead limit is always skipped.</p>
          </div>

          {/* 4 · notification mode, one radio */}
          <div className="space-y-2">
            <p className="text-sm font-medium text-gray-800">Notification mode <span className="font-normal text-gray-400">(choose one)</span></p>
            {NOTIFY_MODES.map(m => {
              const current = rule.notification_mode === 'hybrid' ? 'uber' : (rule.notification_mode ?? 'uber')
              const picked = current === m.key
              const allowed = can(m.plan)
              return (
                <label key={m.key} className={`flex items-start gap-2 rounded-lg border p-3 text-sm ${allowed ? 'cursor-pointer' : 'cursor-not-allowed opacity-50'} ${picked ? 'border-brand-300 bg-brand-50/40' : 'border-gray-200'}`} title={allowed ? undefined : 'Not included in your plan'}>
                  <input type="radio" name="notification_mode" disabled={!allowed} checked={picked} onChange={() => set('notification_mode', m.key)} className="mt-0.5" />
                  <span>
                    <b>{m.title}</b>{allowed ? '' : ' (not in your plan)'}
                    <span className="block text-xs text-gray-500">{m.what}</span>
                    <span className="mt-1 flex flex-wrap gap-1.5">{m.facts.map(f => <span key={f} className="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] text-gray-600">{f}</span>)}</span>
                  </span>
                </label>
              )
            })}
          </div>

          {notifying && (
            <div className="rounded-lg border border-gray-200 p-4 space-y-2">
              <p className="text-sm font-medium text-gray-800">⏱️ Accept time — how long the top scorer gets to accept</p>
              <p className="text-xs text-gray-500">If they do not accept or decline in this time, the lead moves on to the next best agent. Tick one.</p>
              <div className="flex flex-wrap gap-2">
                {ACCEPT_CHOICES.map(([secs, label]) => {
                  const picked = Number(rule.notification_timeout_seconds ?? 60) === secs
                  return (
                    <label key={secs} className={`flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm cursor-pointer ${picked ? 'border-brand-400 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-600'}`}>
                      <input type="checkbox" checked={picked} onChange={() => set('notification_timeout_seconds', secs)} />{label}
                    </label>
                  )
                })}
                {(() => {
                  const cur = Number(rule.notification_timeout_seconds ?? 60)
                  const custom = !ACCEPT_CHOICES.some(([secs]) => secs === cur)
                  return (
                    <label className={`flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm cursor-pointer ${custom ? 'border-brand-400 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-600'}`}>
                      <input type="checkbox" checked={custom} onChange={e => { if (e.target.checked) set('notification_timeout_seconds', 90) }} />Custom
                      {custom && <><input type="number" min={10} max={3600} className="w-20 rounded border border-gray-300 px-2 py-0.5 text-sm" value={cur} onChange={e => set('notification_timeout_seconds', Math.max(10, Number(e.target.value) || 10))} /><span className="text-xs">sec</span></>}
                    </label>
                  )
                })()}
              </div>
            </div>
          )}
        </fieldset>
        {rule.auto_assign_enabled && (
          <div className="rounded-lg border border-gray-200 bg-gray-50 p-4 space-y-3">
            <div>
              <p className="text-sm font-medium text-gray-800">⏱ When does auto-assign run? (cron)</p>
              <p className="text-xs text-gray-500">Waiting leads are routed through your Category &amp; campaign routing rules first, then the method above.</p>
            </div>
            <label className="block text-sm text-gray-600">Run mode
              <select className={`mt-1 ${input}`} value={rule.auto_assign_run_mode ?? 'instant'} onChange={e => set('auto_assign_run_mode', e.target.value)}>
                <option value="instant">Instantly — route each new lead as it arrives (cron sweeps every 5 min as a safety net)</option>
                <option value="scheduled">Scheduled — leads wait and the cron routes them in batches</option>
              </select>
            </label>
            {(rule.auto_assign_run_mode ?? 'instant') === 'scheduled' && (
              <div className="grid grid-cols-3 gap-3">
                <label className="text-sm text-gray-600">Run every (minutes)
                  <input type="number" min={1} max={1440} className={`mt-1 ${input}`} value={rule.auto_assign_interval_minutes ?? 15} onChange={e => set('auto_assign_interval_minutes', Number(e.target.value))} />
                </label>
                <label className="text-sm text-gray-600">Only run from (optional)
                  <input type="time" className={`mt-1 ${input}`} value={(rule.auto_assign_run_start ?? '').slice(0, 5)} onChange={e => set('auto_assign_run_start', e.target.value || null)} />
                </label>
                <label className="text-sm text-gray-600">Until (optional)
                  <input type="time" className={`mt-1 ${input}`} value={(rule.auto_assign_run_end ?? '').slice(0, 5)} onChange={e => set('auto_assign_run_end', e.target.value || null)} />
                </label>
              </div>
            )}
            <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
              🆕 Unassigned new leads today: <b>{rule.unassigned_today ?? 0}</b>
              <span className="mx-2 text-amber-300">|</span>
              📭 Unassigned leads in total: <b>{rule.unassigned_total ?? 0}</b>
              <Link to="/crm/leads?unassigned=1" className="ml-2 text-xs font-medium underline">View →</Link>
              {(rule.unassigned_off_source ?? 0) > 0 && (
                <p className="mt-1.5 text-xs text-amber-900">
                  ⏸️ <b>{rule.unassigned_off_source}</b> of these come from a lead source or account that is <b>switched off</b>, so auto-assign skips them on purpose (nothing is assigned and nobody is notified)
                  {Array.isArray(rule.unassigned_off_breakdown) && rule.unassigned_off_breakdown.length > 0 && <>: {rule.unassigned_off_breakdown.map((b: { source: string; account?: string | null; count: number }) => `${b.source}${b.account ? ` · ${b.account}` : ''}: ${b.count}`).join('; ')}</>}.
                  {' '}To assign them, switch that source on under <Link to="/crm/leads/assignment-rules?section=sources" className="font-medium underline">Lead Sources</Link>, or assign them by hand.
                </p>
              )}
            </div>
            <div className="flex items-center justify-between flex-wrap gap-2 text-xs text-gray-500">
              <span>
                Last run: {rule.auto_assign_last_run_at ? `${new Date(rule.auto_assign_last_run_at).toLocaleString()} · ${rule.auto_assign_last_run_count ?? 0} lead(s)` : 'never'}
                {rule.next_run_at && <> · Next run: ~{new Date(rule.next_run_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</>}
              </span>
              <button type="button" onClick={runNow} disabled={running} className="px-3 py-1.5 rounded-lg border border-gray-300 bg-white text-gray-700 text-xs font-medium disabled:opacity-50">
                {running ? 'Running…' : '▶ Run now'}
              </button>
            </div>
            <p className="text-xs text-gray-400">Save the rules first, then Run now uses the saved settings.</p>
            {lastRun && (
              <div className="rounded-lg border border-gray-200 bg-white p-3 text-xs space-y-2" data-testid="run-conditions">
                <div className="flex items-center justify-between flex-wrap gap-1">
                  <b className="text-gray-800">Last Run now · {lastRun.at.toLocaleTimeString()}</b>
                  <span className="text-gray-500">{lastRun.routed} routed of {lastRun.found} checked · {lastRun.durationMs} ms</span>
                </div>
                <ul className="space-y-1">
                  {lastRun.conditions.map((c) => (
                    <li key={c.name} className={`flex gap-2 rounded px-2 py-1 ${c.ok ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800'}`}>
                      <span aria-hidden>{c.ok ? '✅' : '❌'}</span>
                      <span><b>{c.name}</b> <span className="opacity-80">— {c.detail}</span></span>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </div>
        )}
      </section>
            )}
            {id === 'sources' && <><LeadSourcesPanel /><LeadSheetPanel /></>}
            {id === 'routing-rules' && <RoutingRulesPanel />}
            {id === 'run-report' && <AutoAssignRunsPanel />}
            {id === 'not-attended' && <NotAttendedPanel />}
            {id === 'eligible' && <EligibleStaffPanel refreshKey={savedTick} />}
            {id === 'weights' && algo && (
              <section className={card}>
          <div className="flex items-center justify-between">
            <h2 className="font-semibold text-gray-800">Algorithm weights</h2>
            <span className={`text-sm font-semibold ${totalWeight === 100 ? 'text-green-600' : 'text-red-500'}`}>Total {totalWeight}% {totalWeight === 100 ? '✅' : '⚠ must be 100'}</span>
          </div>
          <p className="text-xs text-gray-500">Tick the factors that decide who is offered the lead first, including the time-based ones. An unticked factor is not considered at all; the ticked ones share 100%.</p>
          {([['People', PEOPLE_FACTORS], ['Time', TIME_FACTORS]] as const).map(([group, factors]) => (
            <div key={group} className="space-y-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-400">{group === 'Time' ? '⏱️ Time-based factors' : '👤 People factors'}</p>
              {factors.map(([k, label, hint]) => {
                const on = (Number(rule[k]) || 0) > 0
                const toggle = (checked: boolean) => toggleFactor(k, checked)
                return (
                  <div key={k}>
                    <div className="flex justify-between text-sm mb-0.5">
                      <label className="flex items-center gap-2 text-gray-700 cursor-pointer"><input type="checkbox" checked={on} onChange={e => toggle(e.target.checked)} />{label}</label>
                      <span className="font-medium">{on ? `${rule[k] ?? 0}%` : 'not considered'}</span>
                    </div>
                    <p className="text-xs text-gray-400 mb-1 pl-6">{hint}</p>
                    <input type="range" min={5} max={100} step={5} disabled={!on} value={Number(rule[k]) || 0} onChange={e => set(k, Number(e.target.value))} className="w-full accent-indigo-600 disabled:opacity-30" />
                  </div>
                )
              })}
            </div>
          ))}
        </section>
            )}
            {id === 'sla' && (
      <section className={card}>
        <h2 className="font-semibold text-gray-800">Response SLA &amp; AI handoff</h2>
        <div className="grid grid-cols-2 gap-4">
          <label className="text-sm text-gray-600">Reply SLA (minutes)
            <input type="number" min={1} className={`mt-1 ${input}`} value={rule.sla_minutes ?? 30} onChange={e => set('sla_minutes', Number(e.target.value))} />
          </label>
          <label className="text-sm text-gray-600">AI takes over after (minutes)
            <input type="number" min={1} className={`mt-1 ${input}`} value={rule.ai_takeover_after_minutes ?? 20} onChange={e => set('ai_takeover_after_minutes', Number(e.target.value))} />
            <span className="text-xs text-gray-400">If the assigned staff hasn't replied, the AI agent continues the chat.</span>
          </label>
        </div>
      </section>
            )}
            {id === 'notify' && notifying && (
              <section className={card}>
          <h2 className="font-semibold text-gray-800">Notification settings</h2>
          <div className="grid grid-cols-3 gap-4">
            <label className="text-sm text-gray-600">Gap between staff (sec)<input type="number" min={5} className={`mt-1 ${input}`} value={rule.notification_gap_seconds ?? 30} onChange={e => set('notification_gap_seconds', Number(e.target.value))} /></label>
            <label className="text-sm text-gray-600">Acceptance timeout (sec)<input type="number" min={10} className={`mt-1 ${input}`} value={rule.notification_timeout_seconds ?? 60} onChange={e => set('notification_timeout_seconds', Number(e.target.value))} /></label>
            <label className="text-sm text-gray-600">Max staff to notify<input type="number" min={1} max={10} className={`mt-1 ${input}`} value={rule.max_notification_rounds ?? 3} onChange={e => set('max_notification_rounds', Number(e.target.value))} /></label>
          </div>
          <p className="text-xs text-gray-400">When nobody accepts within the max rounds, the AI agent takes over automatically.</p>
        </section>
            )}
            {id === 'duplicates' && (
      <section className={card}>
        <h2 className="font-semibold text-gray-800">Duplicate lead handling</h2>
        <div className="grid grid-cols-2 gap-4">
          <label className="text-sm text-gray-600">Duplicate window (days)<input type="number" min={1} className={`mt-1 ${input}`} value={rule.duplicate_window_days ?? 90} onChange={e => set('duplicate_window_days', Number(e.target.value))} /></label>
          <label className="text-sm text-gray-600">Action on duplicate
            <select className={`mt-1 ${input}`} value={rule.duplicate_action ?? 'assign_same_staff'} onChange={e => set('duplicate_action', e.target.value)}>
              <option value="assign_same_staff">Assign to same staff</option>
              <option value="create_new">Create new lead</option>
              <option value="merge">Merge into existing</option>
              <option value="notify_admin">Notify admin</option>
            </select>
          </label>
        </div>
      </section>
            )}
          </>
        )}
      </VerticalTabs>
    </div>
  )
}
