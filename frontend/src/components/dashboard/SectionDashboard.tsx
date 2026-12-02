import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'

interface Kpi { label: string; value: number | string; format?: 'money' | 'percent'; tone?: 'green' | 'red' | 'amber'; link?: string; sub?: { label: string; value: number | string; format?: 'money' | 'percent'; link?: string } }
interface Line_ { label: string; color: string; points: { date: string; value: number }[] }
interface Payload {
  title: string; range_days: number; kpis: Kpi[]
  series: { title: string; lines: Line_[] }
  lists: { title: string; columns: string[]; rows: (string | number)[][] }[]
  filters?: { from: string; to: string; staff_id: number | null; staff: { id: number; name: string }[] }
}

const TONE: Record<string, string> = { green: 'text-green-700', red: 'text-red-600', amber: 'text-amber-600' }

export function formatKpi(k: Kpi): string {
  const n = typeof k.value === 'number' ? k.value : Number(k.value)
  if (Number.isNaN(n)) return String(k.value)
  if (k.format === 'money') return `₹${n.toLocaleString('en-IN', { maximumFractionDigits: 2 })}`
  if (k.format === 'percent') return `${n}%`
  return n.toLocaleString('en-IN')
}

/**
 * One dashboard for any section: headline numbers, a 30-day trend and a few top lists. The server (SectionDashboardController) decides
 * the content; each section's page only says which endpoint to call — so Tasks, Meta Ads, Instagram, Messenger and AI Agent each get
 * their own dashboard inside their own sidebar group.
 */
const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const ago = (n: number) => { const d = new Date(); d.setDate(d.getDate() - n); return ymd(d) }
const PRESETS: { id: string; label: string; range: () => [string, string] }[] = [
  { id: 'today', label: 'Today', range: () => [ago(0), ago(0)] },
  { id: 'yesterday', label: 'Yesterday', range: () => [ago(1), ago(1)] },
  { id: '7d', label: 'Last 7 days', range: () => [ago(6), ago(0)] },
  { id: '30d', label: 'Last 30 days', range: () => [ago(29), ago(0)] },
  { id: 'month', label: 'This month', range: () => { const d = new Date(); d.setDate(1); return [ymd(d), ago(0)] } },
]

