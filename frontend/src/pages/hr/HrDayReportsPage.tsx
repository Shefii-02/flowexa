// HR → Day Reports: how the day went on the attendance side — who was in, late, on leave or absent, hours worked, breaks, overtime. The sales numbers of the day are under Sales performance → Sales Day Reports.
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt, getError, todayLocal } from '@/utils'

type Row = { id: number; name: string; designation: string | null; state: 'done' | 'working' | 'leave' | 'absent'; clock_in_at: string | null; clock_out_at: string | null; auto_clock_out: boolean
  late_minutes: number; early_leave_minutes: number; overtime_minutes: number; break_minutes: number; worked_minutes: number; work_mode: string | null; leave: string | null; reopen_status: string | null; report_sent: boolean }
const hm = (m: number) => (m > 0 ? `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m` : '—')
const clock = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : '—')
const STATE: Record<Row['state'], { label: string; cls: string }> = {
  done: { label: 'Worked', cls: 'bg-emerald-100 text-emerald-700' }, working: { label: 'Working now', cls: 'bg-sky-100 text-sky-700' },
  leave: { label: 'On leave', cls: 'bg-indigo-100 text-indigo-700' }, absent: { label: 'Absent', cls: 'bg-red-100 text-red-700' },
}

export default function HrDayReportsPage() {
  const [date, setDate] = useState(todayLocal())
  const [d, setD] = useState<{ summary: Record<string, number>; rows: Row[] } | null>(null)
  const [only, setOnly] = useState<'' | Row['state'] | 'late'>('')
  useEffect(() => { setD(null); api.get('/hr/day-summary', { params: { date } }).then((r) => setD(r.data)).catch((e) => toast.error(getError(e))) }, [date])
  const rows = (d?.rows ?? []).filter((r) => !only || (only === 'late' ? r.late_minutes > 0 : r.state === only))
  const tiles: { k: '' | Row['state'] | 'late'; label: string; n: number; tone: string }[] = d ? [
    { k: '', label: 'Team', n: d.summary.total, tone: 'text-gray-900' }, { k: 'done', label: 'Worked', n: d.summary.present - d.summary.working, tone: 'text-emerald-600' }, { k: 'working', label: 'Working now', n: d.summary.working, tone: 'text-sky-600' },
    { k: 'late', label: 'Late', n: d.summary.late, tone: 'text-amber-600' }, { k: 'leave', label: 'On leave', n: d.summary.on_leave, tone: 'text-indigo-600' }, { k: 'absent', label: 'Absent', n: d.summary.absent, tone: 'text-red-600' },
  ] : []
  return (
    <div className="space-y-4 pb-10">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h1 className="page-title">📝 HR Day Report</h1><p className="page-sub">Attendance, lateness, hours and leave — {fmt.date(date)}. <Link to="/hr/sales-day-reports" className="text-brand-600 hover:underline">Sales day reports →</Link></p></div>
        <input type="date" className="input" max={todayLocal()} value={date} onChange={(e) => setDate(e.target.value)} />
      </div>
      {!d ? <div className="flex justify-center py-12"><Spinner /></div> : (
        <>
          <div className="grid grid-cols-3 md:grid-cols-6 gap-3">
            {tiles.map((t) => (
              <button key={t.label} type="button" onClick={() => setOnly(only === t.k ? '' : t.k)} className={`card p-3 text-center ${only === t.k && t.k !== '' ? 'ring-2 ring-brand-500' : ''}`}>
                <div className={`text-2xl font-semibold ${t.tone}`}>{t.n}</div><div className="text-xs text-gray-500">{t.label}</div>
              </button>))}
          </div>
          <p className="text-xs text-gray-500">Average hours worked: <b>{hm(d.summary.avg_worked_minutes)}</b> · Early leavers: <b>{d.summary.early_leave}</b> · Overtime: <b>{d.summary.overtime}</b> · Sales day reports sent: <b>{d.summary.reports_sent}</b> of {d.summary.total}</p>
          <div className="bg-white border border-gray-100 rounded-2xl shadow-sm overflow-x-auto">
            <table className="w-full text-sm">
              <thead><tr className="text-left text-gray-400 border-b border-gray-100"><th className="p-3">Staff</th><th className="p-3">Status</th><th className="p-3">In</th><th className="p-3">Out</th><th className="p-3 text-right">Late</th><th className="p-3 text-right">Hours</th><th className="p-3 text-right">Breaks</th><th className="p-3 text-right">Overtime</th><th className="p-3">Notes</th></tr></thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.id} className="border-b border-gray-50">
                    <td className="p-3"><div className="font-medium text-gray-900">{r.name}</div><div className="text-xs text-gray-400">{r.designation}</div></td>
                    <td className="p-3"><span className={`rounded-full px-2 py-0.5 text-xs font-medium ${STATE[r.state].cls}`}>{STATE[r.state].label}</span>{r.leave && <div className="mt-0.5 text-[11px] text-gray-500">{r.leave}</div>}</td>
                    <td className="p-3 text-xs">{clock(r.clock_in_at)}</td>
                    <td className="p-3 text-xs">{clock(r.clock_out_at)}{r.auto_clock_out && <span className="ml-1 text-[10px] text-amber-600" title="The day was closed automatically">auto</span>}</td>
                    <td className={`p-3 text-right text-xs ${r.late_minutes > 0 ? 'font-medium text-amber-600' : 'text-gray-300'}`}>{r.late_minutes > 0 ? `${r.late_minutes}m` : '—'}</td>
                    <td className="p-3 text-right text-xs">{hm(r.worked_minutes)}</td>
                    <td className="p-3 text-right text-xs text-gray-500">{r.break_minutes > 0 ? `${r.break_minutes}m` : '—'}</td>
                    <td className="p-3 text-right text-xs text-gray-500">{hm(r.overtime_minutes)}</td>
                    <td className="p-3 text-xs text-gray-500">{[r.early_leave_minutes > 0 ? `left ${r.early_leave_minutes}m early` : '', r.work_mode ? r.work_mode.replace('_', ' ') : '', r.reopen_status ? `reopen ${r.reopen_status}` : ''].filter(Boolean).join(' · ') || '—'}</td>
                  </tr>))}
                {rows.length === 0 && <tr><td colSpan={9} className="p-6 text-center text-gray-400">Nobody in this view.</td></tr>}
              </tbody>
            </table>
          </div>
        </>
      )}
    </div>
  )
}
