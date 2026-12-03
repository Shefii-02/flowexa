// WA Chat → Automations → Conversation flow: how an incoming message is answered (manual / AI always / AI in set hours), what the
// greeting and hand-off say, what the AI tags on the leads it opens — and a live status of the AI, the open-wa webhook and recent activity.
import { useCallback, useEffect, useState } from 'react'
import { Loader2 } from 'lucide-react'
import { toast } from 'react-hot-toast'
import api from '@/api/client'
import { labelApi, leadCategoryApi, settingsApi } from '@/api'
import { getError } from '@/utils'
import { AiScheduleSection } from '@/components/ai/AiScheduleSection'

type Method = 'manual' | 'ai_always' | 'ai_scheduled'
type Status = {
  response_mode: 'manual' | 'ai_agent'; schedule: { mode?: string; days?: number[]; start?: string; end?: string; timezone?: string; hours?: Record<string, { start: string; end: string }> | null }
  ai_active_now: boolean; ai_key: boolean; playbook: { id: number; name: string; active: boolean } | null
  sessions: { name: string; status: string; engine: string | null; last_seen_at: string | null }[]
  webhook: { common: boolean; last_received_at: string | null }
  activity_24h: { greetings: number; handoffs: number; outside_hours: number; qualified: number; ai_unavailable: number }
  recent: { id: number; type: string; event: string; phone: string; status: string; at: string }[]
  settings: { welcome_message: string; welcome_message_returning: string; welcome_after_hours: number; greeting_default_name: string; ai_handoff_in_hours_message: string; ai_handoff_after_hours_message: string; ai_lead_label: string; ai_lead_category: string }
  defaults: { welcome_new: string; welcome_back: string; in_hours: string; after_hours: string }
}

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
const METHODS: { id: Method; title: string; desc: string }[] = [
  { id: 'manual', title: 'Manual response', desc: 'Your team answers. A welcome message still greets a new conversation.' },
  { id: 'ai_always', title: 'Always AI + manual', desc: 'The AI answers every message, 24×7. Staff can still join any chat and reply themselves.' },
  { id: 'ai_scheduled', title: 'AI in scheduled hours only', desc: 'The AI answers only in the days / hours you set; outside them the team is told and the customer gets the "team not available" message.' },
]
const input = 'w-full px-3 py-2 text-sm border border-gray-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-brand-300'
const when = (iso?: string | null) => iso ? new Date(iso).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—'

