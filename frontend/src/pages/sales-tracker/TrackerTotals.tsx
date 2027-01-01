// KPI cards and the per-staff table, all driven by the totals the server computed from the rows on screen.
import { fmt } from '@/utils'
import type { TrackerTotals as Totals } from '@/api'

const inr = (n: number) => fmt.currency(n || 0)

function Kpi({ label, value, sub, tone = 'text-gray-900' }: { label: string; value: string; sub?: string; tone?: string }) {
  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
      <p className="text-[11px] font-medium uppercase tracking-wide text-gray-400">{label}</p>
      <p className={`mt-1 text-xl font-semibold ${tone}`}>{value}</p>
      {sub && <p className="mt-0.5 text-xs text-gray-500">{sub}</p>}
    </div>
  )
}

export function TrackerKpis({ totals }: { totals: Totals }) {
  const g = totals.grand
  const pct = Math.min(100, g.achieved_pct)
  return (
    <div className="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-6">
      <Kpi label="Sales" value={inr(g.sales)} sub={`${g.converted} converted`} tone="text-emerald-600" />
      <div className="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
        <p className="text-[11px] font-medium uppercase tracking-wide text-gray-400">Target</p>
        <p className="mt-1 text-xl font-semibold text-gray-900">{g.target > 0 ? `${g.achieved_pct}%` : '—'}</p>
        <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-100"><div className="h-full rounded-full bg-brand-500 transition-all" style={{ width: `${pct}%` }} /></div>
        <p className="mt-1 text-xs text-gray-500">{g.target > 0 ? `${inr(g.sales)} of ${inr(g.target)}` : 'No target set'}</p>
      </div>
      <Kpi label="Remaining target" value={g.target > 0 ? inr(Math.max(0, g.remaining_target)) : '—'} sub={g.target > 0 && g.remaining_target < 0 ? `${inr(-g.remaining_target)} over target 🎉` : undefined} />
      <Kpi label="Collected" value={inr(g.collected)} />
      <Kpi label="Total due" value={inr(g.total_due)} tone={g.total_due > 0 ? 'text-amber-600' : 'text-gray-900'} />
      <Kpi label="Incentive" value={inr(g.incentive)} sub={`${g.leads} open leads · ${g.pending_verification} to verify`} />
    </div>
  )
}

export function StaffSummary({ totals, names }: { totals: Totals; names: Record<string, string> }) {
  if (totals.per_staff.length === 0) return null
  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">By staff</h3></div>
      <div className="table-wrapper">
        <table className="table">
          <thead><tr><th>Staff</th><th className="text-right">Sales</th><th className="text-right">Collected</th><th className="text-right">Due</th><th className="text-right">Incentive</th><th className="text-right">Target</th><th className="text-right">Achieved</th><th className="text-right">Converted</th><th className="text-right">Leads</th></tr></thead>
          <tbody>
            {totals.per_staff.map((s) => (
              <tr key={s.user_id}>
                <td className="font-medium">{s.user_id ? names[String(s.user_id)] ?? `#${s.user_id}` : 'Unassigned'}</td>
                <td className="text-right">{inr(s.sales)}</td><td className="text-right">{inr(s.collected)}</td><td className="text-right">{inr(s.total_due)}</td>
                <td className="text-right">{inr(s.incentive)}</td><td className="text-right">{s.target > 0 ? inr(s.target) : '—'}</td>
                <td className="text-right">{s.target > 0 ? <span className={s.achieved_pct >= 100 ? 'font-medium text-emerald-600' : ''}>{s.achieved_pct}%</span> : '—'}</td>
                <td className="text-right">{s.converted}</td><td className="text-right">{s.leads}</td>
              </tr>))}
          </tbody>
        </table>
      </div>
    </div>
  )
}
