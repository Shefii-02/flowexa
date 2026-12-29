// My Day — one time-ordered list of everything I have to do: overdue first, then today, then tomorrow (follow-ups, tasks and bookings),
// each with Call · WhatsApp · Done · Snooze on the row. Mine only.
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { askCallOutcome, startCall } from '@/lib/callOutcome'
import { getError } from '@/utils'
import { useAppSelector } from '@/store'
import { CallIcon, WhatsAppIcon } from '@/components/ui/BrandIcons'

type Item = { kind: 'followup' | 'task' | 'event'; task_id: number | null; lead_id: number | null; title: string; sub: string | null; phone: string | null; at: string; priority: string | null; stage: string | null; link: string }
const ICON = { followup: '🔁', task: '📋', event: '📅' } as const
const PRIO: Record<string, string> = { high: 'bg-red-500', urgent: 'bg-red-600', medium: 'bg-amber-400', low: 'bg-gray-300' }
const PRIO_BADGE: Record<string, string> = { urgent: 'bg-red-600 text-white', high: 'bg-red-100 text-red-700', medium: 'bg-amber-100 text-amber-700', low: 'bg-gray-100 text-gray-500' }
const PRIO_RANK: Record<string, number> = { urgent: 0, high: 1, medium: 2, low: 3 }
const itemKey = (x: Item) => `${x.kind}:${x.task_id ?? `${x.lead_id ?? ''}|${x.title}|${x.at}`}`   // a stable id for the pin, also for bookings with no task
const timeOf = (iso: string) => { const d = new Date(iso); return d.getHours() === 0 && d.getMinutes() === 0 ? 'any time' : d.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) }
const dateOf = (iso: string) => new Date(iso).toLocaleDateString('en-IN', { day: '2-digit', month: 'short' })
const sqlTime = (d: Date) => d.toISOString().slice(0, 19).replace('T', ' ')
const digits = (p?: string | null) => String(p ?? '').replace(/\D/g, '')