export default function SectionDashboard({ endpoint, params, icon, name, withFilters }: { endpoint: string; params?: Record<string, string>; icon: string; name: string; withFilters?: boolean }) {
  // date + staff filter (Leads dashboard): the server answers for exactly these dates and this person
  const [preset, setPreset] = useState('today')
  const [range, setRange] = useState<[string, string]>(() => PRESETS[0].range())
  const [staff, setStaff] = useState('')
  const q = withFilters ? { from: range[0], to: range[1], ...(staff ? { staff_id: staff } : {}) } : {}
  const [data, setData] = useState<Payload | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let live = true
    setLoading(true); setError(null)
    api.get(endpoint, { params: { ...params, ...q } })
      .then(r => { if (live) setData(r.data) })
      .catch(e => { if (live) setError(e?.response?.data?.message ?? 'Could not load the dashboard.') })
      .finally(() => { if (live) setLoading(false) })
    return () => { live = false }
  }, [endpoint, JSON.stringify(params), JSON.stringify(q)])  // eslint-disable-line react-hooks/exhaustive-deps

  // one row per day, one key per line, for recharts
  const chart = data ? data.series.lines[0]?.points.map((p, i) => ({
    date: p.date.slice(5),
    ...Object.fromEntries(data.series.lines.map(l => [l.label, l.points[i]?.value ?? 0])),
  })) ?? [] : []

  return (
    <div className="p-6 space-y-6" data-testid="section-dashboard">
      <div>
        <h1 className="page-title">{icon} {name} Dashboard</h1>
        <p className="page-sub">{data?.title ?? 'Loading…'}</p>
      </div>

      {withFilters && (
        <div className="card p-3 flex flex-wrap items-center gap-2" data-testid="dash-filters">
          <div className="flex flex-wrap gap-1.5">
            {PRESETS.map((p) => (
              <button key={p.id} type="button" onClick={() => { setPreset(p.id); setRange(p.range()) }}
                className={`px-3 py-1 text-xs rounded-full border ${preset === p.id ? 'bg-brand-500 text-white border-brand-500' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{p.label}</button>
            ))}
          </div>
          <div className="flex items-center gap-1.5 text-xs text-gray-500">
            <input type="date" className="input !py-1 !w-auto" value={range[0]} max={range[1]} onChange={(e) => { setPreset('custom'); setRange([e.target.value, range[1]]) }} />
            <span>to</span>
            <input type="date" className="input !py-1 !w-auto" value={range[1]} min={range[0]} onChange={(e) => { setPreset('custom'); setRange([range[0], e.target.value]) }} />
          </div>
          {(data?.filters?.staff?.length ?? 0) > 0 && (
            <select className="input !py-1 !w-auto ml-auto" value={staff} onChange={(e) => setStaff(e.target.value)} data-testid="dash-staff">
              <option value="">All staff</option>
              {data!.filters!.staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          )}
        </div>
      )}

      {loading && !data ? <div className="flex justify-center py-16"><Spinner size="lg" /></div>
        : error ? <div className="card p-6 text-sm text-red-600" data-testid="dash-error">{error}</div>
        : data && (
          <>
            <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-3">
              {data.kpis.map(k => (
                // a card with a link opens the Leads list already filtered to what it counts; its smaller number does the same for its own part
                <div key={k.label} className={`card p-4 ${k.link ? 'hover:border-brand-300 transition-colors' : ''}`} data-testid="kpi">
                  {(() => {
                    const head = (<>
                      <div className="text-[11px] font-medium text-gray-500 uppercase tracking-wide">{k.label}</div>
                      <div className={`text-2xl font-bold mt-1 ${k.tone ? TONE[k.tone] : 'text-gray-900'}`}>{formatKpi(k)}</div>
                    </>)
                    return k.link ? <Link to={k.link} className="block" title="Show these leads">{head}</Link> : head
                  })()}
                  {k.sub && (() => {
                    const row = (<>
                      <span className="text-[11px] text-gray-500">{k.sub.label}</span>
                      <span className="text-sm font-semibold text-gray-700">{formatKpi(k.sub as Kpi)}</span>
                    </>)
                    const cls = 'mt-2 pt-2 border-t border-gray-100 flex items-baseline justify-between gap-2'
                    return k.sub.link ? <Link to={k.sub.link} className={`${cls} hover:text-brand-700`} data-testid="kpi-sub" title="Show these leads">{row}</Link> : <div className={cls} data-testid="kpi-sub">{row}</div>
                  })()}
                </div>
              ))}
            </div>

            <div className="card p-5">
              <h2 className="text-sm font-semibold text-gray-800 mb-3">{data.series.title} <span className="text-xs text-gray-400 font-normal">· last {data.range_days} days</span></h2>
              <div style={{ width: '100%', height: 240 }}>
                <ResponsiveContainer>
                  <LineChart data={chart}>
                    <CartesianGrid strokeDasharray="3 3" stroke="#f1f5f9" />
                    <XAxis dataKey="date" tick={{ fontSize: 11 }} interval={4} />
                    <YAxis tick={{ fontSize: 11 }} allowDecimals={false} width={44} />
                    <Tooltip />
                    <Legend />
                    {data.series.lines.map(l => <Line key={l.label} type="monotone" dataKey={l.label} stroke={l.color} strokeWidth={2} dot={false} />)}
                  </LineChart>
                </ResponsiveContainer>
              </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              {data.lists.map(list => (
                <div key={list.title} className="card p-5" data-testid="dash-list">
                  <h2 className="text-sm font-semibold text-gray-800 mb-3">{list.title}</h2>
                  {list.rows.length === 0 ? <p className="text-xs text-gray-400">Nothing here yet.</p> : (
                    <div className="overflow-x-auto">
                      <table className="w-full text-sm">
                        <thead><tr className="text-left text-[11px] uppercase text-gray-400">
                          {list.columns.map((c, i) => <th key={c} className={`pb-2 font-medium ${i > 0 ? 'text-right' : ''}`}>{c}</th>)}
                        </tr></thead>
                        <tbody className="divide-y divide-gray-100">
                          {list.rows.map((r, ri) => (
                            <tr key={ri}>{r.map((cell, ci) => <td key={ci} className={`py-2 ${ci > 0 ? 'text-right text-gray-600' : 'text-gray-900'}`}>{typeof cell === 'number' ? cell.toLocaleString('en-IN') : cell}</td>)}</tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              ))}
            </div>
          </>
        )}
    </div>
  )
}
