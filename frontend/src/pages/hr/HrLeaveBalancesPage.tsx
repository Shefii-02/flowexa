import { useEffect, useState } from 'react'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'

type Data = { year: number; types: { id: number; name: string }[]; rows: { id: number; name: string; types: { type_id: number; unlimited: boolean; entitled: number; carried: number; used: number; pending: number; encashed: number; left: number | null }[] }[] }

/** Leave balances: the yearly allowance, approved days taken, pending days and days left, per person and leave type. */
export default function HrLeaveBalancesPage() {
  const [year, setYear] = useState(new Date().getFullYear())
  const [d, setD] = useState<Data | null>(null)
  useEffect(() => { setD(null); api.get('/hr/leave-balances', { params: { year } }).then(r => setD(r.data)).catch(() => setD({ year, types: [], rows: [] })) }, [year])
  if (!d) return <div className="flex justify-center py-20"><Spinner /></div>
  return (
    <div className="space-y-4">
      <div className="flex items-center gap-3">
        <h1 className="text-lg font-semibold text-gray-900">Leave balances</h1>
        <select value={year} onChange={e => setYear(Number(e.target.value))} className="text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white">
          {[0, 1, 2].map(i => { const y = new Date().getFullYear() - i; return <option key={y} value={y}>{y}</option> })}
        </select>
      </div>
      <p className="text-xs text-gray-500">Unused days carry into the next year up to each leave type's carry-forward limit; the rest lapses. Set the limit under Leave types.</p>
      {d.rows.length === 0 ? <p className="text-sm text-gray-500">No people or leave types to show.</p> : (
        <div className="overflow-x-auto bg-white border border-gray-200 rounded-xl">
          <table className="w-full text-sm">
            <thead className="text-xs text-gray-500 border-b border-gray-100"><tr><th className="text-left font-medium px-3 py-2">Person</th>{d.types.map(t => <th key={t.id} className="text-left font-medium px-3">{t.name}</th>)}</tr></thead>
            <tbody>{d.rows.map(r => (
              <tr key={r.id} className="border-b border-gray-50">
                <td className="px-3 py-2 font-medium text-gray-800">{r.name}</td>
                {d.types.map(ty => {
                  const t = r.types.find(x => x.type_id === ty.id)
                  if (!t) return <td key={ty.id} className="px-3 text-xs text-gray-300">—</td>
                  const low = !t.unlimited && t.left != null && t.entitled + t.carried > 0 && t.left / (t.entitled + t.carried) <= 0.2
                  return (<td key={ty.id} className="px-3 py-1 text-xs">
                    <span className={`font-semibold ${!t.unlimited && t.left != null && t.left <= 0 ? 'text-red-600' : low ? 'text-amber-600' : 'text-gray-900'}`}>{t.unlimited ? '∞' : t.left}</span>
                    <span className="text-gray-400"> left</span>
                    <div className="text-gray-400">{t.unlimited ? `${t.used} used` : `${t.entitled}${t.carried ? ` + ${t.carried} carried` : ''} · ${t.used} used`}{t.pending ? ` · ${t.pending} pending` : ''}</div>
                  </td>)
                })}
              </tr>))}</tbody>
          </table>
        </div>)}
    </div>
  )
}
