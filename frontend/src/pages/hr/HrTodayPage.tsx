import { useCallback, useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { PageTitle } from './hrPeople'

type Row = { id: number; name: string; shift: string | null; clock_in: string | null; status: string; late_minutes: number; wfh: boolean }
const LABEL: Record<string, [string, string]> = {
  absent: ['Absent', 'bg-red-50 text-red-700'], late: ['Late', 'bg-amber-50 text-amber-700'], not_in: ['Not in yet', 'bg-gray-100 text-gray-600'], on_break: ['On break', 'bg-purple-50 text-purple-700'],
  on_leave: ['On leave', 'bg-blue-50 text-blue-700'], present: ['In', 'bg-green-50 text-green-700'], weekly_off: ['No clock-in (off)', 'bg-gray-50 text-gray-400'],
}
const FILTERS: [string, string, (r: Row) => boolean][] = [
  ['all', 'Everyone', () => true], ['problems', 'Needs attention', r => ['absent', 'late', 'not_in'].includes(r.status)], ['in', 'In', r => ['present', 'late', 'on_break'].includes(r.status)],
  ['late', 'Late', r => r.status === 'late'], ['break', 'On break', r => r.status === 'on_break'], ['leave', 'On leave', r => r.status === 'on_leave'], ['wfh', 'Working from home', r => r.wfh],
]

/** HR presence board for today: who is in, late, on break, on leave or working from home. (Staff Availability is the leads-routing screen — not this.) */
export default function HrTodayPage() {
  const nav = useNavigate()
  const [rows, setRows] = useState<Row[] | null>(null)
  const [f, setF] = useState('all')
  const load = useCallback(() => { api.get('/hr/overview', { params: { range: 'today' } }).then(r => setRows(r.data?.board ?? [])).catch(() => setRows([])) }, [])
  useEffect(() => { load(); const t = setInterval(load, 60_000); return () => clearInterval(t) }, [load])
  const counts = useMemo(() => Object.fromEntries(FILTERS.map(([k, , fn]) => [k, (rows ?? []).filter(fn).length])), [rows])
  if (!rows) return <div className="flex justify-center py-20"><Spinner /></div>
  const test = FILTERS.find(x => x[0] === f)![2]
  return (
    <div className="space-y-4">
      <PageTitle sub="Live — refreshes every minute. Problems come first.">Today — who's in</PageTitle>
      <div className="flex flex-wrap gap-1.5">{FILTERS.map(([k, l]) => <button key={k} onClick={() => setF(k)} className={`px-3 py-1 rounded-full text-xs border ${f === k ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{l} <b>{counts[k]}</b></button>)}</div>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Name', 'Shift', 'Clock-in', 'Late by', 'Status'].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows.filter(test).length === 0 && <tr><td colSpan={5} className="px-3 py-8 text-center text-gray-400">Nobody here.</td></tr>}
            {rows.filter(test).map(r => { const [l, c] = LABEL[r.status] ?? [r.status, 'bg-gray-100 text-gray-600']; return (
              <tr key={r.id} className="border-b border-gray-50"><td className="px-3 py-2 font-medium"><button onClick={() => nav(`/hr/employees/${r.id}`)} className="hover:text-indigo-700 hover:underline">{r.name}</button></td><td className="px-3">{r.shift ?? '—'}</td><td className="px-3">{r.clock_in ?? '—'}</td>
                <td className={`px-3 ${r.late_minutes > 0 ? 'text-amber-700' : 'text-gray-300'}`}>{r.late_minutes > 0 ? `${r.late_minutes} min` : '—'}</td>
                <td className="px-3"><span className={`text-xs px-2 py-0.5 rounded-full ${c}`}>{l}</span>{r.wfh && <span className="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-sky-50 text-sky-700">WFH</span>}</td></tr>) })}</tbody></table>
      </div>
    </div>
  )
}
