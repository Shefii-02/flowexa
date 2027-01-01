// The "Day start" screen, full screen, opened by lib/dayStart after the first clock-in of the day and after every break-out. HR admin picks which
// blocks it shows and their order; the data is the same as the sales dashboard (today's follow-ups, leads, target), so nothing new is computed here.
import { useCallback, useEffect, useState } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { useAppSelector } from '@/store'
import { closeDayStart, useDayStart } from '@/lib/dayStart'
import { fmt } from '@/utils'

const greeting = () => { const h = new Date().getHours(); return h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening' }
const clock = (s?: string | null) => (s ? new Date(s).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '—')
const inr = (n: number) => fmt.currency(n || 0)

type Data = { me?: any; day?: any; sales?: any }

function Block({ title, icon, children }: { title: string; icon: string; children: React.ReactNode }) {
  return (
    <section className="rounded-2xl border border-white/60 bg-white p-4 shadow-lg shadow-indigo-900/5">
      <h3 className="mb-3 flex items-center gap-2 text-sm font-semibold text-gray-800"><span className="text-lg">{icon}</span>{title}</h3>
      {children}
    </section>
  )
}

const Stat = ({ label, value, tone = 'text-gray-900' }: { label: string; value: string | number; tone?: string }) => (
  <div className="rounded-xl bg-gray-50 px-3 py-2 text-center"><p className={`text-xl font-bold ${tone}`}>{value}</p><p className="text-[11px] text-gray-500">{label}</p></div>
)

export default function DayStartHost() {
  const ev = useDayStart()
  const navigate = useNavigate()
  const { pathname } = useLocation()
  // every way out of this screen (the button, Escape) lands on the dashboard — already being there still re-opens it instead of leaving the person on a stale page
  const leave = useCallback(() => { closeDayStart(); navigate('/dashboard', { replace: pathname === '/dashboard' }) }, [navigate, pathname])
  const user = useAppSelector((s) => s.auth.user) as any
  const [data, setData] = useState<Data>({})
  const [loading, setLoading] = useState(false)

  useEffect(() => {
    if (!ev) { setData({}); return }
    const want = new Set(ev.config.sections)
    setLoading(true)
    Promise.all([
      want.has('attendance') ? api.get('/hr/attendance/me').then((r) => r.data).catch(() => null) : null,
      want.has('today') ? api.get('/hr/my-day').then((r) => r.data).catch(() => null) : null,
      want.has('leads') || want.has('target') ? api.get('/hr/dashboard/sales-me').then((r) => r.data).catch(() => null) : null,
    ]).then(([me, day, sales]) => setData({ me, day, sales })).finally(() => setLoading(false))
  }, [ev])

  useEffect(() => {
    if (!ev) return
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') leave() }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [ev, leave])

  if (!ev) return null
  const back = ev.event === 'break_end'
  const first = String(user?.name ?? '').split(' ')[0]
  const today = data.me?.today
  const rows: any[] = [...(data.day?.overdue ?? []), ...(data.day?.today ?? [])]
  const s = data.sales

  const render: Record<string, () => React.ReactNode> = {
    attendance: () => (
      <Block key="attendance" title="Your day so far" icon="🕒">
        <div className="grid grid-cols-3 gap-2">
          <Stat label="Clocked in" value={clock(today?.clock_in_at)} tone="text-emerald-600" />
          <Stat label="Status" value={today?.clock_in_status === 'danger' ? 'Late' : today?.clock_in_status === 'warning' ? 'Grace' : 'On time'} />
          <Stat label="Worked" value={today?.worked_minutes ? `${Math.floor(today.worked_minutes / 60)}h ${today.worked_minutes % 60}m` : '—'} />
        </div>
      </Block>),
    today: () => (
      <Block key="today" title="Today's follow-ups & tasks" icon="📞">
        {rows.length === 0 ? <p className="text-sm text-gray-400">Nothing due today — a clear desk. 🎉</p> : (
          <ul className="divide-y divide-gray-100">
            {rows.slice(0, 6).map((r, i) => (
              <li key={`${r.kind}-${r.task_id ?? i}`} className="flex items-center justify-between gap-2 py-2 text-sm">
                <Link to={r.link || '/tasks'} onClick={closeDayStart} className="min-w-0">
                  <span className="block truncate font-medium text-gray-800">{r.title}</span>
                  {r.sub && <span className="block truncate text-xs text-gray-400">{r.sub}</span>}
                </Link>
                <span className={`shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ${(data.day?.overdue ?? []).includes(r) ? 'bg-red-50 text-red-600' : 'bg-indigo-50 text-indigo-600'}`}>
                  {(data.day?.overdue ?? []).includes(r) ? 'Overdue' : clock(r.at)}</span>
              </li>))}
          </ul>)}
        {rows.length > 6 && <Link to="/tasks" onClick={closeDayStart} className="mt-2 block text-xs text-indigo-600 hover:underline">+ {rows.length - 6} more</Link>}
      </Block>),
    leads: () => (
      <Block key="leads" title="Your leads" icon="🧲">
        <div className="grid grid-cols-3 gap-2">
          <Stat label="Open leads" value={s?.leads?.open ?? '—'} />
          <Stat label="New today" value={s?.leads?.new_today ?? '—'} tone="text-indigo-600" />
          <Stat label="Not contacted" value={s?.leads?.untouched ?? '—'} tone={s?.leads?.untouched ? 'text-amber-600' : 'text-gray-900'} />
        </div>
        {(s?.followups?.overdue ?? 0) > 0 && <p className="mt-2 rounded-lg bg-red-50 px-3 py-1.5 text-xs text-red-700">⚠ {s.followups.overdue} follow-up{s.followups.overdue > 1 ? 's are' : ' is'} overdue.</p>}
      </Block>),
    target: () => (
      <Block key="target" title="This month's target" icon="🎯">
        {s?.sales?.target > 0 ? (
          <>
            <div className="flex items-baseline justify-between"><p className="text-2xl font-bold text-gray-900">{inr(s.sales.achieved)}</p><p className="text-xs text-gray-500">of {inr(s.sales.target)}</p></div>
            <div className="mt-2 h-2.5 overflow-hidden rounded-full bg-gray-100"><div className="h-full rounded-full bg-gradient-to-r from-indigo-500 to-violet-500 transition-all" style={{ width: `${Math.min(100, s.sales.progress ?? 0)}%` }} /></div>
            <p className="mt-1 text-xs text-gray-500">{s.sales.progress ?? 0}% achieved{s.sales.rank ? ` · rank ${s.sales.rank} of ${s.sales.rank_of}` : ''}</p>
          </>) : <p className="text-sm text-gray-400">No target is set for you this month.</p>}
      </Block>),
  }

  return (
    <div className="fixed inset-0 z-[60] overflow-y-auto bg-gradient-to-br from-indigo-700 via-violet-700 to-fuchsia-700" role="dialog" aria-modal="true" aria-label="Day start">
      <div className="mx-auto flex min-h-full max-w-2xl flex-col px-4 py-8 sm:py-12">
        <div className="text-white">
          <p className="text-sm font-medium text-white/70">{new Date().toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long' })}</p>
          <h1 className="mt-1 text-3xl font-bold sm:text-4xl">{back ? 'Welcome back' : greeting()}{first ? `, ${first}` : ''} 👋</h1>
          <p className="mt-1 text-white/80">{back ? 'Break over — here is where things stand.' : `You clocked in at ${clock(today?.clock_in_at) === '—' ? 'the start of the day' : clock(today?.clock_in_at)}. Here is your day.`}</p>
        </div>

        {ev.config.message && (
          <div className="mt-5 rounded-2xl border border-white/25 bg-white/15 px-4 py-3 text-sm text-white backdrop-blur">
            <span className="mr-1">📣</span>{ev.config.message}
          </div>)}

        <div className="mt-5 space-y-4">
          {loading && ev.config.sections.length > 0 ? <div className="rounded-2xl bg-white/90 p-8 text-center text-sm text-gray-500">Loading your day…</div>
            : ev.config.sections.map((k) => render[k]?.())}
        </div>

        <div className="mt-auto pt-8">
          <button onClick={leave} autoFocus className="w-full rounded-2xl bg-white px-6 py-3.5 text-base font-bold text-indigo-700 shadow-xl transition hover:scale-[1.01] hover:bg-indigo-50 active:scale-100">
            {back ? 'Back to work →' : "Let's go →"}
          </button>
        </div>
      </div>
    </div>
  )
}
