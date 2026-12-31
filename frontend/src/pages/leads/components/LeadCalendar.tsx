// One lead's calendar in a single view: a month grid with a dot on every day something is booked or due, and the same items listed
// under it. It merges the lead's appointments / callbacks / meetings (Calendar) with its follow-ups (Tasks), so nothing about "when do
// we next speak to this person" lives in two places.
import { useCallback, useEffect, useMemo, useState } from 'react'
import { addMonths, eachDayOfInterval, endOfMonth, endOfWeek, format, isSameDay, isSameMonth, isToday, startOfMonth, startOfWeek, subMonths } from 'date-fns'
import toast from 'react-hot-toast'
import { Link } from 'react-router-dom'
import { api } from '@/api/client'
import { getError } from '@/utils'
import { ListSkeleton } from '@/components/ui'

type Kind = 'appointment' | 'followup' | 'callback' | 'meeting'
type Item = { key: string; kind: Kind; title: string; at: Date; until?: Date; status: string; note?: string | null; who?: string | null }

const ICON: Record<Kind, string> = { appointment: '📅', followup: '🔁', callback: '📞', meeting: '🤝' }
const LABEL: Record<Kind, string> = { appointment: 'Appointment', followup: 'Follow-up', callback: 'Callback', meeting: 'Meeting' }
const DOT: Record<Kind, string> = { appointment: 'bg-indigo-500', followup: 'bg-amber-500', callback: 'bg-emerald-500', meeting: 'bg-purple-500' }
const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
const timeLabel = (d: Date) => d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
const DONE = new Set(['completed', 'done'])
const OFF = new Set(['cancelled', 'no_show'])

