// A date filter: quick presets plus a start and an end date. `from` / `to` are "YYYY-MM-DD"; both empty = no limit ("All time" preset).
import { useState } from 'react'

const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const ago = (n: number) => { const d = new Date(); d.setDate(d.getDate() - n); return ymd(d) }
export const RANGE_PRESETS: { id: string; label: string; range: () => [string, string] }[] = [
  { id: 'today', label: 'Today', range: () => [ago(0), ago(0)] },
  { id: 'yesterday', label: 'Yesterday', range: () => [ago(1), ago(1)] },
  { id: '7d', label: 'Last 7 days', range: () => [ago(6), ago(0)] },
  { id: '30d', label: 'Last 30 days', range: () => [ago(29), ago(0)] },
  { id: 'month', label: 'This month', range: () => { const d = new Date(); d.setDate(1); return [ymd(d), ago(0)] } },
  { id: 'all', label: 'All time', range: () => ['', ''] },
]

export default function DateRangeBar({ from, to, onChange, allowAll = false, initial = 'today' }: {
  from: string; to: string; onChange: (from: string, to: string) => void; allowAll?: boolean; initial?: string
}) {
  const [preset, setPreset] = useState(initial)
  const presets = RANGE_PRESETS.filter((p) => allowAll || p.id !== 'all')
  return (
    <div className="card p-3 flex flex-wrap items-center gap-2" data-testid="date-range-bar">
      <div className="flex flex-wrap gap-1.5">
        {presets.map((p) => (
          <button key={p.id} type="button" onClick={() => { setPreset(p.id); const [a, b] = p.range(); onChange(a, b) }}
            className={`px-3 py-1 text-xs rounded-full border ${preset === p.id ? 'bg-brand-500 text-white border-brand-500' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{p.label}</button>
        ))}
      </div>
      <div className="flex items-center gap-1.5 text-xs text-gray-500">
        <label className="flex items-center gap-1">From <input type="date" className="input !py-1 !w-auto" value={from} max={to || undefined} onChange={(e) => { setPreset('custom'); onChange(e.target.value, to) }} /></label>
        <label className="flex items-center gap-1">To <input type="date" className="input !py-1 !w-auto" value={to} min={from || undefined} onChange={(e) => { setPreset('custom'); onChange(from, e.target.value) }} /></label>
      </div>
    </div>
  )
}
