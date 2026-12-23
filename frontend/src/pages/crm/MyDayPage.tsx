// My Day — one time-ordered list of everything I have to do: overdue first, then today, then tomorrow (follow-ups, tasks and bookings),
// each with Call · WhatsApp · Done · Snooze on the row. Mine only.
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { askCallOutcome, startCall } from '@/lib/callOutcome'
import { getError } from '@/utils'
import { CallIcon, WhatsAppIcon } from '@/components/ui/BrandIcons'

type Item = { kind: 'followup' | 'task' | 'event'; task_id: number | null; lead_id: number | null; title: string; sub: string | null; phone: string | null; at: string; priority: string | null; stage: string | null; link: string }
const ICON = { followup: '🔁', task: '📋', event: '📅' } as const
const PRIO: Record<string, string> = { high: 'bg-red-500', urgent: 'bg-red-600', medium: 'bg-amber-400', low: 'bg-gray-300' }
const timeOf = (iso: string) => { const d = new Date(iso); return d.getHours() === 0 && d.getMinutes() === 0 ? 'any time' : d.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) }
const dateOf = (iso: string) => new Date(iso).toLocaleDateString('en-IN', { day: '2-digit', month: 'short' })
const sqlTime = (d: Date) => d.toISOString().slice(0, 19).replace('T', ' ')
const digits = (p?: string | null) => String(p ?? '').replace(/\D/g, '')

export default function MyDayPage() {
  const [d, setD] = useState<{ overdue: Item[]; today: Item[]; tomorrow: Item[] } | null>(null)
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
        <div className="flex items-center gap-2"><span className="font-medium text-gray-900 truncate">{x.title}</span>{x.priority && <span className={`w-2 h-2 rounded-full ${PRIO[x.priority] ?? 'bg-gray-300'}`} title={x.priority} />}</div>
        {x.sub && <div className="text-xs text-gray-500 truncate">{x.sub}</div>}
      </Link>
      <div className={`text-xs whitespace-nowrap ${late ? 'text-red-600 font-medium' : 'text-gray-500'}`}>{late ? `${dateOf(x.at)} · ` : ''}{timeOf(x.at)}</div>
      <div className="flex items-center gap-1 shrink-0">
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
  const total = d.overdue.length + d.today.length + d.tomorrow.length
  return (
    <div className="max-w-3xl mx-auto space-y-6 pb-10">
      <div><h1 className="page-title">✅ My Day</h1><p className="page-sub">{total === 0 ? 'Nothing waiting — a good time to work your pending leads.' : `${d.overdue.length} overdue · ${d.today.length} today · ${d.tomorrow.length} tomorrow`}</p></div>
      <Section title="⚠ Overdue" items={d.overdue} tone="text-red-600" late />
      <Section title="Today" items={d.today} tone="text-indigo-700" />
      <Section title="Tomorrow" items={d.tomorrow} tone="text-gray-600" />
      {total === 0 && <div className="text-center py-10 text-gray-400"><div className="text-5xl mb-2">🎉</div>You are all caught up.</div>}
      <p className="text-[11px] text-gray-400">📞 calls and then asks how it went · 💬 opens WhatsApp · ✔ finishes (a follow-up asks for the outcome) · ⏰ +1 hour · 🌙 tomorrow 10:00</p>
    </div>
  )
}
