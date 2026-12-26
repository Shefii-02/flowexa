// Team lead / admin: each person's admissions this month — approved (counted), awaiting approval, rejected — next to their target.
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { admissionApi, type AdmissionTeam } from '@/api'
import { Badge } from '@/components/ui'

const inr = (v: number) => `₹${new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 }).format(v || 0)}`

export default function TeamAdmissions({ month }: { month?: string }) {
  const [d, setD] = useState<AdmissionTeam | null>(null)
  useEffect(() => { admissionApi.team(month).then(r => setD(r.data)).catch(() => setD(null)) }, [month])
  if (!d || d.rows.length === 0) return null
  return (
    <div className="card" data-testid="team-admissions">
      <div className="card-header flex items-center justify-between flex-wrap gap-2">
        <h3 className="card-title">Admissions this month {d.counting_approved_only ? <span className="text-xs font-normal text-gray-400 ml-1">— only approved ones count toward targets</span> : null}</h3>
        <span className="text-xs text-gray-500">
          <Badge variant="green">{d.totals.approved} approved</Badge> <Badge variant="yellow">{d.totals.awaiting} awaiting</Badge> <Badge variant="red">{d.totals.rejected} rejected</Badge>
          {d.counting_approved_only && d.totals.incentive_waiting > 0 && <> · {inr(d.totals.incentive_waiting)} incentive waits for approval</>}
        </span>
      </div>
      <div className="table-wrapper">
        <table className="table">
          <thead><tr><th>Staff</th><th className="text-right">Approved</th><th className="text-right">Awaiting</th><th className="text-right">Rejected</th><th className="text-right">Target</th><th className="text-right">Counted</th><th>Progress</th></tr></thead>
          <tbody>{d.rows.map(r => (
            <tr key={r.user_id}>
              <td className="font-medium text-sm">{r.name}</td>
              <td className="text-right text-green-700">{r.approved}</td>
              <td className="text-right">{r.awaiting > 0 ? <Link to="/crm/leads/verification" className="text-amber-700 font-semibold hover:underline">{r.awaiting}</Link> : 0}</td>
              <td className="text-right text-red-600">{r.rejected}</td>
              <td className="text-right text-sm">{r.target > 0 ? inr(r.target) : '—'}</td>
              <td className="text-right text-sm">{inr(r.achieved)}{r.incentive_waiting > 0 && <span className="block text-[10px] text-amber-600">+{inr(r.incentive_waiting)} incentive waiting</span>}</td>
              <td className="w-40">{r.progress == null ? <span className="text-gray-300">—</span> : <div className="h-2 rounded bg-gray-100"><div className="h-2 rounded bg-brand-500" style={{ width: `${Math.min(100, r.progress)}%` }} /></div>}</td>
            </tr>))}
          </tbody>
        </table>
      </div>
    </div>
  )
}
