// Team Day Overview (sales sidebar, for team leaders / admins): one day, everyone I oversee — filter by date and by person.
// Tabs: Overview · Leads status · Calls & follow-ups · Sales · Attendance. Picking one person adds that person's calls, stage moves and sales of the day.
import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt, getError, todayLocal } from '@/utils'
import { pid } from '@/lib/publicId'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
const hm = (m: number) => `${Math.floor(m / 60)}h ${Math.round(m % 60)}m`
const tm = (s?: string | null) => (s ? new Date(s).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : '—')
const TABS = [['overview', '📊 Overview'], ['leads', '🧲 Leads status'], ['calls', '📞 Calls & follow-ups'], ['sales', '💰 Sales'], ['attendance', '🕒 Attendance']] as const
type Tab = typeof TABS[number][0]

export default function TeamDayOverviewPage() {
  const [date, setDate] = useState(todayLocal())
  const [user, setUser] = useState('')
  const [tab, setTab] = useState<Tab>('overview')
  const [d, setD] = useState<any>(null)
  useEffect(() => {
    setD(null)
    api.get('/hr/team-day', { params: { date, user_id: user || undefined } }).then(r => setD(r.data)).catch(e => { toast.error(getError(e)); setD({ rows: [], totals: {}, stages: [], staff: [] }) })
  }, [date, user])
  const stages: any[] = d?.stages ?? []
  const rows: any[] = d?.rows ?? []
  const t = d?.totals ?? {}
  const best = useMemo(() => [...rows].sort((a, b) => (b.stats.conversions * 1e5 + b.stats.sales_amount + b.stats.calls) - (a.stats.conversions * 1e5 + a.stats.sales_amount + a.stats.calls))[0], [rows])

  const Card = ({ l, v, c }: { l: string; v: string | number; c: string }) => <div className={`rounded-2xl text-white p-3.5 bg-gradient-to-br ${c}`}><div className="text-[11px] text-white/80">{l}</div><div className="text-2xl font-bold">{v}</div></div>
  const Th = ({ children }: { children: React.ReactNode }) => <th className="p-3 whitespace-nowrap">{children}</th>
  const Who = ({ r }: { r: any }) => <td className="p-3"><button className="text-left" onClick={() => setUser(String(r.id))}><div className="font-medium text-gray-900 hover:text-indigo-600">{r.name}</div><div className="text-xs text-gray-400">{r.designation}</div></button></td>

  return (
    <div className="space-y-4 pb-10">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h1 className="page-title">📊 Team Day Overview</h1><p className="page-sub">{fmt.date(date)} — how the day went for {user ? 'one person' : 'everyone you oversee'}</p></div>
        <div className="flex flex-wrap gap-2">
          <select className="input" value={user} onChange={e => setUser(e.target.value)}><option value="">All staff</option>{(d?.staff ?? []).map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
          <input type="date" className="input" max={todayLocal()} value={date} onChange={e => setDate(e.target.value || todayLocal())} />
        </div>
      </div>

      {!d ? <div className="flex justify-center py-16"><Spinner size="lg" /></div> : <>
        <div className="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-6 gap-3">
          <Card l="Present" v={`${t.present ?? 0} / ${t.staff ?? 0}`} c="from-gray-600 to-gray-800" /><Card l="Calls" v={`${t.calls ?? 0} (${t.connected ?? 0} connected)`} c="from-sky-500 to-blue-600" />
          <Card l="Follow-ups done" v={t.followups_done ?? 0} c="from-indigo-500 to-violet-600" /><Card l="New leads" v={t.new_leads ?? 0} c="from-fuchsia-500 to-purple-600" />
          <Card l="Converted" v={t.conversions ?? 0} c="from-green-500 to-emerald-600" /><Card l="Sales" v={inr(t.sales_amount)} c="from-rose-500 to-red-600" />
        </div>
        <div className="flex flex-wrap gap-2 text-xs">
          {t.untouched > 0 && <span className="px-2.5 py-1 rounded-full bg-amber-100 text-amber-800">⚠ {t.untouched} untouched new leads</span>}
          {t.overdue_followups > 0 && <span className="px-2.5 py-1 rounded-full bg-red-100 text-red-700">⏰ {t.overdue_followups} overdue follow-ups</span>}
          {t.lost > 0 && <span className="px-2.5 py-1 rounded-full bg-gray-100 text-gray-700">{t.lost} lost today</span>}
          {!user && best && best.stats.calls + best.stats.conversions > 0 && <span className="px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800">🏆 Top today: {best.name}</span>}
          <span className="px-2.5 py-1 rounded-full bg-indigo-50 text-indigo-700">📝 {t.reports_sent ?? 0} / {t.staff ?? 0} day reports sent</span>
        </div>

        <div className="flex gap-1 overflow-x-auto border-b border-gray-200">{TABS.map(([k, l]) => <button key={k} onClick={() => setTab(k)} className={`px-3 py-2 text-sm whitespace-nowrap border-b-2 -mb-px ${tab === k ? 'border-indigo-600 text-indigo-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-800'}`}>{l}</button>)}</div>

        <div className="bg-white border border-gray-100 rounded-2xl shadow-sm overflow-x-auto">
          <table className="w-full text-sm">
            {tab === 'overview' && <><thead><tr className="text-left text-gray-400 border-b border-gray-100"><Th>Staff</Th><Th>In</Th><Th>Calls</Th><Th>Follow-ups</Th><Th>New</Th><Th>Converted</Th><Th>Sales</Th><Th>Untouched</Th><Th>Report</Th></tr></thead>
              <tbody>{rows.map(r => <tr key={r.id} className="border-b border-gray-50"><Who r={r} /><td className="p-3">{tm(r.attendance.clock_in_at)}</td><td className="p-3">{r.stats.calls} <span className="text-xs text-gray-400">({r.stats.connected})</span></td>
                <td className="p-3">{r.stats.followups_done} done · {r.stats.followups_pending} pending</td><td className="p-3">{r.stats.new_leads}</td><td className="p-3">{r.stats.conversions}</td><td className="p-3">{inr(r.stats.sales_amount)}</td>
                <td className="p-3">{r.leads.untouched > 0 ? <span className="text-amber-700 font-medium">{r.leads.untouched}</span> : 0}</td><td className="p-3">{r.report_sent ? '✅' : '—'}</td></tr>)}</tbody></>}
            {tab === 'leads' && <><thead><tr className="text-left text-gray-400 border-b border-gray-100"><Th>Staff</Th><Th>Open</Th>{stages.map(s => <Th key={s.key}><span className="inline-block w-2 h-2 rounded-full mr-1" style={{ background: s.color }} />{s.label}</Th>)}<Th>Moved today</Th><Th>Overdue F/U</Th></tr></thead>
              <tbody>{rows.map(r => <tr key={r.id} className="border-b border-gray-50"><Who r={r} /><td className="p-3 font-medium">{r.leads.open}</td>{stages.map(s => <td key={s.key} className="p-3">{r.leads.by_stage[s.key] ?? 0}</td>)}<td className="p-3">{r.leads.moved_today}</td>
                <td className="p-3">{r.leads.overdue_followups > 0 ? <span className="text-red-600 font-medium">{r.leads.overdue_followups}</span> : 0}</td></tr>)}</tbody></>}
            {tab === 'calls' && <><thead><tr className="text-left text-gray-400 border-b border-gray-100"><Th>Staff</Th><Th>Calls</Th><Th>Connected</Th><Th>Rate</Th><Th>Other contacts</Th><Th>Leads touched</Th><Th>Follow-ups done</Th><Th>Pending</Th><Th>Tasks done</Th></tr></thead>
              <tbody>{rows.map(r => <tr key={r.id} className="border-b border-gray-50"><Who r={r} /><td className="p-3">{r.stats.calls}</td><td className="p-3">{r.stats.connected}</td><td className="p-3">{r.stats.calls ? `${Math.round(r.stats.connected * 100 / r.stats.calls)}%` : '—'}</td>
                <td className="p-3">{r.stats.other_contacts}</td><td className="p-3">{r.stats.leads_touched}</td><td className="p-3">{r.stats.followups_done}</td><td className="p-3">{r.stats.followups_pending}</td><td className="p-3">{r.stats.tasks_done}</td></tr>)}</tbody></>}
            {tab === 'sales' && <><thead><tr className="text-left text-gray-400 border-b border-gray-100"><Th>Staff</Th><Th>Converted</Th><Th>Lost</Th><Th>Sales amount</Th></tr></thead>
              <tbody>{rows.map(r => <tr key={r.id} className="border-b border-gray-50"><Who r={r} /><td className="p-3">{r.stats.conversions}</td><td className="p-3">{r.stats.lost}</td><td className="p-3 font-semibold text-indigo-700">{inr(r.stats.sales_amount)}</td></tr>)}
                <tr className="bg-gray-50 font-semibold"><td className="p-3">Total</td><td className="p-3">{t.conversions}</td><td className="p-3">{t.lost}</td><td className="p-3">{inr(t.sales_amount)}</td></tr></tbody></>}
            {tab === 'attendance' && <><thead><tr className="text-left text-gray-400 border-b border-gray-100"><Th>Staff</Th><Th>Status</Th><Th>In</Th><Th>Out</Th><Th>Late</Th><Th>Worked</Th></tr></thead>
              <tbody>{rows.map(r => <tr key={r.id} className="border-b border-gray-50"><Who r={r} /><td className="p-3">{r.attendance.clock_in_at ? <span className="px-2 py-0.5 rounded-full text-xs bg-emerald-100 text-emerald-700">present</span> : <span className="px-2 py-0.5 rounded-full text-xs bg-gray-100 text-gray-500">{r.attendance.status ?? 'absent'}</span>}</td>
                <td className="p-3">{tm(r.attendance.clock_in_at)}</td><td className="p-3">{tm(r.attendance.clock_out_at)}</td><td className="p-3">{r.attendance.late_minutes ? `${r.attendance.late_minutes} min` : '—'}</td><td className="p-3">{r.attendance.worked_minutes ? hm(r.attendance.worked_minutes) : '—'}</td></tr>)}</tbody></>}
          </table>
          {rows.length === 0 && <p className="p-6 text-center text-gray-400">No staff to show.</p>}
        </div>

        {d.detail && <div className="grid lg:grid-cols-2 gap-4">
          <div className="bg-white border border-gray-100 rounded-2xl shadow-sm p-4"><p className="text-sm font-semibold text-gray-800 mb-2">Contacts logged ({d.detail.calls.length})</p>
            <div className="max-h-96 overflow-y-auto divide-y divide-gray-50">{d.detail.calls.map((c: any, i: number) => <div key={i} className="py-2 text-sm flex justify-between gap-2"><span className="min-w-0"><Link to={`/crm/leads/${pid(c.lead_id)}`} className="font-medium text-gray-900 hover:text-indigo-600">{c.name || c.phone || 'Lead'}</Link>
              <span className="text-xs text-gray-400"> · {c.kind}{c.direction ? ` ${c.direction}` : ''}{c.outcome ? ` · ${String(c.outcome).replace('_', ' ')}` : ''}{c.duration_seconds ? ` · ${Math.round(c.duration_seconds / 60)} min` : ''}</span></span><span className="text-xs text-gray-400 whitespace-nowrap">{tm(c.happened_at)}</span></div>)}
              {d.detail.calls.length === 0 && <p className="text-xs text-gray-400 py-3">Nothing logged.</p>}</div></div>
          <div className="space-y-4">
            <div className="bg-white border border-gray-100 rounded-2xl shadow-sm p-4"><p className="text-sm font-semibold text-gray-800 mb-2">Lead stage moves ({d.detail.moves.length})</p>
              {d.detail.moves.map((m: any, i: number) => <div key={i} className="text-sm py-1 flex justify-between gap-2"><span><Link to={`/crm/leads/${pid(m.lead_id)}`} className="font-medium text-gray-900 hover:text-indigo-600">{m.name || 'Lead'}</Link> <span className="text-xs text-gray-500">{String(m.from ?? '').replace('_', ' ')} → {String(m.to ?? '').replace('_', ' ')}</span></span><span className="text-xs text-gray-400">{tm(m.at)}</span></div>)}
              {d.detail.moves.length === 0 && <p className="text-xs text-gray-400">No stage changes.</p>}</div>
            <div className="bg-white border border-gray-100 rounded-2xl shadow-sm p-4"><p className="text-sm font-semibold text-gray-800 mb-2">Sales ({d.detail.sales.length})</p>
              {d.detail.sales.map((s: any) => <div key={s.id} className="text-sm py-1 flex justify-between"><span>Sale #{s.id}</span><b>{inr(s.amount)}</b></div>)}
              {d.detail.sales.length === 0 && <p className="text-xs text-gray-400">No sales.</p>}</div>
          </div>
        </div>}
      </>}
    </div>
  )
}
