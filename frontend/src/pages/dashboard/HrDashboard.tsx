import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { ComposedChart, Bar, Line, XAxis, YAxis, CartesianGrid, Tooltip, ResponsiveContainer, Legend } from 'recharts'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt } from '@/utils'
import { exportXlsx as exportCsv } from '@/lib/exportCsv'
import HrStaffInsights from './HrStaffInsights'

// HR Home: attendance today, what needs action, the 30-day trend, the live board, leave, the payroll cycle, latecomers and headcount.
// No sales, plan, wallet or WhatsApp cards — those belong to other teams.
type Status = 'absent' | 'late' | 'not_in' | 'on_break' | 'on_leave' | 'present' | 'weekly_off'
type Overview = {
  range: string; scope: 'company' | 'mine'; departments: string[]; locations: string[]; next_payday: { date: string; days: number } | null
  strip: { headcount: number; present: number; present_pct: number | null; late: number; on_leave: number; absent: number; not_in: number; wfh: number; joiners_month: number }
  needs: { leave_pending: number; corrections: number; overtime: number; missed_clock_outs: number; expenses: number; payroll_draft: { period: string; net: number | null } | null }
  trend: { date: string; present: number; late: number; leave: number; absent: number; avg_hours: number | null }[]
  board: { id: number; name: string; shift: string | null; clock_in: string | null; status: Status; late_minutes: number; wfh: boolean }[]
  leave_week: { name: string; type: string; from: string; to: string }[]
  leave_split: { name: string; days: number }[]
  payroll: { period: string; status: string; net: number | null; prev_net: number | null; step: number } | null
  latecomers: { name: string; days: number; avg_minutes: number }[]
  headcount_mix: { name: string; count: number }[]
  anniversaries: { name: string; on: string; years: number }[]
  birthdays: { name: string; on: string }[]
  probation: { name: string; on: string }[]
  documents_expiring: { name: string; title: string; on: string }[]
  attrition: { month: string; count: number }[]
  missing_dates: { dob: number; joined: number }
}

const STATUS_STYLE: Record<Status, [string, string]> = {
  absent: ['Absent', 'bg-red-50 text-red-700'], late: ['Late', 'bg-amber-50 text-amber-700'], not_in: ['Not in yet', 'bg-gray-100 text-gray-600'], on_break: ['On break', 'bg-purple-50 text-purple-700'],
  on_leave: ['On leave', 'bg-blue-50 text-blue-700'], present: ['Present', 'bg-green-50 text-green-700'], weekly_off: ['No clock-in', 'bg-gray-50 text-gray-400'],
}
const STEPS = ['Generate', 'Review', 'Approve', 'Release']
/** Whole rupees everywhere (payroll totals are shown rounded on every page). */
const rupees = (n: number | null | undefined) => '₹' + Math.round(n ?? 0).toLocaleString('en-IN')
const PALETTE = ['#6366f1', '#0ea5e9', '#16a34a', '#d97706', '#ec4899', '#8b5cf6', '#14b8a6', '#6b7280']
function Donut({ data }: { data: { name: string; count: number }[] }) {
  const total = data.reduce((a, m) => a + m.count, 0) || 1
  let acc = 0
  return (
    <svg width="96" height="96" viewBox="0 0 36 36" className="shrink-0 -rotate-90">
      {data.map((m, i) => { const len = m.count / total * 100; const el = <circle key={m.name} cx="18" cy="18" r="15.915" fill="none" stroke={PALETTE[i % PALETTE.length]} strokeWidth="5" strokeDasharray={`${len} ${100 - len}`} strokeDashoffset={-acc} />; acc += len; return el })}
    </svg>)
}

