// HR dashboard → "Staff-wise HR": pick dates, see every person's attendance / late / hours / leave in one table with a mini trend, the team's charts,
// and click a person for their own day-by-day charts. HR managers see everyone they may; anyone else only themselves (the server decides).
import { useEffect, useMemo, useState } from 'react'
import { Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, ComposedChart, Legend, Line, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { format, startOfMonth, subDays } from 'date-fns'
import { api } from '@/api/client'
import DateRangePicker from '@/components/ui/DateRangePicker'
import { Spinner } from '@/components/ui'
import { exportXlsx } from '@/lib/exportCsv'
import { fmt } from '@/utils'

type Person = {
  id: number; name: string; department: string | null; present: number; half_day: number; absent: number; leave: number; late_days: number; late_minutes: number
  overtime_minutes: number; worked_minutes: number; avg_hours: number | null; attendance_pct: number | null; spark: number[]
}
type Day = { date: string; present: number; late: number; absent: number; leave: number }
type Insights = {
  scope: 'company' | 'mine'; from: string; to: string; team: Person[]; days: Day[]; split: { name: string; value: number; color: string }[]; leave_by_type: { name: string; days: number }[]
  detail: null | { person: Person; leave_by_type: { name: string; days: number }[]; daily: { date: string; status: string; hours: number; late: number; overtime: number; clock_in: string | null; clock_out: string | null }[] }
}

const iso = (d: Date) => format(d, 'yyyy-MM-dd')
const hm = (m: number) => (m >= 60 ? `${Math.floor(m / 60)}h ${m % 60 ? `${m % 60}m` : ''}`.trim() : `${m}m`)
const STATUS_COLOR: Record<string, string> = { present: '#16a34a', half_day: '#84cc16', on_leave: '#3b82f6', absent: '#ef4444', weekly_off: '#cbd5e1', holiday: '#cbd5e1' }
const short = (d: string) => format(new Date(d + 'T00:00:00'), 'd MMM')

const Card = ({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) => (
  <div className="bg-white border border-gray-200 rounded-xl p-4">
    <div className="flex items-center justify-between mb-3"><h3 className="text-sm font-semibold text-gray-800">{title}</h3>{action}</div>
    {children}
  </div>
)
const Stat = ({ label, value, tone = 'text-gray-900' }: { label: string; value: string | number; tone?: string }) => (
  <div className="rounded-lg bg-gray-50 px-3 py-2"><p className="text-[11px] text-gray-500">{label}</p><p className={`text-lg font-semibold ${tone}`}>{value}</p></div>
)

function Spark({ data }: { data: number[] }) {
  if (data.length < 2) return <span className="text-gray-300">—</span>
  const max = Math.max(...data, 1)
  const pts = data.map((v, i) => `${(i / (data.length - 1)) * 70},${18 - (v / max) * 16}`).join(' ')
  return <svg width="72" height="20" aria-hidden><polyline points={pts} fill="none" stroke="#6366f1" strokeWidth="1.5" strokeLinejoin="round" /></svg>
}

const pctTone = (p: number | null) => p === null ? 'bg-gray-200' : p >= 90 ? 'bg-green-500' : p >= 75 ? 'bg-amber-400' : 'bg-red-500'

export default function HrStaffInsights() {
  const [from, setFrom] = useState(() => iso(subDays(new Date(), 29)))
  const [to, setTo] = useState(() => iso(new Date()))
  const [dept, setDept] = useState('')
  const [uid, setUid] = useState<number | null>(null)
  const [d, setD] = useState<Insights | null>(null)
  const [loading, setLoading] = useState(true)
  const [err, setErr] = useState(false)

  useEffect(() => {
    let off = false
    setLoading(true); setErr(false)
    api.get('/hr/staff-insights', { params: { from: from || undefined, to: to || undefined, user_id: uid ?? undefined } })
      .then(r => { if (!off) setD(r.data) }).catch(() => { if (!off) setErr(true) }).finally(() => { if (!off) setLoading(false) })
    return () => { off = true }
  }, [from, to, uid])

  const departments = useMemo(() => Array.from(new Set((d?.team ?? []).map(p => p.department).filter(Boolean) as string[])).sort(), [d])
  const rows = useMemo(() => (d?.team ?? []).filter(p => !dept || p.department === dept).sort((a, b) => (a.attendance_pct ?? 101) - (b.attendance_pct ?? 101)), [d, dept])

  const chip = (label: string, f: string, t: string) => (
    <button key={label} onClick={() => { setFrom(f); setTo(t) }} className={`text-xs px-2.5 py-1 rounded-full border ${from === f && to === t ? 'bg-indigo-600 border-indigo-600 text-white' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{label}</button>
  )
  const today = iso(new Date())

  return (
    <section className="space-y-3" aria-label="Staff-wise HR">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h2 className="text-base font-semibold text-gray-900">Staff-wise HR</h2><p className="text-xs text-gray-500">Attendance, late arrivals, hours and leave for every person — click a name for their charts.</p></div>
        <div className="flex flex-wrap items-end gap-2">
          <div className="flex gap-1.5 pb-1">{chip('7 days', iso(subDays(new Date(), 6)), today)}{chip('30 days', iso(subDays(new Date(), 29)), today)}{chip('This month', iso(startOfMonth(new Date())), today)}</div>
          <DateRangePicker label="Dates" from={from} to={to} onChange={(f, t) => { setFrom(f); setTo(t) }} />
          {departments.length > 0 && (
            <label className="block text-xs text-gray-500">Department
              <select className="block mt-1 text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white" value={dept} onChange={e => setDept(e.target.value)}>
                <option value="">All departments</option>{departments.map(x => <option key={x}>{x}</option>)}
              </select>
            </label>)}
        </div>
      </div>

      {loading && !d ? <div className="flex justify-center py-10"><Spinner /></div> : err || !d ? <p className="text-sm text-red-500">Could not load the staff figures.</p> : (
        <>
          {d.scope === 'mine' && <p className="text-xs text-gray-500 bg-indigo-50 border border-indigo-100 rounded-lg px-3 py-2">Showing only your own record.</p>}

          <div className="grid lg:grid-cols-3 gap-3">
            <Card title="Attendance mix">
              {d.split.every(s => s.value === 0) ? <p className="text-sm text-gray-400 py-8 text-center">No attendance in these dates.</p> : (
                <div className="flex items-center gap-3">
                  <div className="w-36 h-36 shrink-0">
                    <ResponsiveContainer><PieChart><Pie data={d.split.filter(s => s.value > 0)} dataKey="value" nameKey="name" innerRadius={34} outerRadius={60} paddingAngle={2}>{d.split.filter(s => s.value > 0).map(s => <Cell key={s.name} fill={s.color} />)}</Pie><Tooltip /></PieChart></ResponsiveContainer>
                  </div>
                  <ul className="text-sm space-y-1">{d.split.map(s => <li key={s.name} className="flex items-center gap-2"><span className="w-2.5 h-2.5 rounded-full" style={{ background: s.color }} />{s.name}<span className="text-gray-400">{s.value}</span></li>)}</ul>
                </div>)}
            </Card>
            <div className="lg:col-span-2">
              <Card title="Day by day">
                <div className="h-44">
                  <ResponsiveContainer>
                    <AreaChart data={d.days} margin={{ left: -20, right: 8, top: 4 }}>
                      <CartesianGrid strokeDasharray="3 3" vertical={false} /><XAxis dataKey="date" tickFormatter={short} fontSize={11} minTickGap={24} /><YAxis allowDecimals={false} fontSize={11} />
                      <Tooltip labelFormatter={(l) => fmt.date(String(l))} /><Legend iconType="circle" wrapperStyle={{ fontSize: 11 }} />
                      <Area type="monotone" dataKey="present" name="In" stroke="#16a34a" fill="#16a34a22" /><Area type="monotone" dataKey="late" name="Late" stroke="#f59e0b" fill="#f59e0b22" />
                      <Area type="monotone" dataKey="leave" name="Leave" stroke="#3b82f6" fill="#3b82f622" /><Area type="monotone" dataKey="absent" name="Absent" stroke="#ef4444" fill="#ef444422" />
                    </AreaChart>
                  </ResponsiveContainer>
                </div>
              </Card>
            </div>
          </div>

          <Card title={`People (${rows.length})`} action={<button className="text-xs text-gray-400 hover:text-indigo-600" onClick={() => exportXlsx('staff-hr', [['Name', 'Department', 'Present', 'Half days', 'Absent', 'Leave', 'Late days', 'Late minutes', 'Overtime minutes', 'Hours worked', 'Avg hours/day', 'Attendance %'], ...rows.map(p => [p.name, p.department ?? '', p.present, p.half_day, p.absent, p.leave, p.late_days, p.late_minutes, p.overtime_minutes, Math.round(p.worked_minutes / 6) / 10, p.avg_hours ?? '', p.attendance_pct ?? ''])])}>⬇ Excel</button>}>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead><tr className="text-left text-gray-400 border-b border-gray-100"><th className="p-2">Person</th><th className="p-2 w-40">Attendance</th><th className="p-2">Present</th><th className="p-2">Absent</th><th className="p-2">Leave</th><th className="p-2">Late</th><th className="p-2">Avg hrs/day</th><th className="p-2">Overtime</th><th className="p-2">Hours trend</th></tr></thead>
                <tbody>
                  {rows.map(p => (
                    <tr key={p.id} onClick={() => setUid(uid === p.id ? null : p.id)} className={`border-b border-gray-50 cursor-pointer hover:bg-indigo-50/40 ${uid === p.id ? 'bg-indigo-50/60' : ''}`}>
                      <td className="p-2"><span className="font-medium text-gray-800">{p.name}</span>{p.department && <span className="block text-[11px] text-gray-400">{p.department}</span>}</td>
                      <td className="p-2"><div className="flex items-center gap-2"><div className="h-1.5 w-20 rounded-full bg-gray-100 overflow-hidden"><div className={`h-full ${pctTone(p.attendance_pct)}`} style={{ width: `${p.attendance_pct ?? 0}%` }} /></div><span className="text-xs text-gray-600">{p.attendance_pct === null ? '—' : `${p.attendance_pct}%`}</span></div></td>
                      <td className="p-2 text-green-700">{p.present + p.half_day}</td>
                      <td className={`p-2 ${p.absent ? 'text-red-600 font-medium' : 'text-gray-400'}`}>{p.absent}</td>
                      <td className="p-2 text-blue-600">{p.leave || <span className="text-gray-300">0</span>}</td>
                      <td className={`p-2 ${p.late_days ? 'text-amber-600' : 'text-gray-400'}`}>{p.late_days ? `${p.late_days}× · ${hm(p.late_minutes)}` : 0}</td>
                      <td className="p-2">{p.avg_hours ?? '—'}</td>
                      <td className="p-2">{p.overtime_minutes ? hm(p.overtime_minutes) : <span className="text-gray-300">—</span>}</td>
                      <td className="p-2"><Spark data={p.spark} /></td>
                    </tr>
                  ))}
                  {rows.length === 0 && <tr><td colSpan={9} className="p-4 text-center text-gray-400">No staff for this filter.</td></tr>}
                </tbody>
              </table>
            </div>
          </Card>

          {uid !== null && d.detail && (
            <Card title={`${d.detail.person?.name ?? 'Person'} — ${fmt.date(d.from)} to ${fmt.date(d.to)}`} action={<button className="text-xs text-gray-500 hover:text-gray-800" onClick={() => setUid(null)}>Close ✕</button>}>
              {d.detail.person && (
                <div className="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-6 gap-2 mb-4">
                  <Stat label="Attendance" value={d.detail.person.attendance_pct === null ? '—' : `${d.detail.person.attendance_pct}%`} tone="text-indigo-600" />
                  <Stat label="Present days" value={d.detail.person.present + d.detail.person.half_day} tone="text-green-600" />
                  <Stat label="Absent" value={d.detail.person.absent} tone={d.detail.person.absent ? 'text-red-600' : 'text-gray-900'} />
                  <Stat label="Leave days" value={d.detail.person.leave} tone="text-blue-600" />
                  <Stat label="Late" value={d.detail.person.late_days ? `${d.detail.person.late_days}× (${hm(d.detail.person.late_minutes)})` : '0'} tone="text-amber-600" />
                  <Stat label="Hours worked" value={`${Math.round(d.detail.person.worked_minutes / 6) / 10}h`} />
                </div>)}
              <div className="grid lg:grid-cols-3 gap-4">
                <div className="lg:col-span-2">
                  <p className="text-xs font-medium text-gray-500 mb-1">Hours worked each day <span className="text-gray-400">· bar colour = status · line = minutes late</span></p>
                  <div className="h-52">
                    <ResponsiveContainer>
                      <ComposedChart data={d.detail.daily} margin={{ left: -16, right: 8, top: 4 }}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} /><XAxis dataKey="date" tickFormatter={short} fontSize={11} minTickGap={20} />
                        <YAxis yAxisId="h" fontSize={11} /><YAxis yAxisId="m" orientation="right" fontSize={11} />
                        <Tooltip labelFormatter={(l) => fmt.date(String(l))} formatter={(v, n) => [n === 'Late (min)' ? `${v} min` : `${v} h`, n]} />
                        <Bar yAxisId="h" dataKey="hours" name="Hours">{d.detail.daily.map(x => <Cell key={x.date} fill={STATUS_COLOR[x.status] ?? '#94a3b8'} />)}</Bar>
                        <Line yAxisId="m" type="monotone" dataKey="late" name="Late (min)" stroke="#f59e0b" dot={false} strokeWidth={2} />
                      </ComposedChart>
                    </ResponsiveContainer>
                  </div>
                  <div className="flex flex-wrap gap-3 mt-1 text-[11px] text-gray-500">{(['present', 'half_day', 'on_leave', 'absent'] as const).map(s => <span key={s} className="flex items-center gap-1"><span className="w-2.5 h-2.5 rounded-sm" style={{ background: STATUS_COLOR[s] }} />{s.replace('_', ' ')}</span>)}</div>
                </div>
                <div>
                  <p className="text-xs font-medium text-gray-500 mb-1">Leave taken by type</p>
                  {d.detail.leave_by_type.length === 0 ? <p className="text-sm text-gray-400 py-10 text-center">No approved leave in these dates.</p> : (
                    <div className="h-52"><ResponsiveContainer><BarChart data={d.detail.leave_by_type} layout="vertical" margin={{ left: 8, right: 12 }}><CartesianGrid strokeDasharray="3 3" horizontal={false} /><XAxis type="number" fontSize={11} allowDecimals={false} /><YAxis type="category" dataKey="name" fontSize={11} width={90} /><Tooltip /><Bar dataKey="days" name="Days" fill="#3b82f6" radius={[0, 4, 4, 0]} /></BarChart></ResponsiveContainer></div>)}
                </div>
              </div>
              <details className="mt-3 text-sm">
                <summary className="cursor-pointer text-xs text-gray-500">Day list ({d.detail.daily.length})</summary>
                <table className="w-full mt-2 text-xs"><thead><tr className="text-left text-gray-400"><th className="p-1.5">Date</th><th className="p-1.5">Status</th><th className="p-1.5">In</th><th className="p-1.5">Out</th><th className="p-1.5">Hours</th><th className="p-1.5">Late</th><th className="p-1.5">Overtime</th></tr></thead>
                  <tbody>{[...d.detail.daily].reverse().map(x => <tr key={x.date} className="border-t border-gray-50"><td className="p-1.5">{fmt.date(x.date)}</td><td className="p-1.5"><span className="inline-block w-2 h-2 rounded-full mr-1" style={{ background: STATUS_COLOR[x.status] ?? '#94a3b8' }} />{x.status.replace('_', ' ')}</td><td className="p-1.5">{x.clock_in ?? '—'}</td><td className="p-1.5">{x.clock_out ?? '—'}</td><td className="p-1.5">{x.hours || '—'}</td><td className="p-1.5 text-amber-600">{x.late ? `${x.late}m` : ''}</td><td className="p-1.5">{x.overtime ? `${x.overtime}m` : ''}</td></tr>)}</tbody>
                </table>
              </details>
            </Card>
          )}
          {uid !== null && !d.detail && !loading && <p className="text-xs text-gray-400">That person's detail is not available to you.</p>}
        </>
      )}
    </section>
  )
}
