// Sales Team home: one sales person's OWN overview — sales vs target, attendance, leads, follow-ups, tasks and calls — as cards, charts and tables.
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, Legend, Pie, PieChart, RadialBar, RadialBarChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import StartYourDay from '@/components/dashboard/StartYourDay'
import { useAppSelector } from '@/store'
import { fmt } from '@/utils'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
const STAGE_COLOR: Record<string, string> = { new: '#6366f1', contacted: '#0ea5e9', follow_up: '#f59e0b', qualified: '#8b5cf6', enrolled: '#10b981', lost: '#ef4444' }
const PRIORITY_DOT: Record<string, string> = { high: 'bg-red-500', medium: 'bg-amber-400', low: 'bg-gray-300', urgent: 'bg-red-600' }
const when = (iso?: string | null) => (iso ? new Date(iso).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—')
const hm = (m: number) => `${Math.floor(m / 60)}h ${m % 60}m`

function Card({ title, link, children, className = '' }: { title: string; link?: [string, string]; children: React.ReactNode; className?: string }) {
  return (
    <div className={`bg-white border border-gray-100 rounded-2xl shadow-sm p-4 ${className}`}>
      <div className="flex items-center justify-between mb-3"><h3 className="text-sm font-semibold text-gray-800">{title}</h3>{link && <Link to={link[0]} className="text-xs text-indigo-600 hover:underline">{link[1]} →</Link>}</div>
      {children}
    </div>
  )
}

function Kpi({ icon, label, value, sub, tone = 'indigo', to }: { icon: string; label: string; value: React.ReactNode; sub?: React.ReactNode; tone?: 'indigo' | 'green' | 'amber' | 'red' | 'sky' | 'purple'; to?: string }) {
  const bg = { indigo: 'from-indigo-500 to-indigo-600', green: 'from-emerald-500 to-emerald-600', amber: 'from-amber-400 to-orange-500', red: 'from-rose-500 to-red-600', sky: 'from-sky-500 to-blue-600', purple: 'from-violet-500 to-purple-600' }[tone]
  const inner = (
    <div className={`rounded-2xl bg-gradient-to-br ${bg} text-white p-4 shadow-sm hover:shadow-md transition-shadow h-full`}>
      <div className="flex items-center justify-between"><span className="text-xs font-medium text-white/80">{label}</span><span className="text-xl">{icon}</span></div>
      <div className="text-2xl font-bold mt-1.5 leading-tight">{value}</div>
      {sub && <div className="text-[11px] text-white/80 mt-0.5">{sub}</div>}
    </div>
  )
  return to ? <Link to={to}>{inner}</Link> : inner
}

const Empty = ({ text }: { text: string }) => <p className="text-xs text-gray-400 py-6 text-center">{text}</p>

export default function SalesStaffDashboard() {
  const user = useAppSelector((s) => s.auth.user)
  const [d, setD] = useState<any>(null)
  const [err, setErr] = useState(false)
  useEffect(() => { api.get('/hr/dashboard/sales-me').then((r) => setD(r.data)).catch(() => setErr(true)) }, [])

  const hour = new Date().getHours()
  const greeting = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'
  if (err) return <p className="text-sm text-gray-500 py-10 text-center">Your overview could not be loaded right now.</p>
  if (!d) return <div className="flex items-center justify-center h-64"><Spinner size="lg" /></div>
  const { sales, attendance: at, leads, followups: fu, tasks, calls } = d

  const stageData = Object.entries(leads.by_stage as Record<string, number>).map(([k, v]) => ({ name: k.replace('_', ' '), value: v, color: STAGE_COLOR[k] ?? '#9ca3af' }))
  const prog = sales.progress ?? 0
  const clock = at.status === 'clocked_in' ? { t: `Clocked in · ${hm(at.worked_minutes_today)} today`, c: 'bg-emerald-400/30' } : at.status === 'clocked_out' ? { t: `Day done · ${hm(at.worked_minutes_today)}`, c: 'bg-white/20' } : { t: 'Not clocked in yet', c: 'bg-amber-300/40' }

  return (
    <div className="space-y-5 pb-8">
      {/* Hero */}
      <div className="rounded-3xl bg-gradient-to-r from-indigo-600 via-violet-600 to-purple-600 text-white p-6 shadow-md">
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div>
            <p className="text-sm text-white/80">{d.month}</p>
            <h1 className="text-2xl font-bold">{greeting}, {user?.name?.split(' ')[0]} 👋</h1>
            <p className="text-sm text-white/80 mt-1">{fu.today > 0 ? `${fu.today} follow-up${fu.today === 1 ? '' : 's'} to do today` : 'No follow-ups due today'}{fu.overdue > 0 ? ` · ${fu.overdue} overdue` : ''}</p>
          </div>
          <div className="flex flex-wrap gap-2 text-xs">
            <span className={`px-3 py-1.5 rounded-full ${clock.c}`}>🕒 {clock.t}</span>
            <span className="px-3 py-1.5 rounded-full bg-white/20">🔥 {at.streak}-day streak</span>
            {sales.rank && <span className="px-3 py-1.5 rounded-full bg-white/20">🏅 Rank {sales.rank} of {sales.rank_of}</span>}
          </div>
        </div>
      </div>

      <StartYourDay name={user?.name?.split(' ')[0]} />

      {/* KPI cards */}
      <div className="grid grid-cols-2 lg:grid-cols-6 gap-3">
        <Kpi icon="💰" tone="green" label="Sales this month" value={inr(sales.achieved)} sub={sales.target > 0 ? `${prog}% of ${inr(sales.target)}` : `${sales.count} sale(s) · no target set`} to="/hr/target" />
        <Kpi icon="🎯" tone="indigo" label="My open leads" value={leads.open} sub={`${leads.new_today} new today · ${leads.untouched} untouched`} to="/crm/leads?mine=1" />
        <Kpi icon="🔁" tone={fu.overdue > 0 ? 'red' : 'amber'} label="Follow-ups today" value={fu.today} sub={fu.overdue > 0 ? `${fu.overdue} overdue` : `${fu.next7} in the next 7 days`} to="/tasks/followups" />
        <Kpi icon="📋" tone="sky" label="Tasks open" value={tasks.open} sub={`${tasks.today} today · ${tasks.overdue} overdue`} to="/tasks" />
        <Kpi icon="🕒" tone="purple" label="Present this month" value={`${at.present} days`} sub={`${at.late} late · ${at.absent} absent · ${at.leave} leave`} to="/hr/attendance" />
        <Kpi icon="🎁" tone="amber" label="Incentive this month" value={inr(sales.incentive_month)} sub={`${leads.won_month} converted · ${leads.conversion ?? 0}% rate`} to="/hr/payroll" />
      </div>

      {/* Sales row */}
      <div className="grid lg:grid-cols-3 gap-4">
        <Card title="Sales — last 6 months" className="lg:col-span-2" link={['/hr/sales-activity', 'Sales activity']}>
          <div className="h-56">
            <ResponsiveContainer width="100%" height="100%">
              <AreaChart data={sales.series} margin={{ left: -10, right: 8, top: 6 }}>
                <defs><linearGradient id="gs" x1="0" y1="0" x2="0" y2="1"><stop offset="5%" stopColor="#6366f1" stopOpacity={0.35} /><stop offset="95%" stopColor="#6366f1" stopOpacity={0} /></linearGradient></defs>
                <CartesianGrid strokeDasharray="3 3" stroke="#f3f4f6" /><XAxis dataKey="label" tick={{ fontSize: 11 }} /><YAxis tick={{ fontSize: 11 }} tickFormatter={(v) => (v >= 1000 ? `${Math.round(v / 1000)}k` : v)} />
                <Tooltip formatter={(v: number) => inr(v)} /><Area type="monotone" dataKey="amount" name="Sales" stroke="#6366f1" strokeWidth={2.5} fill="url(#gs)" />
              </AreaChart>
            </ResponsiveContainer>
          </div>
        </Card>
        <Card title="Monthly target" link={['/hr/target', 'Details']}>
          {sales.target > 0 ? (
            <div className="h-56 relative">
              <ResponsiveContainer width="100%" height="100%">
                <RadialBarChart innerRadius="70%" outerRadius="100%" data={[{ v: Math.min(prog, 100), fill: prog >= 100 ? '#10b981' : '#6366f1' }]} startAngle={90} endAngle={-270}>
                  <RadialBar dataKey="v" cornerRadius={20} background={{ fill: '#eef2ff' }} />
                </RadialBarChart>
              </ResponsiveContainer>
              <div className="absolute inset-0 flex flex-col items-center justify-center pointer-events-none">
                <span className="text-3xl font-bold text-gray-900">{prog}%</span><span className="text-xs text-gray-500">{inr(sales.achieved)} of {inr(sales.target)}</span>
                <span className="text-[11px] text-gray-400 mt-1">{inr(Math.max(0, sales.target - sales.achieved))} to go</span>
              </div>
            </div>
          ) : <Empty text="No target is set for you this month." />}
        </Card>
      </div>

      {/* Leads row */}
      <div className="grid lg:grid-cols-3 gap-4">
        <Card title="My pipeline" link={['/crm/leads?mine=1', 'My leads']}>
          {stageData.length === 0 ? <Empty text="No leads assigned yet." /> : (
            <div className="h-56">
              <ResponsiveContainer width="100%" height="100%">
                <PieChart><Pie data={stageData} dataKey="value" nameKey="name" innerRadius={48} outerRadius={80} paddingAngle={2}>{stageData.map((s, i) => <Cell key={i} fill={s.color} />)}</Pie><Tooltip /><Legend iconType="circle" wrapperStyle={{ fontSize: 11 }} /></PieChart>
              </ResponsiveContainer>
            </div>)}
        </Card>
        <Card title="Leads received — last 14 days" className="lg:col-span-2">
          <div className="h-56">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={leads.series} margin={{ left: -20, right: 8, top: 6 }}><CartesianGrid strokeDasharray="3 3" stroke="#f3f4f6" /><XAxis dataKey="label" tick={{ fontSize: 10 }} interval={1} /><YAxis allowDecimals={false} tick={{ fontSize: 11 }} />
                <Tooltip /><Bar dataKey="leads" name="Leads" fill="#8b5cf6" radius={[6, 6, 0, 0]} /></BarChart>
            </ResponsiveContainer>
          </div>
          <div className="grid grid-cols-3 gap-2 mt-2 text-center text-xs">
            <div className="rounded-lg bg-indigo-50 py-2"><b className="block text-base text-indigo-700">{leads.received_month}</b>received this month</div>
            <div className="rounded-lg bg-emerald-50 py-2"><b className="block text-base text-emerald-700">{leads.won_month}</b>converted</div>
            <div className="rounded-lg bg-rose-50 py-2"><b className="block text-base text-rose-600">{leads.lost_month}</b>lost</div>
          </div>
        </Card>
      </div>

      {/* Activity row */}
      <div className="grid lg:grid-cols-2 gap-4">
        <Card title={`Calls this week · ${calls.week_total} made, ${calls.week_connected} connected`} link={['/hr/sales-activity', 'Activity']}>
          <div className="h-48">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={calls.series} margin={{ left: -20, right: 8, top: 6 }}><CartesianGrid strokeDasharray="3 3" stroke="#f3f4f6" /><XAxis dataKey="label" tick={{ fontSize: 11 }} /><YAxis allowDecimals={false} tick={{ fontSize: 11 }} />
                <Tooltip /><Legend wrapperStyle={{ fontSize: 11 }} /><Bar dataKey="calls" name="Calls" fill="#0ea5e9" radius={[6, 6, 0, 0]} /><Bar dataKey="connected" name="Connected" fill="#10b981" radius={[6, 6, 0, 0]} /></BarChart>
            </ResponsiveContainer>
          </div>
        </Card>
        <Card title={`My attendance — hours, last 14 days · ${at.worked_hours_month} h this month`} link={['/hr/attendance', 'Attendance']}>
          <div className="h-48">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={at.last14} margin={{ left: -20, right: 8, top: 6 }}><CartesianGrid strokeDasharray="3 3" stroke="#f3f4f6" /><XAxis dataKey="label" tick={{ fontSize: 10 }} /><YAxis tick={{ fontSize: 11 }} />
                <Tooltip formatter={(v: number) => `${v} h`} /><Bar dataKey="hours" name="Hours" radius={[6, 6, 0, 0]}>{at.last14.map((x: any, i: number) => <Cell key={i} fill={x.late ? '#f59e0b' : '#6366f1'} />)}</Bar></BarChart>
            </ResponsiveContainer>
          </div>
          <p className="text-[11px] text-gray-400 mt-1">Amber bars are days you clocked in late.</p>
        </Card>
      </div>

      {/* Tables */}
      <div className="grid lg:grid-cols-2 gap-4">
        <Card title="Follow-ups to do" link={['/tasks/followups', 'All follow-ups']}>
          {fu.rows.length === 0 ? <Empty text="Nothing due in the next 3 days. 🎉" /> : (
            <table className="w-full text-sm"><tbody>{fu.rows.map((r: any) => (
              <tr key={r.id} className="border-b border-gray-50 last:border-0">
                <td className="py-2"><Link to={r.lead_id ? `/crm/leads/${r.lead_id}` : '/tasks/followups'} className="font-medium text-gray-800 hover:text-indigo-600">{r.name}</Link></td>
                <td className={`py-2 text-xs text-right whitespace-nowrap ${r.overdue ? 'text-red-600 font-medium' : 'text-gray-500'}`}>{r.overdue ? '⚠ ' : ''}{when(r.due_at)}</td>
              </tr>))}</tbody></table>)}
        </Card>
        <Card title="My newest leads" link={['/crm/leads?mine=1', 'View all']}>
          {leads.recent.length === 0 ? <Empty text="No open leads." /> : (
            <table className="w-full text-sm"><tbody>{leads.recent.map((l: any) => (
              <tr key={l.id} className="border-b border-gray-50 last:border-0">
                <td className="py-2"><span className={`inline-block w-2 h-2 rounded-full mr-2 ${PRIORITY_DOT[l.priority] ?? 'bg-gray-300'}`} /><Link to={`/crm/leads/${l.id}`} className="font-medium text-gray-800 hover:text-indigo-600">{l.name}</Link><div className="text-[11px] text-gray-400 pl-4">{l.phone}</div></td>
                <td className="py-2 text-right"><span className="text-[11px] px-2 py-0.5 rounded-full text-white" style={{ background: STAGE_COLOR[l.stage] ?? '#9ca3af' }}>{String(l.stage).replace('_', ' ')}</span></td>
              </tr>))}</tbody></table>)}
        </Card>
        <Card title="My tasks" link={['/tasks', 'All tasks']}>
          {tasks.rows.length === 0 ? <Empty text="No open tasks." /> : (
            <table className="w-full text-sm"><tbody>{tasks.rows.map((t: any) => (
              <tr key={t.id} className="border-b border-gray-50 last:border-0"><td className="py-2 text-gray-800">{t.title}</td><td className="py-2 text-xs text-right text-gray-500 whitespace-nowrap">{t.due_at ? when(t.due_at) : 'no date'}</td></tr>))}</tbody></table>)}
          <p className="text-[11px] text-gray-400 mt-2">{tasks.done_week} task(s) finished in the last 7 days.</p>
        </Card>
        <Card title="Recent sales" link={['/hr/sales-activity', 'Sales activity']}>
          {sales.recent.length === 0 ? <Empty text="No sales recorded yet." /> : (
            <table className="w-full text-sm"><tbody>{sales.recent.map((s: any) => (
              <tr key={s.id} className="border-b border-gray-50 last:border-0"><td className="py-2 text-gray-800">{s.item}</td><td className="py-2 text-xs text-gray-400">{fmt.date(s.date)}</td><td className="py-2 text-right font-semibold text-emerald-700">{inr(s.amount)}</td></tr>))}</tbody></table>)}
        </Card>
      </div>
    </div>
  )
}
