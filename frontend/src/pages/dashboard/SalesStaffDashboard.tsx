// Sales Team home: one sales person's OWN overview — sales vs target, attendance, leads, follow-ups, tasks and calls — as cards, charts and tables.
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, ComposedChart, Legend, Line, Pie, PieChart, RadialBar, RadialBarChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { useAppSelector, useModule } from '@/store'
import { askCallOutcome, startCall } from '@/lib/callOutcome'
import { fmt } from '@/utils'
import { CallIcon, WhatsAppIcon } from '@/components/ui/BrandIcons'
import MyIncentiveCard from './MyIncentiveCard'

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

const KIND_ICON: Record<string, string> = { followup: '🔁', task: '📋', event: '📅' }
const dayLabel = (iso: string, i: number) => (i === 0 ? 'Today' : i === 1 ? 'Tomorrow' : new Date(iso + 'T00:00:00').toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short' }))
const timeOf = (iso: string) => { const t = new Date(iso); return t.getHours() === 0 && t.getMinutes() === 0 ? 'any time' : t.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) }

/** Today first, then the next 6 days — the thing a sales person should look at before anything else. */
function FocusStrip({ focus, fu, reload }: { focus: any; fu: any; reload: () => void }) {
  const act = async (fn: () => Promise<unknown>) => { try { await fn(); reload() } catch { /* the page shows the old state */ } }
  const done = (x: any) => x.kind === 'followup' && x.lead_id
    ? act(() => askCallOutcome({ leadId: x.lead_id, name: x.title, taskId: x.task_id }))   // a follow-up asks how it went
    : act(() => api.post(`/tasks/${x.task_id}/toggle`))
  const snooze = (id: number, at: string, hours: number) => act(() => api.patch(`/tasks/${id}`, { due_at: new Date(new Date(at).getTime() + hours * 3600_000).toISOString().slice(0, 19).replace('T', ' ') }))
  const digits = (p?: string | null) => String(p ?? '').replace(/\D/g, '')
  const tiles = [
    { label: 'Overdue follow-ups', v: focus.missed_count, sub: 'day passed, still open', tone: 'from-rose-500 to-red-600', to: '/tasks/followups' },
    { label: 'Assigned to you today', v: focus.assigned_today_count, sub: 'new in your list', tone: 'from-indigo-500 to-violet-600', to: '/crm/leads?mine=1' },
    { label: 'Pending leads', v: focus.pending_count, sub: 'not contacted yet', tone: 'from-amber-400 to-orange-500', to: '/crm/leads?stage=new' },
    { label: 'Follow-ups today', v: fu.today, sub: `${fu.overdue} overdue`, tone: 'from-emerald-500 to-teal-600', to: '/tasks/followups' },
  ]
  return (
    <div className="rounded-3xl border-2 border-indigo-200 bg-gradient-to-br from-indigo-50 via-white to-violet-50 p-4 shadow-md">
      <div className="flex items-center justify-between mb-3"><h2 className="text-base font-bold text-indigo-900">🎯 Focus — today &amp; the coming days</h2><span className="text-[11px] text-indigo-500">your own work only</span></div>
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
        {tiles.map(t => (
          <Link key={t.label} to={t.to} className={`rounded-2xl bg-gradient-to-br ${t.tone} text-white p-3.5 shadow-sm hover:shadow-md transition-shadow`}>
            <div className="text-[11px] font-medium text-white/85">{t.label}</div><div className="text-3xl font-extrabold leading-tight">{t.v}</div><div className="text-[11px] text-white/80">{t.sub}</div>
          </Link>))}
      </div>
      <div className="grid lg:grid-cols-3 gap-3">
        <div className="lg:col-span-1 rounded-2xl bg-white border border-indigo-100 p-3">
          <p className="text-xs font-semibold text-indigo-700 mb-2">TODAY · {focus.agenda?.[0]?.count ?? 0} item(s)</p>
          {focus.today_items.length === 0 ? <p className="text-xs text-gray-400 py-4 text-center">Nothing scheduled — a good day to work your pending leads.</p> : (
            <ul className="space-y-1.5">{focus.today_items.map((x: any, i: number) => (
              <li key={i} className="flex items-center gap-1 rounded-lg px-2 py-1 hover:bg-indigo-50 text-sm">
                <Link to={x.link} className="flex items-center gap-2 flex-1 min-w-0"><span>{KIND_ICON[x.kind]}</span><span className="flex-1 truncate text-gray-800">{x.title}</span><span className="text-[11px] text-gray-400 whitespace-nowrap">{timeOf(x.at)}</span></Link>
                {x.phone && <button onClick={() => (x.lead_id ? startCall({ leadId: x.lead_id, name: x.title, taskId: x.task_id, phone: x.phone }) : (window.location.href = `tel:${x.phone}`))} title="Call (then log how it went)" className="px-1"><CallIcon size={20} /></button>}
                {x.phone && <a href={`https://wa.me/${digits(x.phone)}`} target="_blank" rel="noreferrer" title="WhatsApp" className="px-1"><WhatsAppIcon size={20} /></a>}
                {x.task_id && <button onClick={() => done(x)} title="Mark done" className="px-1 text-emerald-600">✔</button>}
                {x.task_id && <button onClick={() => snooze(x.task_id, x.at, 1)} title="Snooze 1 hour" className="px-1 text-amber-600">⏰</button>}
              </li>))}</ul>)}
        </div>
        <div className="lg:col-span-2 grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-2">
          {focus.agenda.slice(1).map((a: any, i: number) => (
            <div key={a.date} className={`rounded-2xl border p-2.5 ${a.count ? 'bg-white border-indigo-100' : 'bg-white/60 border-gray-100'}`}>
              <p className="text-[11px] font-semibold text-gray-600">{dayLabel(a.date, i + 1)}</p>
              <p className={`text-2xl font-bold ${a.count ? 'text-indigo-700' : 'text-gray-300'}`}>{a.count}</p>
              <p className="text-[10px] text-gray-400">{a.followups ? `${a.followups} follow-up${a.followups === 1 ? '' : 's'}` : a.count ? 'tasks / bookings' : 'free'}</p>
              {a.items.slice(0, 2).map((x: any, j: number) => <Link key={j} to={x.link} className="block truncate text-[11px] text-gray-600 hover:text-indigo-600 mt-0.5">{KIND_ICON[x.kind]} {x.title}</Link>)}
            </div>))}
        </div>
      </div>
    </div>
  )
}

