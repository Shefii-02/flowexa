// Team leave calendar — who is away on which day this month, with company holidays. Everyone can see who is away; approvers also see the leave type.
import { useEffect, useMemo, useState } from 'react'
import { api } from '@/api/client'
import { getError, thisMonth } from '@/utils'
import toast from 'react-hot-toast'
import { PageHeader } from './hrShared'

type Leave = { id: number; user_id: number; name: string; department: string | null; start_date: string; end_date: string; days: number; status: string; half_day: boolean; half_day_session: string | null; type: string; color: string }
const COLOR: Record<string, string> = { info: 'bg-sky-100 text-sky-800', primary: 'bg-indigo-100 text-indigo-800', success: 'bg-green-100 text-green-800', warning: 'bg-amber-100 text-amber-800', danger: 'bg-red-100 text-red-800' }
const key = (y: number, m: number, d: number) => `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`

export default function LeaveCalendarPage() {
  const [month, setMonth] = useState(thisMonth())
  const [data, setData] = useState<{ leaves: Leave[]; holidays: { date: string; name: string }[]; can_see_types: boolean } | null>(null)
  const [dept, setDept] = useState('')
  const [sel, setSel] = useState<string | null>(null)

  useEffect(() => { setData(null); api.get('/hr/leave/calendar', { params: { month } }).then(r => setData(r.data)).catch(e => toast.error(getError(e))) }, [month])

  const [y, m] = month.split('-').map(Number)
  const first = new Date(y, m - 1, 1)
  const daysInMonth = new Date(y, m, 0).getDate()
  const lead = first.getDay()   // blank cells before the 1st (Sunday-first)
  const depts = useMemo(() => [...new Set((data?.leaves ?? []).map(l => l.department).filter(Boolean))] as string[], [data])
  const holiday = useMemo(() => Object.fromEntries((data?.holidays ?? []).map(h => [h.date, h.name])), [data])

  const onDay = (k: string) => (data?.leaves ?? []).filter(l => (!dept || l.department === dept) && l.start_date <= k && l.end_date >= k)
  const shift = (d: number) => { const t = new Date(y, m - 1 + d, 1); setMonth(`${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}`); setSel(null) }
  const today = key(new Date().getFullYear(), new Date().getMonth(), new Date().getDate())
  const chip = (l: Leave) => `${l.name}${l.half_day ? ` (${l.half_day_session === 'second_half' ? 'PM' : 'AM'})` : ''}`

  const cells: (number | null)[] = [...Array(lead).fill(null), ...Array.from({ length: daysInMonth }, (_, i) => i + 1)]
  const selected = sel ? onDay(sel) : []

  return (
    <div className="p-6 mx-auto space-y-4">
      <PageHeader icon="🗓️" title="Leave Calendar" sub="Who is away, day by day — approved leave, and requests still waiting" />
      <div className="flex flex-wrap items-center gap-3">
        <button onClick={() => shift(-1)} className="px-3 py-1.5 border border-gray-200 rounded-lg text-sm">‹</button>
        <span className="font-semibold w-40 text-center">{first.toLocaleDateString('en-IN', { month: 'long', year: 'numeric' })}</span>
        <button onClick={() => shift(1)} className="px-3 py-1.5 border border-gray-200 rounded-lg text-sm">›</button>
        <button onClick={() => { setMonth(thisMonth()); setSel(null) }} className="text-xs text-indigo-600 hover:underline">This month</button>
        {depts.length > 0 && (
          <select value={dept} onChange={e => setDept(e.target.value)} className="ml-auto border border-gray-200 rounded-lg px-2 py-1.5 text-sm">
            <option value="">All departments</option>{depts.map(d => <option key={d}>{d}</option>)}
          </select>
        )}
      </div>

      <div className="grid lg:grid-cols-[1fr_280px] gap-4 items-start">
        <div className="bg-white border border-gray-200 rounded-xl overflow-hidden">
          <div className="grid grid-cols-7 text-center text-[11px] font-medium text-gray-400 border-b border-gray-100">
            {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(d => <div key={d} className="py-2">{d}</div>)}
          </div>
          <div className={`grid grid-cols-7 ${data ? '' : 'opacity-50'}`}>
            {cells.map((d, i) => {
              if (d === null) return <div key={`b${i}`} className="min-h-[88px] border-b border-r border-gray-100 bg-gray-50/60" />
              const k = key(y, m - 1, d); const list = onDay(k); const h = holiday[k]
              return (
                <button key={k} onClick={() => setSel(k)} className={`min-h-[88px] p-1 text-left border-b border-r border-gray-100 align-top hover:bg-gray-50 ${h ? 'bg-rose-50' : ''} ${sel === k ? 'ring-2 ring-inset ring-indigo-400' : ''}`}>
                  <span className={`inline-flex h-5 w-5 items-center justify-center rounded-full text-[11px] ${k === today ? 'bg-indigo-600 text-white font-semibold' : 'text-gray-600'}`}>{d}</span>
                  {h && <div className="truncate rounded bg-rose-100 px-1 text-[10px] font-medium text-rose-700" title={h}>🎉 {h}</div>}
                  <div className="mt-0.5 space-y-0.5">
                    {list.slice(0, 3).map(l => <div key={l.id} className={`truncate rounded px-1 text-[10px] ${COLOR[l.color] ?? COLOR.info} ${l.status === 'pending' ? 'opacity-60 italic' : ''}`} title={`${chip(l)} · ${l.type}${l.status === 'pending' ? ' (waiting)' : ''}`}>{chip(l)}</div>)}
                    {list.length > 3 && <div className="text-[10px] text-gray-500 px-1">+{list.length - 3} more</div>}
                  </div>
                </button>
              )
            })}
          </div>
        </div>

        <aside className="bg-white border border-gray-200 rounded-xl p-4 text-sm space-y-2">
          {sel ? (<>
            <p className="font-semibold">{new Date(sel + 'T00:00').toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long' })}</p>
            {holiday[sel] && <p className="rounded-lg bg-rose-50 px-3 py-1.5 text-rose-700 text-xs font-medium">🎉 Holiday — {holiday[sel]}</p>}
            {selected.length === 0 ? <p className="text-gray-400 text-sm">Nobody is on leave.</p> : selected.map(l => (
              <div key={l.id} className="flex items-center justify-between">
                <span>{l.name}{l.department && <span className="text-xs text-gray-400"> · {l.department}</span>}</span>
                <span className="text-xs text-gray-500">{l.type}{l.half_day ? ` · ${l.half_day_session === 'second_half' ? 'afternoon' : 'morning'}` : ''}{l.status === 'pending' ? ' · waiting' : ''}</span>
              </div>))}
          </>) : <p className="text-gray-400 text-sm">Pick a day to see who is away.</p>}
          <p className="pt-2 border-t border-gray-100 text-[11px] text-gray-400">Faded, italic names are requests still waiting for approval. {data && !data.can_see_types && 'Leave types are visible to approvers only.'}</p>
        </aside>
      </div>
    </div>
  )
}
