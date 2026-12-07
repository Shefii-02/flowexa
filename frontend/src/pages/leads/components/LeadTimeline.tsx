// Shared by the lead's activity feed and follow-ups. Two timeline looks plus the plain list, switchable and remembered:
//  - 'followup': entries grouped under a date heading, a time label, then a card (who + key/value rows); open ones are tinted
//  - 'activity': avatar + name, the text, the date beneath, joined by a vertical line
import { useState, type ReactNode } from 'react'

export type Tone = 'missed' | 'today' | 'upcoming' | 'done' | 'cancelled'

const TONE: Record<Tone, { dot: string; card: string; badge: string }> = {
  missed: { dot: 'bg-red-500', card: 'border-red-200 bg-red-50', badge: 'bg-red-100 text-red-700' },
  today: { dot: 'bg-amber-500', card: 'border-amber-200 bg-amber-50', badge: 'bg-amber-100 text-amber-700' },
  upcoming: { dot: 'bg-blue-500', card: 'border-blue-200 bg-blue-50', badge: 'bg-blue-100 text-blue-700' },
  done: { dot: 'bg-green-500', card: 'border-green-200 bg-green-50', badge: 'bg-green-100 text-green-700' },
  cancelled: { dot: 'bg-gray-400', card: 'border-gray-200 bg-gray-50', badge: 'bg-gray-200 text-gray-600' },
}

export function Legend() {
  return (
    <div className="flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-gray-500">
      {(['missed', 'today', 'upcoming', 'done', 'cancelled'] as Tone[]).map((t) => (
        <span key={t} className="inline-flex items-center gap-1 capitalize"><span className={`h-2 w-2 rounded-full ${TONE[t].dot}`} />{t}</span>
      ))}
    </div>
  )
}

export type TimelineItem = {
  id: string | number
  at: string | null                 // ISO date — used for the date heading / time label
  who?: string | null
  title?: ReactNode                 // headline (activity text, or a follow-up's summary in list view)
  rows?: [string, ReactNode][]      // key/value lines shown in the follow-up card
  actions?: ReactNode
  tone?: Tone                       // colours the dot + card (follow-ups: missed / today / upcoming / done / cancelled)
  badge?: string                    // small label beside the name, e.g. 'Missed'
  muted?: boolean
}

export const dateLabel = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('en-GB').replace(/\//g, '-') : 'No date')
export const timeLabel = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' }) : '')
export const dateTimeLabel = (iso: string | null) => (iso ? `${dateLabel(iso)} ${timeLabel(iso)}` : 'No date')

export function useTimelineMode(key: string): ['timeline' | 'list', (m: 'timeline' | 'list') => void] {
  const k = `lead-view:${key}`
  const [mode, set] = useState<'timeline' | 'list'>(() => { try { return localStorage.getItem(k) === 'list' ? 'list' : 'timeline' } catch { return 'timeline' } })
  return [mode, (m) => { set(m); try { localStorage.setItem(k, m) } catch { /* private mode */ } }]
}

export function ViewToggle({ mode, onChange }: { mode: 'timeline' | 'list'; onChange: (m: 'timeline' | 'list') => void }) {
  return (
    <div className="inline-flex rounded-lg border border-gray-200 p-0.5 text-xs" role="group" aria-label="View">
      {(['timeline', 'list'] as const).map((m) => (
        <button key={m} type="button" aria-pressed={mode === m} onClick={() => onChange(m)}
          className={`rounded-md px-2.5 py-1 capitalize ${mode === m ? 'bg-brand-600 text-white' : 'text-gray-500 hover:bg-gray-50'}`}>{m}</button>
      ))}
    </div>
  )
}

function Avatar({ name, size = 'h-6 w-6 text-[10px]' }: { name?: string | null; size?: string }) {
  const initials = (name ?? '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]?.toUpperCase()).join('') || '?'
  return <span className={`inline-flex ${size} shrink-0 items-center justify-center rounded-full bg-brand-100 font-semibold text-brand-700`}>{initials}</span>
}

export default function LeadTimeline({ items, mode, variant, empty }: { items: TimelineItem[]; mode: 'timeline' | 'list'; variant: 'followup' | 'activity'; empty: string }) {
  if (items.length === 0) return <p className="text-xs text-gray-400 py-2">{empty}</p>

  if (mode === 'list') {
    return (
      <div className="divide-y divide-gray-100">
        {items.map((i) => (
          <div key={i.id} className="flex items-start gap-3 py-2.5">
            <div className={`flex-1 min-w-0 ${i.muted ? 'opacity-60' : ''}`}>
              {i.title && <div className="text-sm text-gray-900">{i.title}</div>}
              {i.rows?.map(([k, v]) => <div key={k} className="text-xs text-gray-600"><span className="text-gray-400">{k}:</span> {v}</div>)}
              <div className="text-[11px] text-gray-400 mt-0.5">{dateTimeLabel(i.at)}{i.who ? ` · ${i.who}` : ''}</div>
            </div>
            {i.actions && <div className="shrink-0">{i.actions}</div>}
          </div>
        ))}
      </div>
    )
  }

  if (variant === 'activity') {
    return (
      <ol>
        {items.map((i, idx) => (
          <li key={i.id} className="relative flex gap-3 pb-5 last:pb-0">
            {idx < items.length - 1 && <span className="absolute left-3 top-7 bottom-0 w-px bg-gray-200" aria-hidden />}
            <Avatar name={i.who} size="h-6 w-6 text-[10px] relative z-10" />
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold text-gray-900 leading-6">{i.who ?? 'System'}</p>
              <div className="text-sm text-gray-600">{i.title}</div>
              <p className="text-[11px] text-gray-400 mt-1">{dateTimeLabel(i.at)}</p>
            </div>
          </li>
        ))}
      </ol>
    )
  }

  // follow-up: date heading, then time + card, joined by a line
  let lastDate = ''
  return (
    <ol className="relative ml-1 border-l border-gray-200 pl-5 space-y-4">
      {items.map((i) => {
        const d = dateLabel(i.at)
        const head = d !== lastDate
        lastDate = d
        return (
          <li key={i.id} className="relative">
            {head && <p className="mb-2 -ml-5 inline-block rounded-md bg-gray-100 px-2.5 py-0.5 text-xs font-semibold text-gray-700">{d}</p>}
            <span className={`absolute -left-[25px] top-[26px] h-2.5 w-2.5 rounded-full ring-4 ring-white ${TONE[i.tone ?? 'upcoming'].dot}`} aria-hidden style={head ? undefined : { top: 4 }} />
            <p className="text-xs text-gray-500 mb-1">{timeLabel(i.at)}</p>
            <div className={`rounded-lg border px-3 py-2.5 ${i.tone ? TONE[i.tone].card : 'border-gray-100 bg-white'} ${i.muted ? 'opacity-60' : ''}`}>
              <div className="flex items-center gap-2">
                <Avatar name={i.who} />
                <span className="flex-1 text-sm font-medium text-gray-900 truncate">{i.who ?? 'Unassigned'}</span>
                {i.badge && i.tone && <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${TONE[i.tone].badge}`}>{i.badge}</span>}
                {i.actions}
              </div>
              <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs">
                {i.rows?.map(([k, v]) => (<><dt key={`${k}-k`} className="font-semibold text-gray-700">{k}</dt><dd key={`${k}-v`} className="text-gray-500">: {v}</dd></>))}
              </dl>
            </div>
          </li>
        )
      })}
    </ol>
  )
}