function Bar2({ pct, color, h = 'h-2.5' }: { pct: number; color: string; h?: string }) {
  return <div className={`${h} rounded-full bg-gray-100 overflow-hidden`}><div className={`${h} rounded-full ${color} transition-all`} style={{ width: `${Math.max(0, Math.min(100, pct))}%` }} /></div>
}

/** The month's target as a plan: progress, days left, what is needed per day, pace, a cumulative line and week-by-week bars. */
function TargetCard({ t }: { t: any }) {
  if (!t.target) return <Card title="🎯 My target"><Empty text="No sales target is set for you this month — ask HR to set one under Staff → Targets." /></Card>
  const prog = t.progress ?? 0
  const behind = t.pace_diff < 0
  const color = prog >= 100 ? 'bg-emerald-500' : behind ? 'bg-amber-500' : 'bg-indigo-500'
  const stat = (label: string, value: React.ReactNode, hint?: string, tone = 'text-gray-900') => (
    <div className="rounded-xl bg-gray-50 px-3 py-2"><div className="text-[11px] text-gray-500">{label}</div><div className={`text-base font-bold ${tone}`}>{value}</div>{hint && <div className="text-[10px] text-gray-400">{hint}</div>}</div>)
  return (
    <div className="bg-white border border-gray-100 rounded-3xl shadow-md p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div><h3 className="text-base font-bold text-gray-900">🎯 My target — this month</h3>
          <p className="text-xs text-gray-500">{t.days_done} working day(s) done · <b>{t.days_left}</b> left (today included) of {t.working_days}</p></div>
        <div className={`px-3 py-1 rounded-full text-xs font-semibold ${prog >= 100 ? 'bg-emerald-100 text-emerald-700' : behind ? 'bg-amber-100 text-amber-700' : 'bg-indigo-100 text-indigo-700'}`}>
          {prog >= 100 ? '🏆 Target achieved' : behind ? `⚠ ${inr(Math.abs(t.pace_diff))} behind pace` : `✅ ${inr(t.pace_diff)} ahead of pace`}</div>
      </div>

      <div className="mt-4">
        <div className="flex items-end justify-between mb-1"><span className="text-3xl font-extrabold text-gray-900">{inr(t.achieved)}</span><span className="text-sm text-gray-500">of {inr(t.target)} · <b>{prog}%</b></span></div>
        <div className="relative"><Bar2 pct={prog} color={color} h="h-4" />
          <div className="absolute top-0 h-4 border-r-2 border-gray-700/60" style={{ left: `${Math.min(100, t.target ? (t.expected_by_now / t.target) * 100 : 0)}%` }} title="where you should be by now" /></div>
        <p className="text-[11px] text-gray-400 mt-1">The dark mark is where you should be by the end of yesterday ({inr(t.expected_by_now)}).</p>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-2 mt-4">
        {stat('Still to sell', inr(t.remaining), `${inr(t.remaining)} over ${t.days_left} day(s)`, 'text-rose-600')}
        {stat('Needed per day (from today)', inr(t.need_per_day), t.today_sold > 0 ? `today so far ${inr(t.today_sold)}${t.today_gap > 0 ? ` · ${inr(t.today_gap)} more` : ' · done ✓'}` : 'nothing sold yet today', 'text-indigo-700')}
        {stat('Daily target (plan)', inr(t.per_day_target), `${t.working_days} working days`)}
        {stat('My average per day', inr(t.avg_per_day), t.avg_per_day >= t.per_day_target ? 'above the daily plan' : 'below the daily plan', t.avg_per_day >= t.per_day_target ? 'text-emerald-600' : 'text-amber-600')}
      </div>

      <div className="grid lg:grid-cols-5 gap-4 mt-5">
        <div className="lg:col-span-3">
          <p className="text-xs font-semibold text-gray-700 mb-1">Cumulative sales vs the plan</p>
          <div className="h-52">
            <ResponsiveContainer width="100%" height="100%">
              <ComposedChart data={t.days} margin={{ left: -10, right: 8, top: 6 }}>
                <defs><linearGradient id="gt" x1="0" y1="0" x2="0" y2="1"><stop offset="5%" stopColor="#6366f1" stopOpacity={0.3} /><stop offset="95%" stopColor="#6366f1" stopOpacity={0} /></linearGradient></defs>
                <CartesianGrid strokeDasharray="3 3" stroke="#f3f4f6" /><XAxis dataKey="label" tick={{ fontSize: 10 }} interval={2} /><YAxis tick={{ fontSize: 10 }} domain={[0, 'auto']} tickFormatter={(v) => (v >= 1000 ? `${Math.round(v / 1000)}k` : v)} />
                <Tooltip formatter={(v: number) => inr(v)} /><Legend wrapperStyle={{ fontSize: 11 }} />
                <Area type="stepAfter" dataKey="cumulative" name="Sold so far" stroke="#6366f1" strokeWidth={2.5} fill="url(#gt)" connectNulls={false} />
                <Line type="linear" dataKey="ideal" name="Plan" stroke="#f59e0b" strokeWidth={2} strokeDasharray="5 4" dot={false} />
              </ComposedChart>
            </ResponsiveContainer>
          </div>
        </div>
        <div className="lg:col-span-2 space-y-2.5">
          <p className="text-xs font-semibold text-gray-700">Week by week</p>
          {t.weeks.map((w: any) => { const pct = w.target ? (w.achieved / w.target) * 100 : 0; return (
            <div key={w.label} className={`rounded-xl px-3 py-2 ${w.current ? 'bg-indigo-50 ring-1 ring-indigo-200' : 'bg-gray-50'}`}>
              <div className="flex justify-between text-[11px]"><span className="font-semibold text-gray-700">{w.label} <span className="font-normal text-gray-400">{w.range}</span>{w.current && ' · now'}</span><span className="text-gray-500">{inr(w.achieved)} / {inr(w.target)}</span></div>
              <Bar2 pct={pct} color={pct >= 100 ? 'bg-emerald-500' : w.current ? 'bg-indigo-500' : 'bg-gray-400'} h="h-2" /></div>) })}
          <div className="rounded-xl bg-gradient-to-r from-violet-50 to-indigo-50 px-3 py-2 text-xs text-gray-600">At your average pace you will finish the month at <b className={t.projected >= t.target ? 'text-emerald-600' : 'text-amber-600'}>{inr(t.projected)}</b> ({t.target ? Math.round((t.projected / t.target) * 100) : 0}% of target).</div>
        </div>
      </div>
    </div>
  )
}

