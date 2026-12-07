// Shared by the lead's activity feed and follow-ups: a vertical timeline (dot + line per entry) or the plain list, switchable and remembered.
import { useState, type ReactNode } from 'react'

export type TimelineItem = { id: string | number; when: ReactNode; title: ReactNode; body?: ReactNode; meta?: ReactNode; tone?: 'brand' | 'green' | 'red' | 'amber' | 'gray'; actions?: ReactNode; muted?: boolean }

const DOT: Record<NonNullable<TimelineItem['tone']>, string> = {
  brand: 'bg-brand-600 ring-brand-100', green: 'bg-green-500 ring-green-100', red: 'bg-red-500 ring-red-100', amber: 'bg-amber-500 ring-amber-100', gray: 'bg-gray-300 ring-gray-100',
}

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

export default function LeadTimeline({ items, mode, empty }: { items: TimelineItem[]; mode: 'timeline' | 'list'; empty: string }) {
  if (items.length === 0) return <p className="text-xs text-gray-400 py-2">{empty}</p>

  if (mode === 'list') {
    return (
      <div className="divide-y divide-gray-100">
        {items.map((i) => (
          <div key={i.id} className="flex items-start gap-3 py-2.5">
            <div className={`flex-1 min-w-0 ${i.muted ? 'opacity-60' : ''}`}>
              <div className="text-sm text-gray-900">{i.title}</div>
              {i.body && <div className="text-xs text-gray-600 mt-0.5">{i.body}</div>}
              <div className="text-[11px] text-gray-400 mt-0.5">{i.when}{i.meta ? <> · {i.meta}</> : null}</div>
            </div>
            {i.actions && <div className="shrink-0">{i.actions}</div>}
          </div>
        ))}
      </div>
    )
  }

  return (
    <ol className="relative ml-2">
      {items.map((i, idx) => (
        <li key={i.id} className="relative pl-6 pb-5 last:pb-0">
          {idx < items.length - 1 && <span className="absolute left-[5px] top-3 bottom-0 w-px bg-gray-200" aria-hidden />}
          <span className={`absolute left-0 top-1.5 h-[11px] w-[11px] rounded-full ring-4 ${DOT[i.tone ?? 'gray']}`} aria-hidden />
          <div className={`rounded-lg border border-gray-100 bg-white px-3 py-2 ${i.muted ? 'opacity-60' : ''}`}>
            <div className="flex items-start gap-2">
              <div className="flex-1 min-w-0">
                <div className="text-sm text-gray-900">{i.title}</div>
                {i.body && <div className="text-xs text-gray-600 mt-0.5">{i.body}</div>}
              </div>
              {i.actions && <div className="shrink-0">{i.actions}</div>}
            </div>
            <div className="text-[11px] text-gray-400 mt-1">{i.when}{i.meta ? <> · {i.meta}</> : null}</div>
          </div>
        </li>
      ))}
    </ol>
  )
}
