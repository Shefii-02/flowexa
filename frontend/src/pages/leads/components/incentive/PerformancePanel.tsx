// Leaderboard and achievement for the period; points and commission are shown separately.
import { useEffect, useState } from 'react'
import { payoutApi } from '@/api'
import { Spinner } from '@/components/ui'

const inr = (v: number) => `₹${Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`

export default function PerformancePanel() {
  const [period, setPeriod] = useState<'monthly' | 'quarterly' | 'yearly'>('monthly')
  const [rows, setRows] = useState<Awaited<ReturnType<typeof payoutApi.leaderboard>>['data']['rows'] | null>(null)
  useEffect(() => { setRows(null); payoutApi.leaderboard(period).then((r) => setRows(r.data.rows)).catch(() => setRows([])) }, [period])
  return (
    <div className="space-y-3">
      <select className="select w-40" value={period} onChange={(e) => setPeriod(e.target.value as any)}><option value="monthly">This month</option><option value="quarterly">This quarter</option><option value="yearly">This year</option></select>
      {!rows ? <div className="card p-6"><Spinner /></div> : (
        <div className="card overflow-x-auto"><table className="w-full text-sm"><thead><tr className="text-left text-xs text-gray-500"><th className="p-2">#</th><th className="p-2">Staff</th><th className="p-2 text-right">Points</th><th className="p-2 text-right">Admissions</th><th className="p-2 text-right">Pending</th><th className="p-2 text-right">Earned</th><th className="p-2 text-right">Approved</th><th className="p-2 text-right">Paid</th></tr></thead>
          <tbody>{rows.length === 0 && <tr><td colSpan={8} className="p-6 text-center text-gray-400">No points or commission in this period.</td></tr>}
            {rows.map((r, i) => <tr key={r.user_id} className="border-t border-gray-100"><td className="p-2">{i === 0 ? '🏆' : i + 1}</td><td className="p-2 font-medium">{r.name}</td><td className="p-2 text-right">{r.points}</td><td className="p-2 text-right">{r.admissions}</td>
              {(['pending', 'earned', 'approved', 'paid'] as const).map((k) => <td key={k} className="p-2 text-right">{inr(r.commission[k])}</td>)}</tr>)}</tbody></table></div>
      )}
    </div>
  )
}