export default function MyDayPage() {
  const [d, setD] = useState<{ overdue: Item[]; today: Item[]; tomorrow: Item[] } | null>(null)
  const me = useAppSelector((st: any) => st.auth?.user)
  const pinKey = `my_day_pins_${me?.id ?? 0}`
  const [pins, setPins] = useState<Set<string>>(new Set())
  useEffect(() => { try { setPins(new Set(JSON.parse(localStorage.getItem(pinKey) ?? '[]'))) } catch { setPins(new Set()) } }, [pinKey])   // pins are per person, kept on this device
  const togglePin = (x: Item) => setPins((p) => { const n = new Set(p); const k = itemKey(x); n.has(k) ? n.delete(k) : n.add(k); try { localStorage.setItem(pinKey, JSON.stringify([...n])) } catch { /* private mode */ } return n })
  const [sortBy, setSortBy] = useState<'time' | 'priority'>('time')
  const [q, setQ] = useState('')
  const [kind, setKind] = useState<'all' | Item['kind']>('all')   // type filter: follow-ups · tasks · bookings
  const load = useCallback(() => { api.get('/hr/my-day').then(r => setD(r.data)).catch(e => toast.error(getError(e))) }, [])
  useEffect(() => { load() }, [load])

  const done = async (x: Item) => {
    if (x.kind === 'followup' && x.lead_id) { await askCallOutcome({ leadId: x.lead_id, name: x.title, taskId: x.task_id }); load(); return }
    try { await api.post(`/tasks/${x.task_id}/toggle`); toast.success('Done'); load() } catch (e) { toast.error(getError(e)) }
  }
  const snooze = async (x: Item, mode: '1h' | 'tomorrow') => {
    const t = mode === '1h' ? new Date(Date.now() + 3600_000) : (() => { const n = new Date(); n.setDate(n.getDate() + 1); n.setHours(10, 0, 0, 0); return n })()
    try { await api.patch(`/tasks/${x.task_id}`, { due_at: sqlTime(t) }); toast.success(mode === '1h' ? 'Snoozed 1 hour' : 'Moved to tomorrow 10:00'); load() } catch (e) { toast.error(getError(e)) }
  }

  const Row = ({ x, late }: { x: Item; late?: boolean }) => (
    <div className={`flex items-center gap-3 rounded-2xl border px-3 py-2.5 ${late ? 'border-red-200 bg-red-50/60' : 'border-gray-100 bg-white'} shadow-sm`}>
      <span className="text-xl">{ICON[x.kind]}</span>
      <Link to={x.link} className="flex-1 min-w-0">
        <div className="flex items-center gap-2"><span className="font-medium text-gray-900 truncate">{x.title}</span>{x.priority && <span className={`rounded-full px-1.5 py-0.5 text-[10px] font-semibold uppercase ${PRIO_BADGE[x.priority] ?? 'bg-gray-100 text-gray-500'}`} title={`Priority: ${x.priority}`}>{x.priority}</span>}{pins.has(itemKey(x)) && <span title="Pinned">📌</span>}</div>
        {x.sub && <div className="text-xs text-gray-500 truncate">{x.sub}</div>}
      </Link>
      <div className={`text-xs whitespace-nowrap ${late ? 'text-red-600 font-medium' : 'text-gray-500'}`}>{late ? `${dateOf(x.at)} · ` : ''}{timeOf(x.at)}</div>
      <div className="flex items-center gap-1 shrink-0">
        <button title={pins.has(itemKey(x)) ? 'Unpin' : 'Pin to the top'} aria-pressed={pins.has(itemKey(x))} onClick={() => togglePin(x)} className={`w-8 h-8 rounded-full hover:bg-yellow-50 ${pins.has(itemKey(x)) ? '' : 'opacity-40 hover:opacity-100'}`}>📌</button>
        {x.phone && <button title="Call (then log how it went)" onClick={() => (x.lead_id ? startCall({ leadId: x.lead_id, name: x.title, taskId: x.task_id, phone: x.phone! }) : (window.location.href = `tel:${x.phone}`))} className="w-8 h-8 rounded-full hover:bg-indigo-50 flex items-center justify-center"><CallIcon size={22} /></button>}
        {x.phone && <a title="WhatsApp" href={`https://wa.me/${digits(x.phone)}`} target="_blank" rel="noreferrer" className="w-8 h-8 rounded-full hover:bg-green-50 flex items-center justify-center"><WhatsAppIcon size={22} /></a>}
        {x.task_id && <button title="Done" onClick={() => done(x)} className="w-8 h-8 rounded-full text-emerald-600 hover:bg-emerald-50 font-bold">✔</button>}
        {x.task_id && <button title="Snooze 1 hour" onClick={() => snooze(x, '1h')} className="w-8 h-8 rounded-full hover:bg-amber-50">⏰</button>}
        {x.task_id && <button title="Tomorrow 10:00" onClick={() => snooze(x, 'tomorrow')} className="w-8 h-8 rounded-full hover:bg-sky-50">🌙</button>}
      </div>
    </div>
  )
  const Section = ({ title, items, tone, late }: { title: string; items: Item[]; tone: string; late?: boolean }) => items.length === 0 ? null : (
    <section className="space-y-2"><h2 className={`text-sm font-bold ${tone}`}>{title} <span className="font-normal text-gray-400">({items.length})</span></h2>{items.map((x, i) => <Row key={`${x.kind}${x.task_id ?? i}${x.at}`} x={x} late={late} />)}</section>
  )

  if (!d) return <div className="flex justify-center py-16"><Spinner size="lg" /></div>
  const needle = q.trim().toLowerCase()
  const match = (x: Item) => (kind === 'all' || x.kind === kind) && (!needle || [x.title, x.sub, x.phone].some((v) => String(v ?? '').toLowerCase().includes(needle)))
  const everything = [...d.overdue, ...d.today, ...d.tomorrow]
  const count = (k: 'all' | Item['kind']) => everything.filter((x) => (k === 'all' || x.kind === k) && (!needle || [x.title, x.sub, x.phone].some((v) => String(v ?? '').toLowerCase().includes(needle)))).length
  const order = (a: Item, b: Item) => sortBy === 'priority' ? (PRIO_RANK[a.priority ?? ''] ?? 4) - (PRIO_RANK[b.priority ?? ''] ?? 4) || a.at.localeCompare(b.at) : a.at.localeCompare(b.at)
  const pinned = everything.filter((x) => pins.has(itemKey(x)) && match(x)).sort(order)
  const rest = (list: Item[]) => list.filter((x) => match(x) && !pins.has(itemKey(x))).sort(order)   // a pinned item sits in the Pinned list only
  const shown = { overdue: rest(d.overdue), today: rest(d.today), tomorrow: rest(d.tomorrow) }
  const filtered = needle !== '' || kind !== 'all'
  const total = pinned.length + shown.overdue.length + shown.today.length + shown.tomorrow.length
  const TYPES: { k: 'all' | Item['kind']; label: string }[] = [{ k: 'all', label: 'All' }, { k: 'followup', label: '🔁 Follow-ups' }, { k: 'task', label: '📋 Tasks' }, { k: 'event', label: '📅 Bookings' }]
  return (
    <div className="max-w-3xl mx-auto space-y-6 pb-10">
      <div><h1 className="page-title">✅ My Day</h1><p className="page-sub">{total === 0 ? (filtered ? 'Nothing matches this search / type.' : 'Nothing waiting — a good time to work your pending leads.') : `${pinned.length ? `${pinned.length} pinned · ` : ''}${shown.overdue.length} overdue · ${shown.today.length} today · ${shown.tomorrow.length} tomorrow${filtered ? ' (filtered)' : ''}`}</p></div>

      {/* search + type filter */}
      <div className="space-y-2">
        <div className="relative">
          <input className="input w-full pr-9" placeholder="Search name, phone or task…" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Search My Day" />
          {q && <button type="button" className="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-700" onClick={() => setQ('')} aria-label="Clear search">✕</button>}
        </div>
        <div className="flex flex-wrap gap-2" role="tablist" aria-label="Type">
          {TYPES.map((t) => (
            <button key={t.k} role="tab" aria-selected={kind === t.k} onClick={() => setKind(t.k)}
              className={`rounded-full border px-3 py-1 text-sm ${kind === t.k ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'}`}>{t.label} <span className="opacity-70">{count(t.k)}</span></button>))}
          {filtered && <button className="text-sm text-gray-500 hover:text-gray-800" onClick={() => { setQ(''); setKind('all') }}>Clear</button>}
          <label className="ml-auto flex items-center gap-1.5 text-sm text-gray-500">Sort <select className="select !py-1" value={sortBy} onChange={(e) => setSortBy(e.target.value as 'time' | 'priority')} aria-label="Sort My Day"><option value="time">By time</option><option value="priority">By priority</option></select></label>
        </div>
      </div>

      <Section title="📌 Pinned" items={pinned} tone="text-yellow-700" />
      <Section title="⚠ Overdue" items={shown.overdue} tone="text-red-600" late />
      <Section title="Today" items={shown.today} tone="text-indigo-700" />
      <Section title="Tomorrow" items={shown.tomorrow} tone="text-gray-600" />
      {total === 0 && <div className="text-center py-10 text-gray-400"><div className="text-5xl mb-2">{filtered ? '🔎' : '🎉'}</div>{filtered ? 'No match — clear the search or pick another type.' : 'You are all caught up.'}</div>}
      <p className="text-[11px] text-gray-400">📞 calls and then asks how it went · 💬 opens WhatsApp · ✔ finishes (a follow-up asks for the outcome) · ⏰ +1 hour · 🌙 tomorrow 10:00</p>
    </div>
  )
}