const ExportBtn = ({ onClick }: { onClick: () => void }) => <button onClick={onClick} title="Export to Excel" className="text-xs text-gray-400 hover:text-indigo-600">⬇ Excel</button>
const Card = ({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) => (
  <div className="bg-white border border-gray-200 rounded-xl p-4">
    <div className="flex items-center justify-between mb-3"><h3 className="text-sm font-semibold text-gray-800">{title}</h3><span className="flex items-center gap-3">{action}</span></div>
    {children}
  </div>
)
const Kpi = ({ label, value, sub, tone = 'text-gray-900', to }: { label: string; value: string | number; sub?: string; tone?: string; to?: () => void }) => (
  <button onClick={to} disabled={!to} className="bg-white border border-gray-200 rounded-xl p-4 text-left enabled:hover:border-indigo-200">
    <p className="text-xs text-gray-500">{label}</p>
    <p className={`text-2xl font-semibold mt-1 ${tone}`}>{value}</p>
    {sub && <p className="text-xs text-gray-400 mt-0.5">{sub}</p>}
  </button>
)

export default function HrDashboard() {
  const nav = useNavigate()
  const [range, setRange] = useState<'today' | 'week' | 'month'>('today')
  const [dept, setDept] = useState('')
  const [loc, setLoc] = useState('')
  const [reload, setReload] = useState(0)
  const [d, setD] = useState<Overview | null>(null)
  const [err, setErr] = useState(false)

  useEffect(() => {
    let off = false
    setErr(false)
    api.get('/hr/overview', { params: { range, department: dept, location: loc } }).then(r => { if (!off) setD(r.data) }).catch(() => { if (!off) setErr(true) })
    return () => { off = true }
  }, [range, dept, loc, reload])

  if (err) return <div className="p-8 text-sm text-gray-500">Couldn't load the HR overview. Refresh to try again.</div>
  if (!d) return <div className="flex justify-center py-20"><Spinner /></div>

  const s = d.strip, n = d.needs
  // each row opens its page already filtered to what needs doing
  const needs: [string, number, string][] = [
    ['Leave requests to approve', n.leave_pending, '/hr/admin/leave?status=pending'],
    ['Attendance corrections', n.corrections, '/hr/admin/attendance-approvals?tab=corrections'],
    ['Overtime to approve', n.overtime, '/hr/admin/attendance-approvals?tab=overtime'],
    ['Missed clock-outs', n.missed_clock_outs, '/hr/admin/attendance-approvals?tab=missed'],
    ['Expense claims', n.expenses, '/hr/expense-claims?scope=all'],
  ]
  const approveAllOvertime = async () => {
    if (!window.confirm(`Approve all ${n.overtime} pending overtime entries?`)) return
    try {
      const r = await api.get('/hr/attendance/overtime', { params: { status: 'pending' } })
      const ids = (r.data?.data ?? []).map((x: any) => x.id)
      if (ids.length) await api.post('/hr/attendance/overtime/bulk', { ids, decision: 'approved' })
      toast.success('Overtime approved');
      setReload(v => v + 1)
    } catch { toast.error('Could not approve overtime.') }
  }
  const day = (x: string) => new Date(x).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
  const maxSplit = Math.max(1, ...d.leave_split.map(l => l.days)), maxMix = Math.max(1, ...d.headcount_mix.map(m => m.count))
  const p = d.payroll
  const change = p && p.prev_net ? Math.round(((p.net ?? 0) - p.prev_net) / p.prev_net * 100) : null

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <h1 className="text-lg font-semibold text-gray-900 mr-2">HR Home</h1>
        <div className="flex rounded-lg border border-gray-200 overflow-hidden text-xs">
          {(['today', 'week', 'month'] as const).map(r => <button key={r} onClick={() => setRange(r)} className={`px-3 py-1.5 capitalize ${range === r ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'}`}>{r === 'today' ? 'Today' : r === 'week' ? 'This week' : 'This month'}</button>)}
        </div>
        {d.departments.length > 0 && (
          <select value={dept} onChange={e => setDept(e.target.value)} className="text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white">
            <option value="">All departments</option>{d.departments.map(x => <option key={x} value={x}>{x}</option>)}
          </select>)}
        {d.locations.length > 0 && (
          <select value={loc} onChange={e => setLoc(e.target.value)} className="text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white">
            <option value="">All locations</option>{d.locations.map(x => <option key={x} value={x}>{x}</option>)}
          </select>)}
      </div>
      {d.scope === 'mine' && <p className="text-xs text-gray-500 bg-indigo-50 border border-indigo-100 rounded-lg px-3 py-2">Showing only your own record. Team figures are for HR managers.</p>}

      {/* Today strip */}
      <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-3">
        <Kpi label="Headcount" value={s.headcount} sub={`${s.joiners_month} joined this month`} to={() => nav('/staff/index')} />
        <Kpi label="Present" value={s.present} sub={s.present_pct != null ? `${s.present_pct}%` : undefined} tone="text-green-600" to={() => nav('/hr/admin/attendance')} />
        <Kpi label="Late" value={s.late} tone="text-amber-600" to={() => nav('/hr/admin/attendance')} />
        <Kpi label="On leave" value={s.on_leave} tone="text-blue-600" to={() => nav('/hr/leave-calendar')} />
        <Kpi label="Absent / not in" value={`${s.absent} / ${s.not_in}`} sub="absent counts after the shift ends" tone={s.absent ? 'text-red-600' : 'text-gray-900'} to={() => nav('/hr/admin/staff-availability')} />
        <Kpi label="Working from home" value={s.wfh} />
      </div>

      <div className="grid lg:grid-cols-3 gap-3">
        <Card title="Needs action">
          <ul className="space-y-1.5">
            {needs.map(([l, c, to]) => (
              <li key={l} className="flex items-center gap-2"><button onClick={() => nav(to)} className="flex-1 flex items-center justify-between text-sm text-gray-700 hover:text-indigo-700">
                <span>{l}</span><span className={`min-w-[1.5rem] text-center text-xs px-1.5 py-0.5 rounded-full ${c ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-400'}`}>{c}</span></button>
                {l.startsWith('Overtime') && c > 0 && <button onClick={approveAllOvertime} className="text-[11px] text-green-700 hover:underline whitespace-nowrap">Approve all</button>}</li>))}
            {n.payroll_draft && <li><button onClick={() => nav('/hr/admin/payroll')} className="w-full flex items-center justify-between text-sm text-gray-700 hover:text-indigo-700"><span>Payroll in draft · {n.payroll_draft.period}</span><span className="text-xs text-gray-500">{n.payroll_draft.net ? rupees(n.payroll_draft.net) : ''}</span></button></li>}
          </ul>
        </Card>
        <div className="lg:col-span-2">
          <Card title="Attendance — last 30 days">
            {d.trend.every(t => t.present + t.late + t.leave + t.absent === 0) ? <p className="text-sm text-gray-500 py-12 text-center">No attendance recorded yet.</p> : (
              <ResponsiveContainer width="100%" height={220}>
                <ComposedChart data={d.trend.map(t => ({ ...t, label: day(t.date) }))}>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} />
                  <XAxis dataKey="label" tick={{ fontSize: 10 }} interval="preserveStartEnd" />
                  <YAxis yAxisId="l" tick={{ fontSize: 10 }} allowDecimals={false} /><YAxis yAxisId="r" orientation="right" tick={{ fontSize: 10 }} />
                  <Tooltip /><Legend wrapperStyle={{ fontSize: 11 }} />
                  <Bar yAxisId="l" dataKey="present" stackId="a" fill="#16a34a" name="Present" /><Bar yAxisId="l" dataKey="late" stackId="a" fill="#d97706" name="Late" />
                  <Bar yAxisId="l" dataKey="leave" stackId="a" fill="#3b82f6" name="Leave" /><Bar yAxisId="l" dataKey="absent" stackId="a" fill="#dc2626" name="Absent" />
                  <Line yAxisId="r" dataKey="avg_hours" stroke="#6366f1" strokeWidth={2} dot={false} name="Avg hours" connectNulls />
                </ComposedChart>
              </ResponsiveContainer>)}
          </Card>
        </div>
      </div>

      <Card title="Live team board" action={<><ExportBtn onClick={() => exportCsv('team-board', [['Name', 'Shift', 'Clock-in', 'Late by (min)', 'Status', 'Work mode'], ...d.board.map(b => [b.name, b.shift, b.clock_in, b.late_minutes || '', STATUS_STYLE[b.status][0], b.wfh ? 'WFH' : ''])])} /><button onClick={() => nav('/hr/admin/staff-availability')} className="text-xs text-indigo-600 hover:underline">Open →</button></>}>
        <div className="overflow-x-auto max-h-72 overflow-y-auto">
          <table className="w-full text-xs"><thead className="text-gray-500 border-b border-gray-100"><tr><th className="text-left font-medium py-1.5">Name</th><th className="text-left font-medium">Shift</th><th className="text-left font-medium">Clock-in</th><th className="text-left font-medium">Late by</th><th className="text-left font-medium">Status</th></tr></thead>
            <tbody>{d.board.map(b => { const [l, c] = STATUS_STYLE[b.status]; return (
              <tr key={b.id} className="border-b border-gray-50"><td className="py-1.5 font-medium text-gray-800"><button onClick={() => nav(`/hr/employees/${b.id}`)} className="hover:text-indigo-700 hover:underline">{b.name}</button></td><td>{b.shift ?? '—'}</td><td>{b.clock_in ?? '—'}</td><td className={b.late_minutes > 0 ? 'text-amber-700' : 'text-gray-300'}>{b.late_minutes > 0 ? `${b.late_minutes} min` : '—'}</td><td><span className={`px-2 py-0.5 rounded-full ${c}`}>{l}</span>{b.wfh && <span className="ml-1 px-1.5 py-0.5 rounded-full bg-sky-50 text-sky-700">WFH</span>}</td></tr>) })}</tbody></table>
        </div>
      </Card>

      <div className="grid lg:grid-cols-3 gap-3">
        <Card title="Leave this week" action={<ExportBtn onClick={() => exportCsv('leave-this-week', [['Person', 'Type', 'From', 'To'], ...d.leave_week.map(l => [l.name, l.type, l.from, l.to])])} />}>
          {d.leave_week.length === 0 ? <p className="text-sm text-gray-500">Nobody is off this week.</p> : <ul className="space-y-1 text-xs mb-3">{d.leave_week.map((l, i) => <li key={i} className="flex justify-between"><span className="text-gray-700">{l.name} <span className="text-gray-400">· {l.type}</span></span><span className="text-gray-500">{day(l.from)}{l.to !== l.from ? ` – ${day(l.to)}` : ''}</span></li>)}</ul>}
          {d.leave_split.map(l => <div key={l.name} className="text-xs mb-1.5"><div className="flex justify-between"><span>{l.name}</span><span className="text-gray-500">{l.days}d</span></div><div className="h-1.5 bg-gray-100 rounded"><div className="h-1.5 rounded bg-blue-500" style={{ width: `${l.days / maxSplit * 100}%` }} /></div></div>)}
        </Card>

        <Card title="Payroll cycle" action={<button onClick={() => nav('/hr/admin/payroll')} className="text-xs text-indigo-600 hover:underline">Open →</button>}>
          {!p ? <p className="text-sm text-gray-500">No payroll run yet. <button onClick={() => nav('/hr/admin/payroll')} className="text-indigo-600 hover:underline">Generate one</button></p> : (
            <div>
              <p className="text-xs text-gray-500">{p.period} · {p.status}</p>
              <p className="text-2xl font-semibold text-gray-900 mt-1">{p.net != null ? rupees(p.net) : '—'}</p>
              {change != null && <p className={`text-xs mt-0.5 ${change >= 0 ? 'text-gray-500' : 'text-green-600'}`}>{change >= 0 ? '▲' : '▼'} {Math.abs(change)}% vs last month</p>}
              <p className="text-xs text-gray-500 mt-0.5">{d.next_payday ? `Next payday: ${new Date(d.next_payday.date).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })} (${d.next_payday.days === 0 ? 'today' : `in ${d.next_payday.days} ${d.next_payday.days === 1 ? 'day' : 'days'}`})` : <button onClick={() => nav('/hr/admin/office?tab=payroll')} className="text-indigo-600 hover:underline">Set the payday (HR settings → Payroll rules)</button>}</p>
              <div className="flex items-center gap-1 mt-3">{STEPS.map((st, i) => { const done = i < p.step, current = i === p.step && p.step < 4; return <div key={st} className="flex-1"><div className={`h-1.5 rounded ${done ? 'bg-indigo-500' : current ? 'bg-amber-400' : 'bg-gray-200'}`} /><p className={`text-[10px] mt-1 ${current ? 'font-semibold text-amber-700' : done ? 'text-indigo-600' : 'text-gray-400'}`}>{st}{current ? ' ← now' : ''}</p></div> })}</div>
            </div>)}
        </Card>

        <Card title="Latecomers this month" action={<ExportBtn onClick={() => exportCsv('latecomers', [['Person', 'Late days', 'Avg minutes late'], ...d.latecomers.map(l => [l.name, l.days, l.avg_minutes])])} />}>
          {d.latecomers.length === 0 ? <p className="text-sm text-gray-500">No late arrivals recorded.</p> : (
            <table className="w-full text-xs"><thead className="text-gray-500"><tr><th className="text-left font-medium">Person</th><th className="text-right font-medium">Days</th><th className="text-right font-medium">Avg min</th></tr></thead>
              <tbody>{d.latecomers.map(l => <tr key={l.name}><td className="py-1">{l.name}</td><td className="text-right">{l.days}</td><td className="text-right">{l.avg_minutes}</td></tr>)}</tbody></table>)}
          <p className="text-[10px] text-gray-400 mt-2">Same rule as the chart above. Only entries marked as tests are left out.</p>
        </Card>
      </div>

      <div className="grid lg:grid-cols-2 gap-3">
        <Card title="Headcount by department" action={<ExportBtn onClick={() => exportCsv('headcount', [['Department', 'People'], ...d.headcount_mix.map(m => [m.name, m.count])])} />}>
          {d.headcount_mix.length === 0 ? <p className="text-sm text-gray-500">No departments set.</p> : (
            <div className="flex items-center gap-4">
              <Donut data={d.headcount_mix} />
              <ul className="text-xs space-y-1 flex-1">{d.headcount_mix.map((m, i) => <li key={m.name} className="flex justify-between"><span><span className="inline-block w-2 h-2 rounded-full mr-1.5" style={{ background: PALETTE[i % PALETTE.length] }} />{m.name}</span><span className="text-gray-500">{m.count}</span></li>)}</ul>
            </div>)}
          {d.attrition.some(a => a.count > 0) && (
            <div className="mt-3 pt-3 border-t border-gray-100"><p className="text-[11px] text-gray-500 mb-1">Deactivated, last 6 months</p>
              <div className="flex items-end gap-1 h-10">{d.attrition.map(a => <div key={a.month} className="flex-1 text-center"><div className="bg-rose-300 rounded-sm mx-auto w-full" style={{ height: `${Math.max(a.count / Math.max(...d.attrition.map(x => x.count), 1) * 28, a.count ? 4 : 1)}px` }} title={`${a.month}: ${a.count}`} /><span className="text-[9px] text-gray-400">{a.month}</span></div>)}</div></div>)}
        </Card>
        <Card title="Celebrations & reminders">
          {[...d.birthdays.map(x => `🎂 ${x.name} — birthday ${x.on}`), ...d.anniversaries.map(x => `🎉 ${x.name} — ${x.years} ${x.years === 1 ? 'year' : 'years'} on ${x.on}`),
            ...d.probation.map(x => `⏳ ${x.name} — probation ends ${x.on}`), ...d.documents_expiring.map(x => `📄 ${x.name} — ${x.title} expires ${x.on}`)].map((t, i) => <p key={i} className="text-sm py-0.5">{t}</p>)}
          {d.birthdays.length + d.anniversaries.length + d.probation.length + d.documents_expiring.length === 0 && <p className="text-sm text-gray-500">Nothing coming up in the next two to four weeks.</p>}
          {(d.missing_dates.dob > 0 || d.missing_dates.joined > 0) && (
            <p className="text-xs text-amber-700 bg-amber-50 rounded-lg px-2.5 py-2 mt-2">
              {d.missing_dates.dob > 0 && <>{d.missing_dates.dob} {d.missing_dates.dob === 1 ? 'person has' : 'people have'} no birth date. </>}
              {d.missing_dates.joined > 0 && <>{d.missing_dates.joined} {d.missing_dates.joined === 1 ? 'person has' : 'people have'} no joining date. </>}
              Birthdays and anniversaries can't show without them — <button onClick={() => nav('/staff/index')} className="underline">fill them in</button>.
            </p>)}
        </Card>
      </div>

      <HrStaffInsights />
    </div>
  )
}
