// A staff member's own incentive & commission numbers. Shows nothing until the company has switched the engine on; commission is hidden when the company says staff should not see it.
import { useEffect, useState } from 'react'
import { payoutApi, type StaffNumbers } from '@/api'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`

export default function MyIncentiveCard() {
  const [d, setD] = useState<StaffNumbers | null>(null)
  const [on, setOn] = useState(false)
  useEffect(() => {
    payoutApi.policy().then((r) => setOn(!!r.data.current && r.data.current.mode !== 'off')).catch(() => setOn(false))
    payoutApi.me().then((r) => setD(r.data)).catch(() => setD(null))
  }, [])
  if (!d) return null
  const a = d.admissions
  const stat = (label: string, value: React.ReactNode, sub?: string) => <div className="rounded-xl bg-gray-50 p-3"><p className="text-[11px] text-gray-500">{label}</p><p className="text-lg font-bold text-gray-900">{value}</p>{sub && <p className="text-[11px] text-gray-400">{sub}</p>}</div>
  const max = Math.max(1, ...d.monthly.map((m) => m.points))
  return (
    <div className="bg-white border border-gray-100 rounded-2xl shadow-sm p-4">
      <h3 className="text-sm font-semibold text-gray-800 mb-3">🏅 My leads, incentive &amp; commission — this month</h3>
      <div className="grid grid-cols-2 md:grid-cols-4 gap-2">
        {stat('Assigned leads', d.assigned_leads, `${d.active_leads} active`)}
        {stat('Follow-ups completed', d.follow_ups_done)}
        {stat('Admissions contributed', a.total, `${a.owner} as owner · ${a.follow_up} follow-up · ${a.closer} closed`)}
        {on && d.target > 0 ? stat('Target achievement', d.target_percent == null ? '—' : `${d.target_percent}%`, `${d.points} of ${d.target} points`) : stat('Incentive points', d.points)}
        {d.commission && <>{stat('Pending commission', inr(d.commission.pending + d.commission.earned), 'waiting for approval')}{stat('Approved commission', inr(d.commission.approved))}{stat('Paid commission', inr(d.commission.paid))}</>}
        {stat('Points this month', d.points)}
        {stat('Target credit', inr(d.target_credit ?? 0), 'from approved admissions')}
      </div>
      <div className="mt-3 flex items-end gap-1 h-16">{d.monthly.map((m) => <div key={m.month} className="flex-1 text-center"><div className="mx-auto w-full max-w-[28px] rounded-t bg-indigo-400" style={{ height: `${Math.max(2, (m.points / max) * 48)}px` }} title={`${m.month}: ${m.points} points`} /><p className="text-[9px] text-gray-400">{m.month.slice(5)}</p></div>)}</div>
    </div>
  )
}
