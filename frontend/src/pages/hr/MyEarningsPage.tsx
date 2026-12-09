// My Earnings — my own incentives, read-only: each sale / payment, the rule applied, the amount, its status and the month it is paid in.
import { useEffect, useState } from 'react'
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt, getError, todayLocal } from '@/utils'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
const TONE: Record<string, string> = { pending: 'bg-amber-100 text-amber-700', approved: 'bg-blue-100 text-blue-700', paid: 'bg-emerald-100 text-emerald-700' }
const monthName = (ym: string) => new Date(ym + '-01T00:00:00').toLocaleDateString('en-IN', { month: 'short', year: 'numeric' })

export default function MyEarningsPage() {
  const [from, setFrom] = useState(() => { const d = new Date(); d.setMonth(d.getMonth() - 5, 1); return todayLocal(Math.round((d.getTime() - Date.now()) / 864e5)) })
  const [to, setTo] = useState(todayLocal())
  const [d, setD] = useState<any>(null)
  useEffect(() => { setD(null); api.get('/hr/earnings/me', { params: { from, to } }).then(r => setD(r.data)).catch(e => toast.error(getError(e))) }, [from, to])
  if (!d) return <div className="flex justify-center py-16"><Spinner size="lg" /></div>
  const t = d.totals
  const card = (label: string, v: number, cls: string, sub?: string) => <div className={`rounded-2xl p-4 text-white bg-gradient-to-br ${cls}`}><div className="text-xs text-white/80">{label}</div><div className="text-2xl font-bold">{inr(v)}</div>{sub && <div className="text-[11px] text-white/80">{sub}</div>}</div>
  return (
    <div className="space-y-5 pb-10">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h1 className="page-title">🎁 My Earnings</h1><p className="page-sub">Incentives from your sales and instalment payments — read-only</p></div>
        <div className="flex items-end gap-2 text-xs text-gray-500"><label>From<input type="date" className="input block mt-1" value={from} onChange={e => setFrom(e.target.value)} /></label><label>To<input type="date" className="input block mt-1" value={to} onChange={e => setTo(e.target.value)} /></label></div>
      </div>
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        {card('Total earned', t.all, 'from-indigo-500 to-violet-600')}
        {card('Waiting for approval', t.pending, 'from-amber-400 to-orange-500')}
        {card('Approved — in the next payroll', t.approved, 'from-sky-500 to-blue-600')}
        {card('Paid out', t.paid, 'from-emerald-500 to-teal-600')}
      </div>
      <div className="bg-white border border-gray-100 rounded-2xl shadow-sm p-4">
        <h3 className="text-sm font-semibold text-gray-800 mb-2">Earned per month</h3>
        {d.months.length === 0 ? <p className="text-xs text-gray-400 py-6 text-center">No incentives in this period.</p> : (
          <div className="h-48"><ResponsiveContainer width="100%" height="100%"><BarChart data={d.months.map((m: any) => ({ ...m, label: monthName(m.month) }))} margin={{ left: -10, right: 8, top: 6 }}><CartesianGrid strokeDasharray="3 3" stroke="#f3f4f6" /><XAxis dataKey="label" tick={{ fontSize: 11 }} /><YAxis tick={{ fontSize: 11 }} domain={[0, 'auto']} /><Tooltip formatter={(v: number) => inr(v)} /><Bar dataKey="amount" name="Incentive" fill="#6366f1" radius={[6, 6, 0, 0]} /></BarChart></ResponsiveContainer></div>)}
      </div>
      <div className="bg-white border border-gray-100 rounded-2xl shadow-sm overflow-x-auto">
        <table className="w-full text-sm">
          <thead><tr className="text-left text-gray-400 border-b border-gray-100"><th className="p-3">Date</th><th className="p-3">For</th><th className="p-3">Rule</th><th className="p-3 text-right">Sale / payment</th><th className="p-3 text-right">Incentive</th><th className="p-3">Status</th><th className="p-3">Payout month</th></tr></thead>
          <tbody>{d.rows.map((x: any) => (
            <tr key={x.id} className="border-b border-gray-50">
              <td className="p-3 text-gray-500 whitespace-nowrap">{fmt.date(String(x.earned_on).slice(0, 10))}</td><td className="p-3 text-gray-800">{x.title}</td>
              <td className="p-3 text-xs text-gray-500">{x.rule ? `${x.rule} · ${x.rule_kind === 'fixed' ? inr(x.fixed_amount) : `${x.percent}%`}` : '—'}</td>
              <td className="p-3 text-right">{inr(x.base_amount)}</td><td className="p-3 text-right font-semibold text-indigo-700">{inr(x.amount)}</td>
              <td className="p-3"><span className={`text-[11px] px-2 py-0.5 rounded-full ${TONE[x.status] ?? 'bg-gray-100 text-gray-600'}`}>{x.status}</span></td>
              <td className="p-3 text-xs text-gray-500">{x.payout_month ? monthName(x.payout_month) : x.status === 'paid' ? '—' : 'not yet'}</td>
            </tr>))}
            {d.rows.length === 0 && <tr><td colSpan={7} className="p-6 text-center text-gray-400">Nothing earned in this period yet.</td></tr>}</tbody>
        </table>
      </div>
    </div>
  )
}
