import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { leadHandoverApi, type TransferRow } from '@/api'
import { TRANSFER_SECTIONS } from './transferSections'

const when = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }) : '—'

/**
 * Leads page card: every transferred lead in one place — how many, split by kind (transfer for good · temporary · assignment · switch · reassignment),
 * and the latest ones with who had the lead first and who has it now. A kind's chip opens its own page; staff see only their own moves.
 */
export default function TransferredLeadsCard() {
  const [rows, setRows] = useState<TransferRow[] | null>(null)
  useEffect(() => { leadHandoverApi.list().then((r) => setRows(r.data.data)).catch(() => setRows([])) }, [])
  if (!rows || rows.length === 0) return null

  const leadsMoved = new Set(rows.map((r) => r.lead_id)).size
  const kindOf = (r: TransferRow) => TRANSFER_SECTIONS.find((s) => s.match(r))
  // one line per lead: its newest move
  const latest = [...new Map(rows.map((r) => [r.lead_id, r])).values()].slice(0, 5)

  return (
    <section className="rounded-xl border border-gray-200 bg-white p-3" data-testid="transferred-leads-card">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <div>
          <span className="text-[11px] font-medium uppercase tracking-wide text-gray-500">Transferred leads 🔀</span>
          <p className="text-2xl font-bold text-gray-900">{leadsMoved} <span className="text-xs font-normal text-gray-400">lead{leadsMoved === 1 ? '' : 's'} · {rows.length} move{rows.length === 1 ? '' : 's'}</span></p>
        </div>
        <div className="flex flex-wrap gap-1.5">
          {TRANSFER_SECTIONS.map((sec) => {
            const n = rows.filter(sec.match).length
            return <Link key={sec.key} to={sec.path} title={sec.hint} className={`rounded-lg border px-2 py-1 text-[11px] hover:bg-gray-100 ${n ? 'border-gray-200 bg-gray-50' : 'border-gray-100 bg-white text-gray-400'}`}>
              <span className="block text-gray-500">{sec.icon} {sec.title}</span><span className="text-sm font-semibold text-gray-900">{n}</span></Link>
          })}
        </div>
        <Link to="/crm/leads/transfers" className="ml-auto text-xs text-brand-600 hover:underline">View all →</Link>
      </div>

      <div className="mt-3 overflow-x-auto">
        <table className="w-full text-xs">
          <thead className="text-left text-gray-500"><tr><th className="py-1 pr-3">Lead</th><th className="py-1 pr-3">Type</th><th className="py-1 pr-3">Original owner</th><th className="py-1 pr-3">Current owner</th><th className="py-1 pr-3">When</th></tr></thead>
          <tbody className="divide-y divide-gray-50">
            {latest.map((r) => {
              const k = kindOf(r)
              return (
                <tr key={r.key}>
                  <td className="py-1.5 pr-3 font-medium text-gray-800">{r.can_open ? <Link to={`/crm/leads/${r.lead_id}`} className="hover:underline">{r.lead_name}</Link> : r.lead_name}{r.lead_phone && <span className="ml-1 font-normal text-gray-400">{r.lead_phone}</span>}</td>
                  <td className="py-1.5 pr-3 text-gray-600">{k ? <Link to={k.path} className="hover:underline">{k.icon} {k.title}</Link> : '—'}</td>
                  <td className="py-1.5 pr-3 text-gray-600">{r.original_owner?.name ?? '—'}</td>
                  <td className="py-1.5 pr-3 text-gray-900"><b>{r.current_owner?.name ?? '—'}</b></td>
                  <td className="py-1.5 pr-3 text-gray-400">{when(r.starts_at ?? r.created_at)}</td>
                </tr>)
            })}
          </tbody>
        </table>
      </div>
    </section>
  )
}