function LeadList({ title, rows, empty, link, right }: { title: string; rows: any[]; empty: string; link: [string, string]; right: (r: any) => React.ReactNode }) {
  return (
    <Card title={title} link={link}>
      {rows.length === 0 ? <Empty text={empty} /> : (
        <table className="w-full text-sm"><tbody>{rows.map((l: any) => (
          <tr key={l.id} className="border-b border-gray-50 last:border-0">
            <td className="py-2"><Link to={l.id ? `/crm/leads/${l.id}` : '/tasks/followups'} className="font-medium text-gray-800 hover:text-indigo-600">{l.name}</Link><div className="text-[11px] text-gray-400">{l.phone}</div></td>
            <td className="py-2 text-right whitespace-nowrap">{l.phone && l.id ? <button onClick={() => startCall({ leadId: l.id, name: l.name, phone: l.phone })} title="Call and log it" className="mr-2 align-middle"><CallIcon size={20} /></button> : null}{right(l)}</td></tr>))}</tbody></table>)}
    </Card>
  )
}

const Empty = ({ text }: { text: string }) => <p className="text-xs text-gray-400 py-6 text-center">{text}</p>

export default function SalesStaffDashboard({ hideClock = false }: { hideClock?: boolean }) {
  const user = useAppSelector((s) => s.auth.user)
  const hasHr = useModule('hr')   // clock in / attendance is an HR feature
  const [d, setD] = useState<any>(null)
  const [err, setErr] = useState(false)
  const load = () => { api.get('/hr/dashboard/sales-me').then((r) => setD(r.data)).catch(() => setErr(true)) }
  useEffect(() => { load() }, [])

  // live worked time: the server's figure at load + minutes passed since (only while clocked in — not on a break)
  const [loadedAt] = useState(() => Date.now())
  const [, setTick] = useState(0)
  useEffect(() => { const t = setInterval(() => setTick((n) => n + 1), 30_000); return () => clearInterval(t) }, [])
  const hour = new Date().getHours()
  const greeting = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'
  if (err) return <p className="text-sm text-gray-500 py-10 text-center">Your overview could not be loaded right now.</p>
  if (!d) return <div className="flex items-center justify-center h-64"><Spinner size="lg" /></div>
  const { sales, attendance: at, leads, followups: fu, tasks, calls } = d
  const stageColor = (k: string) => (leads.stages ?? []).find((x: any) => x.key === k)?.color ?? STAGE_COLOR[k] ?? '#9ca3af'
  const stageLabel = (k: string) => (leads.stages ?? []).find((x: any) => x.key === k)?.label ?? String(k).replace(/_/g, ' ')
  const liveWorked = at.worked_minutes_today + (at.status === 'clocked_in' ? Math.floor((Date.now() - loadedAt) / 60000) : 0)

  const stageData = Object.entries(leads.by_stage as Record<string, number>).map(([k, v]) => ({ name: stageLabel(k), value: v, color: stageColor(k) }))
  const prog = sales.progress ?? 0
  const clock = at.status === 'clocked_in' ? { t: `Clocked in · ${hm(liveWorked)} worked`, c: 'bg-emerald-400/30' } : at.status === 'on_break' ? { t: `On a break · ${hm(liveWorked)} worked`, c: 'bg-amber-300/40' } : at.status === 'clocked_out' ? { t: `Day done · ${hm(liveWorked)}`, c: 'bg-white/20' } : { t: 'Not clocked in yet', c: 'bg-amber-300/40' }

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
            {!hideClock && <span className={`px-3 py-1.5 rounded-full ${clock.c}`}>🕒 {clock.t}</span>}
            <Link to="/crm/leads?mine=1&add=1" className="px-3 py-1.5 rounded-full bg-white text-indigo-700 font-semibold hover:bg-indigo-50">+ Add lead</Link>
            <span className="px-3 py-1.5 rounded-full bg-white/20">🔥 {at.streak}-day streak</span>
            {sales.rank && <span className="px-3 py-1.5 rounded-full bg-white/20">🏅 Rank {sales.rank} of {sales.rank_of}</span>}
          </div>
        </div>
      </div>

      {/* Today and the next days first — the highlighted block */}
      <FocusStrip focus={d.focus} fu={fu} reload={load} />

      {/* attendance is HR, not the sales home: one small button instead of a card (clock in, breaks and leave are all on My Attendance) */}
      {hasHr && <div className="flex justify-end"><a href="/hr/attendance" className="text-xs border border-gray-200 rounded-lg px-3 py-1.5 bg-white hover:bg-gray-50">🕒 Clock in / My attendance</a></div>}

      <TargetCard t={d.target_plan} />
      <MyIncentiveCard />

      <div className="grid lg:grid-cols-3 gap-4">
        <LeadList title="⚠ Overdue follow-ups" rows={d.focus.missed} empty="Nothing overdue. 👏" link={['/tasks/followups', 'Follow-ups']} right={(l) => <span className="text-[11px] px-2 py-0.5 rounded-full bg-red-100 text-red-700 whitespace-nowrap">{l.days_late}d late</span>} />
        <LeadList title="🆕 Assigned to you today" rows={d.focus.assigned_today} empty="No new leads assigned today yet." link={['/crm/leads?mine=1', 'My leads']} right={(l) => <span className="text-[11px] px-2 py-0.5 rounded-full text-white" style={{ background: stageColor(l.stage) }}>{stageLabel(l.stage)}</span>} />
        <LeadList title="⏳ Pending — not contacted yet" rows={d.focus.pending} empty="Every lead has been contacted. 🎉" link={['/crm/leads?stage=new', 'New leads']} right={(l) => <span className="text-[11px] px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 whitespace-nowrap">{l.waiting_hours == null ? '—' : l.waiting_hours < 24 ? `${l.waiting_hours}h waiting` : `${Math.floor(l.waiting_hours / 24)}d waiting`}</span>} />
      </div>

      {/* My admissions: what is counted, what waits for approval */}
      {sales.admissions && (sales.admissions.counting_approved_only || sales.admissions.awaiting > 0 || sales.admissions.rejected > 0) && (
        <div className="card p-4 flex flex-wrap items-center gap-x-6 gap-y-2" data-testid="my-admissions">
          <span className="text-sm font-semibold text-gray-800">My admissions this month</span>
          <span className="text-sm"><b className="text-green-700">{sales.admissions.approved}</b> approved{sales.admissions.counting_approved_only ? ' (counted)' : ''}</span>
          <span className="text-sm"><b className="text-amber-700">{sales.admissions.awaiting}</b> awaiting approval</span>
          <span className="text-sm"><b className="text-red-600">{sales.admissions.rejected}</b> sent back</span>
          {sales.admissions.counting_approved_only && sales.admissions.incentive_waiting > 0 && <span className="text-sm text-gray-600">{inr(sales.admissions.incentive_waiting)} incentive pending approval</span>}
          {sales.admissions.counting_approved_only && sales.admissions.awaiting > 0 && <span className="text-xs text-gray-400">Only approved admissions count toward your target.</span>}
        </div>
      )}

      {/* KPI cards */}
      <div className="grid grid-cols-2 lg:grid-cols-6 gap-3">
        <Kpi icon="💰" tone="green" label="Sales this month" value={inr(sales.achieved)} sub={sales.target > 0 ? `${prog}% of ${inr(sales.target)}` : `${sales.count} sale(s) · no target set`} to="/hr/target" />
        <Kpi icon="🎯" tone="indigo" label="My open leads" value={leads.open} sub={`${leads.new_today} new today · ${leads.untouched} untouched`} to="/crm/leads?mine=1" />
        <Kpi icon="🔁" tone={fu.overdue > 0 ? 'red' : 'amber'} label="Follow-ups today" value={fu.today} sub={fu.overdue > 0 ? `${fu.overdue} overdue` : `${fu.next7} in the next 7 days`} to="/tasks/followups" />
        <Kpi icon="📋" tone="sky" label="Tasks open" value={tasks.open} sub={`${tasks.today} today · ${tasks.overdue} overdue`} to="/tasks" />
        <Kpi icon="🕒" tone="purple" label="Present this month" value={`${at.present} days`} sub={`${at.late} late · ${at.absent} absent · ${at.leave} leave${at.half_day ? ` · ${at.half_day} half-day` : ''}`} to="/hr/attendance" />
        <Kpi icon="🎁" tone="amber" label="Incentive this month" value={inr(sales.incentive_month)} sub={`${leads.won_month} converted · ${leads.conversion ?? 0}% rate`} to="/hr/payroll" />
      </div>

      {/* Sales row */}
      <div className="grid lg:grid-cols-3 gap-4">
        <Card title="Sales — last 6 months" className="lg:col-span-3" link={['/hr/sales-activity', 'Sales activity']}>
          <div className="h-56">
            <ResponsiveContainer width="100%" height="100%">
              <AreaChart data={sales.series} margin={{ left: -10, right: 8, top: 6 }}>   {/* straight segments: a smooth curve dipped below zero */}
                <defs><linearGradient id="gs" x1="0" y1="0" x2="0" y2="1"><stop offset="5%" stopColor="#6366f1" stopOpacity={0.35} /><stop offset="95%" stopColor="#6366f1" stopOpacity={0} /></linearGradient></defs>
                <CartesianGrid strokeDasharray="3 3" stroke="#f3f4f6" /><XAxis dataKey="label" tick={{ fontSize: 11 }} /><YAxis tick={{ fontSize: 11 }} domain={[0, 'auto']} tickFormatter={(v) => (v >= 1000 ? `${Math.round(v / 1000)}k` : v)} />
                <Tooltip formatter={(v: number) => inr(v)} /><Area type="linear" dataKey="amount" name="Sales" stroke="#6366f1" strokeWidth={2.5} fill="url(#gs)" />
              </AreaChart>
            </ResponsiveContainer>
          </div>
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
                <td className="py-2 text-right"><span className="text-[11px] px-2 py-0.5 rounded-full text-white" style={{ background: stageColor(l.stage) }}>{stageLabel(l.stage)}</span></td>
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