export default function ConversationFlowTab() {
  const [st, setSt] = useState<Status | null>(null)
  const [method, setMethod] = useState<Method>('manual')
  type Day = { on: boolean; start: string; end: string }
  const [week, setWeek] = useState<Day[]>(() => DAYS.map((_, i) => ({ on: i >= 1 && i <= 6, start: '09:00', end: '18:00' })))
  const [categories, setCategories] = useState<string[]>([])
  const [labels, setLabels] = useState<string[]>([])
  const [f, setF] = useState<Status['settings'] | null>(null)
  const [saving, setSaving] = useState(false)

  const load = useCallback(() => {
    api.get('/wa-agent/automations/ai-status').then(r => {
      const d: Status = r.data.data
      setSt(d); setF(d.settings)
      setMethod(d.response_mode === 'manual' ? 'manual' : d.schedule?.mode === 'scheduled' ? 'ai_scheduled' : 'ai_always')
      // each day has its own times; an older "same hours on these days" setting is shown as per-day rows
      const sc = d.schedule ?? {}
      if (sc.hours && Object.keys(sc.hours).length) {
        setWeek(DAYS.map((_, i) => { const h = sc.hours![String(i)]; return h ? { on: true, start: h.start.slice(0, 5), end: h.end.slice(0, 5) } : { on: false, start: '09:00', end: '18:00' } }))
      } else if (sc.days?.length) {
        setWeek(DAYS.map((_, i) => ({ on: sc.days!.includes(i), start: (sc.start ?? '09:00').slice(0, 5), end: (sc.end ?? '18:00').slice(0, 5) })))
      }
    }).catch(e => toast.error(getError(e)))
  }, [])
  useEffect(() => { load() }, [load])
  // the company's own lead categories and contact labels — the pickers below
  useEffect(() => {
    leadCategoryApi.list({ names_only: true, active_only: true }).then(r => setCategories(r.data.categories ?? [])).catch(() => undefined)
    labelApi.list().then(r => setLabels((r.data.data ?? r.data.labels ?? []).map((l: { name: string }) => l.name))).catch(() => undefined)
  }, [])

  if (!st || !f) return <div className="flex justify-center py-16"><Loader2 size={24} className="animate-spin text-gray-400" /></div>
  const set = (k: keyof Status['settings'], v: string | number) => setF(p => p && ({ ...p, [k]: v }))

  const save = async () => {
    setSaving(true)
    try {
      await settingsApi.update({ settings: {
        response_mode_wa_chat: method === 'manual' ? 'manual' : 'ai_agent',
        response_schedule_wa_chat: method === 'ai_scheduled'
          ? { mode: 'scheduled', hours: Object.fromEntries(week.map((d, i) => [String(i), d] as const).filter(([, d]) => d.on).map(([i, d]) => [i, { start: d.start, end: d.end }])), timezone: st.schedule?.timezone ?? 'Asia/Kolkata' } : { mode: 'always' },
        welcome_message: f.welcome_message || null, welcome_message_returning: f.welcome_message_returning || null,
        welcome_after_hours: Number(f.welcome_after_hours) || 72, greeting_default_name: f.greeting_default_name || null,
        ai_handoff_in_hours_message: f.ai_handoff_in_hours_message || null, ai_handoff_after_hours_message: f.ai_handoff_after_hours_message || null,
        ai_lead_label: f.ai_lead_label || null, ai_lead_category: f.ai_lead_category || null,
      } })
      toast.success('Conversation flow saved.'); load()
    } catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }

  const card = 'bg-white border border-gray-200 rounded-xl p-4 space-y-3'
  const ok = (v: boolean, yes: string, no: string) => <span className={v ? 'text-green-600' : 'text-amber-600'}>{v ? '✓' : '⚠'} {v ? yes : no}</span>

  return (
    <div className="space-y-4">
      {/* live status */}
      <div className={card}>
        <div className="flex items-center justify-between"><h3 className="text-sm font-semibold text-gray-900">Live status</h3>
          <button onClick={load} className="text-xs text-brand-600 hover:underline">Refresh</button></div>
        <div className="grid sm:grid-cols-2 gap-x-6 gap-y-1.5 text-sm text-gray-700">
          <p>Answering now: <b>{st.response_mode === 'manual' ? 'Team (manual)' : st.ai_active_now ? 'AI agent' : 'Team — AI is outside its hours'}</b></p>
          <p>{ok(st.ai_key, 'AI provider key set', 'No AI provider key — the AI cannot answer')}</p>
          <p>{st.playbook ? ok(st.playbook.active, `Agent “${st.playbook.name}” active`, `Agent “${st.playbook.name}” is switched off`) : ok(false, '', 'No AI agent (playbook) created yet')}</p>
          <p>Incoming messages (common webhook): {st.webhook.last_received_at ? <span className="text-green-600">✓ last received {when(st.webhook.last_received_at)}</span> : <span className="text-amber-600">⚠ none received yet</span>}</p>
        </div>
        {st.sessions.length > 0 && (
          <div className="flex flex-wrap gap-2">{st.sessions.map(s => (
            <span key={s.name} className="text-xs rounded-full border border-gray-200 px-2.5 py-1 text-gray-600">{s.name} · {s.status ?? '—'} · seen {when(s.last_seen_at)}</span>
          ))}</div>
        )}
        <div className="grid grid-cols-5 gap-2 text-center">
          {([['Greetings', st.activity_24h.greetings], ['Hand-offs', st.activity_24h.handoffs], ['Outside hours', st.activity_24h.outside_hours], ['Qualified', st.activity_24h.qualified], ['AI unavailable', st.activity_24h.ai_unavailable]] as [string, number][]).map(([l, v]) => (
            <div key={l} className="rounded-lg bg-gray-50 py-2"><p className="text-base font-semibold text-gray-900">{v}</p><p className="text-[10px] text-gray-500">{l} · 24h</p></div>
          ))}
        </div>
        {st.recent.length > 0 && (
          <div className="max-h-44 overflow-y-auto divide-y divide-gray-100 text-xs">{st.recent.map(r => (
            <div key={r.id} className="flex items-center justify-between py-1.5 gap-2"><span className="text-gray-700">{r.event.replace(/_/g, ' ')} · <span className="font-mono">{r.phone}</span></span>
              <span className="text-gray-400 whitespace-nowrap">{when(r.at)}</span></div>
          ))}</div>
        )}
      </div>

      {/* method */}
      <div className={card}>
        <h3 className="text-sm font-semibold text-gray-900">How should incoming chats be answered?</h3>
        <div className="grid gap-2">{METHODS.map(m => (
          <label key={m.id} className={`flex items-start gap-3 rounded-lg border p-3 cursor-pointer ${method === m.id ? 'border-brand-400 bg-brand-50' : 'border-gray-200'}`}>
            <input type="radio" className="mt-1" checked={method === m.id} onChange={() => setMethod(m.id)} />
            <span><span className="block text-sm font-medium text-gray-900">{m.title}</span><span className="block text-xs text-gray-500">{m.desc}</span></span>
          </label>
        ))}</div>
        {method === 'ai_scheduled' && (
          <div className="rounded-lg bg-gray-50 p-3 space-y-1.5">
            <p className="text-xs text-gray-500">Tick the days the AI works and give each day its own times. A day left unticked is handled by your team.</p>
            {week.map((d, i) => (
              <div key={i} className="flex items-center gap-3 text-sm">
                <label className="flex items-center gap-2 w-20"><input type="checkbox" checked={d.on} onChange={e => setWeek(w => w.map((x, n) => n === i ? { ...x, on: e.target.checked } : x))} /> {DAYS[i]}</label>
                {d.on ? (
                  <><input type="time" className={`${input} !w-auto`} value={d.start} onChange={e => setWeek(w => w.map((x, n) => n === i ? { ...x, start: e.target.value } : x))} />
                    <span className="text-gray-400">to</span>
                    <input type="time" className={`${input} !w-auto`} value={d.end} onChange={e => setWeek(w => w.map((x, n) => n === i ? { ...x, end: e.target.value } : x))} />
                    {i < 6 && <button type="button" title="Copy these times to every ticked day" className="text-[11px] text-brand-600 hover:underline" onClick={() => setWeek(w => w.map(x => x.on ? { ...x, start: d.start, end: d.end } : x))}>apply to all ticked</button>}</>
                ) : <span className="text-xs text-gray-400">Team answers</span>}
              </div>
            ))}
          </div>
        )}
        <details className="rounded-lg border border-gray-200 p-3 group">
          <summary className="cursor-pointer text-xs font-medium text-gray-700">Different hours for a particular WhatsApp session (optional)</summary>
          <p className="text-xs text-gray-500 my-2">The setting above applies to every session. Here you can give one session its own days and hours — outside them a task goes to a staff member instead of the AI replying.</p>
          <AiScheduleSection channel="wa_chat" emptyText="No WhatsApp Chat sessions connected yet." />
        </details>
      </div>

      {/* greeting */}
      <div className={card}>
        <h3 className="text-sm font-semibold text-gray-900">Welcome / greeting</h3>
        <p className="text-xs text-gray-500">A message counts as a <b>new conversation</b> when nothing was said for the hours below, or the last conversation was closed / handed over. Then the welcome message (manual mode) or the AI greeting goes out — use <code className="bg-gray-100 px-1 rounded">{'{name}'}</code> in the text to greet by name.</p>
        <label className="block text-xs text-gray-600">Welcome message — new conversation
          <textarea rows={3} className={`${input} mt-1`} placeholder={st.defaults.welcome_new} value={f.welcome_message} onChange={e => set('welcome_message', e.target.value)} /></label>
        <label className="block text-xs text-gray-600">Welcome message — customer coming back after a long silence
          <textarea rows={2} className={`${input} mt-1`} placeholder={st.defaults.welcome_back} value={f.welcome_message_returning} onChange={e => set('welcome_message_returning', e.target.value)} /></label>
        <p className="text-[11px] text-gray-400">Leave a box empty to use the default shown in grey. Sent in manual mode (and whenever the AI is off). With the AI answering, its own agent greeting is used — and if the agent has none, this text. Variables: <code className="bg-gray-100 px-1 rounded">{'{name}'}</code> <code className="bg-gray-100 px-1 rounded">{'{phone}'}</code></p>
        <div className="grid grid-cols-2 gap-3">
          <label className="text-xs text-gray-600">Greet again after (hours of silence)<input type="number" min={1} max={720} className={`${input} mt-1`} value={f.welcome_after_hours} onChange={e => set('welcome_after_hours', Number(e.target.value))} /></label>
          <label className="text-xs text-gray-600">Name to use when unknown<input className={`${input} mt-1`} placeholder="there" value={f.greeting_default_name} onChange={e => set('greeting_default_name', e.target.value)} /></label>
        </div>
      </div>

      {/* hand-off */}
      <div className={card}>
        <h3 className="text-sm font-semibold text-gray-900">When the customer is not satisfied (or asks for a person)</h3>
        <p className="text-xs text-gray-500">Office hours (Leads → Assignment rules → working hours) decide: <b>inside</b> — the lead is assigned to a staff member at once; <b>outside</b> — the lead is created, marked important (high priority + note), a task waits for the team and the customer gets the message below. Use <code className="bg-gray-100 px-1 rounded">{'{name}'}</code> and <code className="bg-gray-100 px-1 rounded">{'{office_hours}'}</code>. Leave a box empty to use the default shown in grey.</p>
        <label className="block text-xs text-gray-600">Inside office hours — message<textarea rows={2} className={`${input} mt-1`} placeholder={st.defaults.in_hours} value={f.ai_handoff_in_hours_message} onChange={e => set('ai_handoff_in_hours_message', e.target.value)} /></label>
        <label className="block text-xs text-gray-600">Outside office hours — message<textarea rows={3} className={`${input} mt-1`} placeholder={st.defaults.after_hours} value={f.ai_handoff_after_hours_message} onChange={e => set('ai_handoff_after_hours_message', e.target.value)} /></label>
      </div>

      {/* lead tagging */}
      <div className={card}>
        <h3 className="text-sm font-semibold text-gray-900">Leads the AI creates</h3>
        <p className="text-xs text-gray-500">Each lead the AI opens gets this category and the contact gets this label, and a note records the exact date and time it was created.</p>
        <div className="grid grid-cols-2 gap-3">
          <label className="text-xs text-gray-600">Lead category
            <select className={`${input} mt-1`} value={f.ai_lead_category} onChange={e => set('ai_lead_category', e.target.value)}>
              <option value="">No category</option>
              {f.ai_lead_category && !categories.includes(f.ai_lead_category) && <option value={f.ai_lead_category}>{f.ai_lead_category}</option>}
              {categories.map(c => <option key={c} value={c}>{c}</option>)}
            </select></label>
          <label className="text-xs text-gray-600">Contact label <span className="text-gray-400">(pick one, or type a new name)</span>
            <input className={`${input} mt-1`} list="ai-label-options" placeholder="AI Lead" value={f.ai_lead_label} onChange={e => set('ai_lead_label', e.target.value)} />
            <datalist id="ai-label-options">{labels.map(l => <option key={l} value={l} />)}</datalist></label>
        </div>
      </div>

      <div className="flex justify-end"><button onClick={save} disabled={saving} className="px-4 py-2 rounded-lg bg-brand-600 text-white text-sm font-medium hover:bg-brand-700 disabled:opacity-60">{saving ? 'Saving…' : 'Save conversation flow'}</button></div>
    </div>
  )
}