export default function LeadCalendar({ leadId, reloadKey = 0 }: { leadId: number; reloadKey?: number }) {
  const [cursor, setCursor] = useState(() => startOfMonth(new Date()))
  const [selected, setSelected] = useState<Date | null>(null)
  const [items, setItems] = useState<Item[] | null>(null)

  const load = useCallback(async () => {
    try {
      // a wide window around today: the grid only shows one month, but the list below needs what is coming up and what was missed
      const params = { lead_id: leadId, from: addMonths(new Date(), -12).toISOString(), to: addMonths(new Date(), 12).toISOString() }
      const [ev, fu] = await Promise.all([
        api.get('/tasks/calendar-events', { params }).catch(() => ({ data: { events: [] } })),   // no calendar permission / plan → still show follow-ups
        api.get('/crm/tasks', { params: { tab: 'followup', lead_id: leadId } }).catch(() => ({ data: { data: [] } })),
      ])
      const events: Item[] = (ev.data.events ?? []).map((e: any) => ({
        key: `e${e.id}`, kind: (e.type as Kind) ?? 'appointment', title: e.title, at: new Date(e.starts_at), until: new Date(e.ends_at),
        status: e.status, note: e.description, who: e.assignee?.name ?? null,
      }))
      const tasks: Item[] = (fu.data.data ?? []).filter((t: any) => t.due_at).map((t: any) => ({
        key: `t${t.id}`, kind: 'followup' as Kind, title: t.title || 'Follow up', at: new Date(t.due_at),
        status: t.status, note: t.description, who: t.assignee?.name ?? null,
      }))
      setItems([...events, ...tasks].sort((a, b) => a.at.getTime() - b.at.getTime()))
    } catch (e) { toast.error(getError(e)); setItems([]) }
  }, [leadId])
  useEffect(() => { void load() }, [load, reloadKey])

  const days = useMemo(() => eachDayOfInterval({ start: startOfWeek(startOfMonth(cursor)), end: endOfWeek(endOfMonth(cursor)) }), [cursor])
  const on = (d: Date) => (items ?? []).filter((i) => isSameDay(i.at, d))
  const shown = selected ? on(selected) : (items ?? []).filter((i) => isSameMonth(i.at, cursor))
  const now = Date.now()
  const missed = (items ?? []).filter((i) => i.kind === 'followup' && i.status === 'open' && i.at.getTime() < now).length
  const next = (items ?? []).find((i) => !DONE.has(i.status) && !OFF.has(i.status) && i.at.getTime() >= now)

  const state = (i: Item) => DONE.has(i.status) ? { t: 'Done', c: 'bg-gray-100 text-gray-600' }
    : OFF.has(i.status) ? { t: i.status === 'no_show' ? 'No-show' : 'Cancelled', c: 'bg-red-50 text-red-700' }
    : i.at.getTime() < now ? { t: 'Missed', c: 'bg-red-50 text-red-700' } : { t: 'Upcoming', c: 'bg-green-50 text-green-700' }

  return (
    <div className="space-y-4" data-testid="lead-calendar">
      <div className="card p-5 space-y-3">
        <div className="flex items-center justify-between flex-wrap gap-2">
          <div className="flex items-center gap-2">
            <button type="button" aria-label="Previous month" className="px-2 py-1 rounded border border-gray-200 text-sm" onClick={() => { setCursor(subMonths(cursor, 1)); setSelected(null) }}>‹</button>
            <p className="text-sm font-semibold text-gray-800 w-36 text-center">{format(cursor, 'MMMM yyyy')}</p>
            <button type="button" aria-label="Next month" className="px-2 py-1 rounded border border-gray-200 text-sm" onClick={() => { setCursor(addMonths(cursor, 1)); setSelected(null) }}>›</button>
            <button type="button" className="text-xs text-brand-600 hover:underline ml-1" onClick={() => { setCursor(startOfMonth(new Date())); setSelected(new Date()) }}>Today</button>
          </div>
          <div className="text-xs text-gray-500 flex items-center gap-3 flex-wrap">
            {next && <span>Next: <b className="text-gray-800">{ICON[next.kind]} {format(next.at, 'd MMM')}, {timeLabel(next.at)}</b></span>}
            {missed > 0 && <span className="text-red-600 font-medium">⏰ {missed} missed follow-up{missed > 1 ? 's' : ''}</span>}
            <Link to="/tasks/calendar" className="text-brand-600 hover:underline">Open full calendar →</Link>
          </div>
        </div>

        <div className="grid grid-cols-7 gap-px text-center text-[11px] text-gray-400">{WEEKDAYS.map((w) => <span key={w}>{w}</span>)}</div>
        <div className="grid grid-cols-7 gap-1">
          {days.map((d) => {
            const list = on(d)
            const sel = selected && isSameDay(d, selected)
            return (
              <button key={d.toISOString()} type="button" onClick={() => setSelected(sel ? null : d)}
                className={`h-14 rounded-lg border p-1 text-left text-xs flex flex-col justify-between ${sel ? 'border-brand-500 ring-1 ring-brand-500' : 'border-gray-100 hover:bg-gray-50'} ${isSameMonth(d, cursor) ? '' : 'opacity-40'} ${isToday(d) ? 'bg-brand-50/50' : ''}`}>
                <span className={isToday(d) ? 'font-bold text-brand-700' : 'text-gray-700'}>{format(d, 'd')}</span>
                <span className="flex gap-0.5 flex-wrap">
                  {list.slice(0, 4).map((i) => <span key={i.key} className={`h-1.5 w-1.5 rounded-full ${DONE.has(i.status) || OFF.has(i.status) ? 'bg-gray-300' : DOT[i.kind]}`} title={`${LABEL[i.kind]}: ${i.title}`} />)}
                  {list.length > 4 && <span className="text-[9px] text-gray-400">+{list.length - 4}</span>}
                </span>
              </button>
            )
          })}
        </div>
        <div className="flex gap-3 flex-wrap text-[11px] text-gray-500">
          {(Object.keys(LABEL) as Kind[]).map((k) => <span key={k} className="flex items-center gap-1"><span className={`h-2 w-2 rounded-full ${DOT[k]}`} />{LABEL[k]}</span>)}
          <span className="flex items-center gap-1"><span className="h-2 w-2 rounded-full bg-gray-300" />Done / cancelled</span>
        </div>
      </div>

      <div className="card p-5 space-y-2">
        <p className="text-sm font-semibold text-gray-800">
          {selected ? format(selected, 'EEEE, d MMMM') : `All of ${format(cursor, 'MMMM')}`}
          {selected && <button type="button" className="ml-2 text-xs font-normal text-brand-600 hover:underline" onClick={() => setSelected(null)}>show the whole month</button>}
        </p>
        {items === null ? <ListSkeleton rows={4} />
          : shown.length === 0 ? <p className="text-xs text-gray-400">Nothing booked or due{selected ? ' on this day' : ' this month'}.</p>
          : (
            <ul className="divide-y divide-gray-100">
              {shown.map((i) => {
                const s = state(i)
                return (
                  <li key={i.key} className="py-2 flex items-start gap-3 text-sm">
                    <span className="text-lg leading-none">{ICON[i.kind]}</span>
                    <div className="min-w-0 flex-1">
                      <p className={`font-medium ${DONE.has(i.status) || OFF.has(i.status) ? 'text-gray-400 line-through' : 'text-gray-800'}`}>{i.title}</p>
                      <p className="text-xs text-gray-500">
                        {LABEL[i.kind]} · {format(i.at, 'd MMM')}, {timeLabel(i.at)}{i.until ? `–${timeLabel(i.until)}` : ''}{i.who ? ` · ${i.who}` : ''}
                      </p>
                      {i.note && <p className="text-xs text-gray-400 truncate">{i.note}</p>}
                    </div>
                    <span className={`text-[11px] px-2 py-0.5 rounded-full whitespace-nowrap ${s.c}`}>{s.t}</span>
                  </li>
                )
              })}
            </ul>
          )}
      </div>
    </div>
  )
}
