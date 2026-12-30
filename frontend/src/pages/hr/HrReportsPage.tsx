// HR → Reports: the reports an HR team needs, in one place. Pick a report on the left, choose the dates (one calendar) and, if you like, one person
// or department; see the totals, a chart and the table, and download it to Excel. Everyone gets the same screen — the server only returns the
// people a person may see, so a staff member sees their own figures.
import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { format, startOfMonth, subDays } from 'date-fns'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import DateRangePicker from '@/components/ui/DateRangePicker'
import { Spinner } from '@/components/ui'
import { exportXlsx } from '@/lib/exportCsv'
import { fmt, getError } from '@/utils'
import { PageHeader } from './hrShared'

type Col = { key: string; label: string; type: 'text' | 'int' | 'hours' | 'money' | 'pct' | 'date' }
type Cat = { group: string; key: string; title: string; desc: string }
type Report = {
  key: string; title: string; from: string; to: string; scope: 'company' | 'mine'; columns: Col[]; rows: Record<string, any>[]; totals: Record<string, any> | null
  chart: null | { x: string; data?: Record<string, any>[]; series: { key: string; label: string; color: string }[] }
}

const iso = (d: Date) => format(d, 'yyyy-MM-dd')
const ICON: Record<string, string> = { Attendance: '🕒', Time: '⏱️', Leave: '🌴', Payroll: '💰' }
const inr = (n: number) => '₹' + Math.round(n).toLocaleString('en-IN')

/** One cell, formatted by its column type (a blank stays blank). */
function cell(v: any, t: Col['type']): string {
  if (v === null || v === undefined || v === '') return '—'
  switch (t) {
    case 'int': return String(v)
    case 'hours': return String(v)
    case 'money': return inr(Number(v))
    case 'pct': return `${v}%`
    case 'date': return /^\d{4}-\d{2}-\d{2}/.test(String(v)) ? fmt.date(String(v).slice(0, 10)) : String(v)
    default: return String(v)
  }
}

