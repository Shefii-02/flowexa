import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { useWorkspace, WORKSPACE_LABELS } from '@/lib/workspace'
import { fmt } from '@/utils'

type Metric = { label: string; value: number | string; sub?: string | null; money?: boolean; tone?: 'good' | 'warn' | 'bad' | null }
type Row = { team: string; label: string; icon: string; period?: string; metrics: Metric[] }
const TONE = { good: 'text-green-600', warn: 'text-amber-600', bad: 'text-red-600' } as const
const fmtValue = (m: Metric) => typeof m.value === 'number' ? (m.money ? '₹' + Math.round(m.value).toLocaleString('en-IN') : fmt.number(m.value)) : m.value

/** Company Admin home: one row per team with its headline numbers. Each row opens that team's own view (the same switch as the header menu). */
export default function CompanyAdminHome() {
  const nav = useNavigate(); const ws = useWorkspace()
  const [rows, setRows] = useState<Row[] | null>(null); const [err, setErr] = useState(false)
  useEffect(() => { api.get('/company/overview').then(r => setRows(r.data.data)).catch(() => setErr(true)) }, [])
  const open = (team: string) => { ws.choose(team); nav('/dashboard') }
  if (err) return <div className="p-8 text-sm text-gray-500">Couldn't load the company overview — it's for the owner and company admins.</div>
  if (!rows) return <div className="flex justify-center py-20"><Spinner /></div>
  return (
    <div className="space-y-4">
      <div><h1 className="text-lg font-semibold text-gray-900">Company overview</h1><p className="text-xs text-gray-500">One line per team. Open a team to see its own home.</p></div>
      <div className="space-y-2">
        {rows.map(r => (
          <button key={r.team} onClick={() => open(r.team)} disabled={!ws.list.includes(r.team)} title={ws.list.includes(r.team) ? undefined : 'You do not have this team view'} className="w-full disabled:cursor-default flex flex-wrap items-center gap-x-8 gap-y-2 bg-white border border-gray-200 rounded-xl px-4 py-3 text-left hover:border-indigo-200">
            <span className="flex items-center gap-2 w-44"><span className="text-xl">{r.icon}</span><span><span className="block text-sm font-semibold text-gray-900">{r.label}</span><span className="block text-[11px] text-gray-400">{r.period ?? (WORKSPACE_LABELS[r.team] ?? '')}</span></span></span>
            {r.metrics.length === 0 ? <span className="text-xs text-gray-400">No data yet</span> : r.metrics.map(m => (
              <span key={m.label} className="min-w-[110px]"><span className="block text-[11px] text-gray-500">{m.label}</span><span className={`block text-lg font-semibold ${m.tone ? TONE[m.tone] : 'text-gray-900'}`}>{fmtValue(m)}</span>{m.sub && <span className="block text-[11px] text-gray-400">{m.sub}</span>}</span>))}
            <span className="ml-auto text-gray-300">›</span>
          </button>))}
      </div>
    </div>
  )
}
