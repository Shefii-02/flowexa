// Sales performance → Sales Day Reports: every staff member's end-of-day SALES report for one day (calls, follow-ups, new, converted, sales) and who has not sent one.
// (The HR day report — attendance, lateness, hours, leave — is HrDayReportsPage at /hr/admin/day-reports.)
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt, getError, todayLocal } from '@/utils'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
export default function DayReportsTeamPage() {
  const [date, setDate] = useState(todayLocal())
  const [d, setD] = useState<any>(null)
  useEffect(() => { setD(null); api.get('/hr/day-reports', { params: { date } }).then(r => setD(r.data)).catch(e => toast.error(getError(e))) }, [date])
  return (
    <div className="space-y-4 pb-10">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h1 className="page-title">📝 Sales Day Reports</h1><p className="page-sub">Each person's end-of-day sales report — {fmt.date(date)}. <Link to="/hr/admin/day-reports" className="text-brand-600 hover:underline">HR day report →</Link></p></div>
        <input type="date" className="input" max={todayLocal()} value={date} onChange={e => setDate(e.target.value)} />
      </div>
      {!d ? <div className="flex justify-center py-12"><Spinner /></div> : (
        <div className="bg-white border border-gray-100 rounded-2xl shadow-sm overflow-x-auto">
          <table className="w-full text-sm">
            <thead><tr className="text-left text-gray-400 border-b border-gray-100"><th className="p-3">Staff</th><th className="p-3">Report</th><th className="p-3">Calls</th><th className="p-3">Follow-ups</th><th className="p-3">New</th><th className="p-3">Converted</th><th className="p-3">Sales</th><th className="p-3">Note</th></tr></thead>
            <tbody>{d.rows.map((r: any) => (
              <tr key={r.id} className="border-b border-gray-50 align-top">
                <td className="p-3"><div className="font-medium text-gray-900">{r.name}</div><div className="text-xs text-gray-400">{r.designation}</div></td>
                <td className="p-3 text-xs">{r.sent ? <span className="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700">{r.auto ? 'auto-sent' : 'sent'}</span> : <span className="px-2 py-0.5 rounded-full bg-gray-100 text-gray-500">not sent</span>}</td>
                <td className="p-3">{r.stats ? `${r.stats.calls} (${r.stats.connected} connected)` : '—'}</td><td className="p-3">{r.stats ? `${r.stats.followups_done} done · ${r.stats.followups_pending} pending` : '—'}</td>
                <td className="p-3">{r.stats?.new_leads ?? '—'}</td><td className="p-3">{r.stats?.conversions ?? '—'}</td><td className="p-3">{r.stats ? inr(r.stats.sales_amount) : '—'}</td>
                <td className="p-3 text-xs text-gray-600 max-w-xs whitespace-pre-wrap">{r.note ?? ''}</td>
              </tr>))}
              {d.rows.length === 0 && <tr><td colSpan={8} className="p-6 text-center text-gray-400">No staff.</td></tr>}</tbody>
          </table>
        </div>)}
    </div>
  )
}