export default function HrReportsPage() {
  const [params, setParams] = useSearchParams()
  const [cat, setCat] = useState<Cat[]>([])
  const [from, setFrom] = useState(() => iso(subDays(new Date(), 29)))
  const [to, setTo] = useState(() => iso(new Date()))
  const [userId, setUserId] = useState('')
  const [dept, setDept] = useState('')
  const [staff, setStaff] = useState<{ id: number; name: string; department?: string | null }[]>([])
  const [data, setData] = useState<Report | null>(null)
  const [loading, setLoading] = useState(false)

  useEffect(() => { api.get('/hr/reports').then(r => setCat(r.data?.reports ?? [])).catch(e => toast.error(getError(e))) }, [])
  useEffect(() => { api.get('/hr/staff-profiles').then(r => setStaff((r.data?.data ?? []).map((x: any) => x.user).filter(Boolean))).catch(() => setStaff([])) }, [])
  const key = params.get('report') && cat.some(c => c.key === params.get('report')) ? params.get('report')! : (cat[0]?.key ?? '')

  useEffect(() => {
    if (!key) return
    let off = false
    setLoading(true)
    api.get(`/hr/reports/${key}`, { params: { from, to, user_id: userId || undefined, department: dept || undefined } })
      .then(r => { if (!off) setData(r.data) }).catch(e => { if (!off) { setData(null); toast.error(getError(e)) } }).finally(() => { if (!off) setLoading(false) })
    return () => { off = true }
  }, [key, from, to, userId, dept])

  const groups = useMemo(() => Array.from(new Set(cat.map(c => c.group))).map(g => ({ group: g, items: cat.filter(c => c.group === g) })), [cat])
  const departments = useMemo(() => Array.from(new Set(staff.map(s => s.department).filter(Boolean) as string[])).sort(), [staff])
  const current = cat.find(c => c.key === key)
  const chartData = data?.chart ? (data.chart.data ?? data.rows.slice(0, 25)) : []

  const download = () => {
    if (!data) return
    const head = data.columns.map(c => c.label)
    const body = data.rows.map(r => data.columns.map(c => (r[c.key] ?? '') as string | number))
    const total = data.totals ? [data.columns.map((c, i) => (i === 0 ? 'Total' : (data.totals![c.key] ?? '')) as string | number)] : []
    void exportXlsx(`hr-${data.key}-${data.from}-to-${data.to}`, [head, ...body, ...total], data.title.slice(0, 30))
  }
  const chip = (label: string, f: string, t: string) => (
    <button key={label} onClick={() => { setFrom(f); setTo(t) }} className={`text-xs px-2.5 py-1 rounded-full border ${from === f && to === t ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{label}</button>
  )
  const today = iso(new Date())

  return (
    <div className="space-y-4">
      <PageHeader icon="📑" title="HR Reports" sub="Attendance, late arrivals, overtime, breaks, leave and payroll — for any dates, one person or the whole team" />
      <div className="grid gap-4 lg:grid-cols-[230px_1fr] items-start">
        <nav className="bg-white border border-gray-200 rounded-xl p-2 space-y-3" aria-label="Reports">
          {groups.map(g => (
            <div key={g.group}>
              <p className="px-2 pt-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">{ICON[g.group] ?? '📊'} {g.group}</p>
              {g.items.map(c => (
                <button key={c.key} onClick={() => setParams(p => { const n = new URLSearchParams(p); n.set('report', c.key); return n })} title={c.desc}
                  className={`w-full text-left rounded-lg px-2.5 py-1.5 text-sm ${c.key === key ? 'bg-indigo-50 text-indigo-700 font-medium' : 'text-gray-700 hover:bg-gray-50'}`}>{c.title}</button>
              ))}
            </div>
          ))}
        </nav>

        <div className="space-y-3 min-w-0">
          <div className="bg-white border border-gray-200 rounded-xl p-3 flex flex-wrap items-end gap-3">
            <div className="flex gap-1.5 pb-1">{chip('7 days', iso(subDays(new Date(), 6)), today)}{chip('30 days', iso(subDays(new Date(), 29)), today)}{chip('This month', iso(startOfMonth(new Date())), today)}</div>
            <DateRangePicker label="Dates" from={from} to={to} onChange={(f, t) => { setFrom(f); setTo(t) }} />
            {staff.length > 1 && (
              <label className="block text-xs text-gray-500">Staff
                <select className="block mt-1 text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white" value={userId} onChange={e => setUserId(e.target.value)}>
                  <option value="">Everyone</option>{staff.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
                </select>
              </label>)}
            {departments.length > 0 && (
              <label className="block text-xs text-gray-500">Department
                <select className="block mt-1 text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white" value={dept} onChange={e => setDept(e.target.value)}>
                  <option value="">All departments</option>{departments.map(d => <option key={d}>{d}</option>)}
                </select>
              </label>)}
            <button onClick={download} disabled={!data || data.rows.length === 0} className="ml-auto text-sm border border-gray-200 rounded-lg px-3 py-2 text-gray-600 hover:bg-gray-50 disabled:opacity-40">⬇ Excel</button>
          </div>

          {current && <p className="text-xs text-gray-500">{current.desc}{data?.scope === 'mine' ? ' · Showing only your own figures.' : ''}</p>}
          {loading && !data ? <div className="flex justify-center py-16"><Spinner /></div> : !data ? null : data.rows.length === 0 ? (
            <div className="bg-white border border-gray-200 rounded-xl p-10 text-center text-sm text-gray-400">Nothing to report for these dates.</div>
          ) : (
            <>
              {data.totals && (
                <div className="grid grid-cols-2 gap-2 md:grid-cols-4 xl:grid-cols-6">
                  {data.columns.filter(c => c.type !== 'text' && c.type !== 'date' && c.type !== 'pct' && data.totals![c.key] !== undefined).slice(0, 6).map(c => (
                    <div key={c.key} className="rounded-xl border border-gray-200 bg-white p-3"><p className="text-[11px] text-gray-500">{c.label}</p><p className="text-lg font-semibold text-gray-900">{cell(data.totals![c.key], c.type)}</p></div>
                  ))}
                </div>)}
              {data.chart && chartData.length > 0 && (
                <div className="bg-white border border-gray-200 rounded-xl p-4">
                  <div className="h-56">
                    <ResponsiveContainer>
                      <BarChart data={chartData} margin={{ left: -12, right: 8, top: 4 }}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} /><XAxis dataKey={data.chart.x} fontSize={11} interval="preserveStartEnd" minTickGap={16} /><YAxis fontSize={11} allowDecimals />
                        <Tooltip /><Legend iconType="circle" wrapperStyle={{ fontSize: 11 }} />
                        {data.chart.series.map(s => <Bar key={s.key} dataKey={s.key} name={s.label} fill={s.color} radius={[3, 3, 0, 0]} />)}
                      </BarChart>
                    </ResponsiveContainer>
                  </div>
                </div>)}
              <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
                <table className="w-full text-sm">
                  <thead><tr className="text-left text-gray-400 border-b border-gray-100">{data.columns.map(c => <th key={c.key} className={`p-2 whitespace-nowrap ${['int', 'hours', 'money', 'pct'].includes(c.type) ? 'text-right' : ''}`}>{c.label}</th>)}</tr></thead>
                  <tbody>
                    {data.rows.map((r, i) => (
                      <tr key={i} className="border-b border-gray-50">
                        {data.columns.map(c => <td key={c.key} className={`p-2 ${['int', 'hours', 'money', 'pct'].includes(c.type) ? 'text-right tabular-nums' : ''} ${c.key === 'name' || c.key === 'period' || c.key === 'date' ? 'font-medium text-gray-800' : 'text-gray-700'}`}>{cell(r[c.key], c.type)}</td>)}
                      </tr>
                    ))}
                    {data.totals && (
                      <tr className="bg-gray-50 font-semibold text-gray-800">
                        {data.columns.map((c, i) => <td key={c.key} className={`p-2 ${['int', 'hours', 'money', 'pct'].includes(c.type) ? 'text-right tabular-nums' : ''}`}>{i === 0 ? 'Total' : data.totals![c.key] !== undefined ? cell(data.totals![c.key], c.type) : ''}</td>)}
                      </tr>)}
                  </tbody>
                </table>
              </div>
              <p className="text-[11px] text-gray-400">Entries marked as test are left out. {data.rows.length} row{data.rows.length === 1 ? '' : 's'} · {fmt.date(data.from)} → {fmt.date(data.to)}</p>
            </>
          )}
        </div>
      </div>
    </div>
  )
}
