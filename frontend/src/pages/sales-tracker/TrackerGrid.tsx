// The sheet itself: typed columns from the month's template, status chips, verification, duplicate flags and a pinned totals row.
import { Badge } from '@/components/ui'
import { cn } from '@/utils'
import type { TrackerColumn, TrackerRow, TrackerTotals } from '@/api'
import { cellText, STATUS_VARIANT } from './trackerFormat'

type Props = {
  columns: TrackerColumn[]; rows: TrackerRow[]; totals: TrackerTotals; names: Record<string, string>
  viewAll: boolean; canManage: boolean; canVerify: boolean; meId: number | null
  onEdit: (r: TrackerRow) => void; onDelete: (r: TrackerRow) => void; onVerify: (r: TrackerRow, d: 'verified' | 'rejected') => void; onNotDuplicate: (r: TrackerRow) => void
}

const VERIFY_VARIANT = { pending: 'yellow', verified: 'green', rejected: 'red' } as const

export default function TrackerGrid({ columns, rows, totals, names, viewAll, canManage, canVerify, meId, onEdit, onDelete, onVerify, onNotDuplicate }: Props) {
  const mayEdit = (r: TrackerRow) => canManage || (r.user_id === meId && r.verification !== 'verified')
  const hasTotals = columns.some((c) => c.total !== 'none')
  return (
    <div className="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
      <div className="max-h-[65vh] overflow-auto">
        <table className="min-w-full border-separate border-spacing-0 text-sm">
          <thead className="sticky top-0 z-10">
            <tr>
              {columns.map((c, i) => (
                <th key={c.key} className={cn('whitespace-nowrap bg-gray-50 px-3 py-2.5 text-left text-[11px] font-semibold uppercase tracking-wide text-gray-500', i === 0 && 'sticky left-0 z-20', ['money', 'number', 'serial'].includes(c.type) && 'text-right')}>
                  {c.label}{c.computed && <span className="ml-1 text-gray-300" title="Calculated automatically">ƒ</span>}
                </th>))}
              <th className="bg-gray-50 px-3 py-2.5 text-left text-[11px] font-semibold uppercase tracking-wide text-gray-500">Status</th>
              {viewAll && <th className="bg-gray-50 px-3 py-2.5 text-left text-[11px] font-semibold uppercase tracking-wide text-gray-500">Employee</th>}
              <th className="bg-gray-50 px-3 py-2.5 text-left text-[11px] font-semibold uppercase tracking-wide text-gray-500">Verified</th>
              <th className="bg-gray-50 px-3 py-2.5" />
            </tr>
          </thead>
          <tbody>
            {rows.map((r, ri) => {
              const dup = r.duplicate_of !== null
              const tone = r.verification === 'rejected' ? 'bg-red-50/40 text-gray-400' : dup ? 'bg-amber-50/60' : ri % 2 ? 'bg-gray-50/50' : 'bg-white'
              return (
                <tr key={r.id} className={cn('group', tone)}>
                  {columns.map((c, i) => (
                    <td key={c.key} className={cn('whitespace-nowrap border-t border-gray-100 px-3 py-2', i === 0 && 'sticky left-0 z-[5] font-medium ' + tone, ['money', 'number', 'serial'].includes(c.type) && 'text-right tabular-nums', c.computed && 'text-gray-500')}>
                      {cellText(c, r.data[c.key])}
                    </td>))}
                  <td className="whitespace-nowrap border-t border-gray-100 px-3 py-2">
                    <Badge variant={STATUS_VARIANT(r.status)}>{r.status}</Badge>
                    {dup && <span className="ml-1" title={`Same customer, product and price as entry #${r.duplicate_of}`}><Badge variant="yellow">Duplicate</Badge></span>}
                    {r.origin === 'lead' && <span className="ml-1 text-[10px] text-gray-400" title="Added automatically from a lead">⚡ lead</span>}
                  </td>
                  {viewAll && <td className="whitespace-nowrap border-t border-gray-100 px-3 py-2 text-gray-700">{r.user_id ? names[String(r.user_id)] ?? `#${r.user_id}` : <span className="text-gray-300">unassigned</span>}</td>}
                  <td className="whitespace-nowrap border-t border-gray-100 px-3 py-2">
                    <Badge variant={VERIFY_VARIANT[r.verification]}>{r.verification === 'verified' ? '✔ verified' : r.verification}</Badge>
                    {r.verification_note && <span className="ml-1 text-[11px] text-gray-400" title={r.verification_note}>📝</span>}
                  </td>
                  <td className="whitespace-nowrap border-t border-gray-100 px-3 py-2 text-right">
                    <span className="inline-flex gap-2 text-xs opacity-60 transition group-hover:opacity-100">
                      {canVerify && r.user_id !== meId && r.verification !== 'verified' && <button className="text-emerald-600 hover:underline" onClick={() => onVerify(r, 'verified')}>Verify</button>}
                      {canVerify && r.user_id !== meId && r.verification !== 'rejected' && <button className="text-red-600 hover:underline" onClick={() => onVerify(r, 'rejected')}>Reject</button>}
                      {dup && (canManage || canVerify) && <button className="text-amber-600 hover:underline" onClick={() => onNotDuplicate(r)}>Not a duplicate</button>}
                      {mayEdit(r) && <button className="text-brand-600 hover:underline" onClick={() => onEdit(r)}>Edit</button>}
                      {mayEdit(r) && <button className="text-gray-400 hover:text-red-600" onClick={() => onDelete(r)}>Delete</button>}
                    </span>
                  </td>
                </tr>)
            })}
            {rows.length === 0 && <tr><td colSpan={columns.length + 4} className="px-3 py-12 text-center text-sm text-gray-400">No entries for this month yet. New leads appear here automatically — or add one yourself.</td></tr>}
          </tbody>
          {hasTotals && rows.length > 0 && (
            <tfoot className="sticky bottom-0 z-10">
              <tr>
                {columns.map((c, i) => (
                  <td key={c.key} className={cn('border-t-2 border-gray-200 bg-gray-100 px-3 py-2.5 font-semibold text-gray-800', i === 0 && 'sticky left-0 z-20 bg-gray-100', ['money', 'number', 'serial'].includes(c.type) && 'text-right tabular-nums')}>
                    {i === 0 ? 'Total' : c.key in totals.columns ? cellText(c.total === 'count' ? { ...c, type: 'number' } : c, totals.columns[c.key]) : ''}
                  </td>))}
                <td colSpan={viewAll ? 4 : 3} className="border-t-2 border-gray-200 bg-gray-100 px-3 py-2.5 text-xs text-gray-500">
                  {totals.grand.converted} converted · {totals.grand.leads} leads · rejected rows are not counted
                </td>
              </tr>
            </tfoot>)}
        </table>
      </div>
    </div>
  )
}
