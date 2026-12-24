// HR Administration → Sales & Incentives → Monthly targets — each person's sales target, set per month or once for every month (not one fixed number).
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { thisMonth } from '@/utils'
import { err, inp, money } from './hrShared'

type Row = { user_id: number; name: string; target: number; source: 'month' | 'every_month' | 'profile' | 'none'; every_month: number | null; sold: number }
const SOURCE_LABEL: Record<Row['source'], string> = { month: 'Set for this month', every_month: 'Every month', profile: 'Profile value', none: 'Not set' }
const SOURCE_TONE: Record<Row['source'], string> = { month: 'bg-indigo-50 text-indigo-700', every_month: 'bg-sky-50 text-sky-700', profile: 'bg-gray-100 text-gray-600', none: 'bg-gray-50 text-gray-400' }

export default function HrSalesTargetsPage() {
  const [month, setMonth] = useState(thisMonth())
  const [rows, setRows] = useState<Row[] | null>(null)
  const [edit, setEdit] = useState<Record<number, string>>({})
  const [scope, setScope] = useState<Record<number, 'month' | 'every'>>({})
  const [busy, setBusy] = useState<number | null>(null)

  const load = useCallback(() => {
    setRows(null)
    api.get('/hr/sales/targets', { params: { month } }).then((r) => { setRows(r.data?.data ?? []); setEdit({}) }).catch((e) => { setRows([]); toast.error(err(e)) })
  }, [month])
  useEffect(() => { load() }, [load])

  const save = async (r: Row) => {
    const v = edit[r.user_id]
    if (v === undefined || v === '' || Number(v) < 0) { toast.error('Enter the target amount.'); return }
    setBusy(r.user_id)
    try {
      await api.put('/hr/sales/targets', { user_id: r.user_id, amount: Number(v), month: (scope[r.user_id] ?? 'month') === 'every' ? undefined : month })
      toast.success('Target saved.'); load()
    } catch (e) { toast.error(err(e)) } finally { setBusy(null) }
  }
  const clearMonth = async (r: Row) => {
    setBusy(r.user_id)
    try { const x = await api.delete('/hr/sales/targets', { data: { user_id: r.user_id, month } }); toast.success(x.data?.message ?? 'Done'); load() } catch (e) { toast.error(err(e)) } finally { setBusy(null) }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <label className="text-xs text-gray-500">Month<input type="month" className={`${inp} block mt-1`} value={month} onChange={(e) => setMonth(e.target.value)} /></label>
        <p className="text-xs text-gray-400 max-w-xl pb-2">Set a target for one month only, or once for every month. A month with its own target uses that one; otherwise the every-month target applies.</p>
      </div>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm">
          <thead><tr className="text-left text-gray-400 border-b border-gray-100">
            <th className="p-2">Staff</th><th className="p-2 text-right">Target ({month})</th><th className="p-2 text-right">Sold</th><th className="p-2">Comes from</th><th className="p-2">New target</th><th className="p-2">Applies to</th><th className="p-2"></th>
          </tr></thead>
          <tbody>
            {rows === null ? <tr><td colSpan={7} className="p-4 text-center text-gray-400">Loading…</td></tr> : rows.length === 0 ? <tr><td colSpan={7} className="p-4 text-center text-gray-400">No staff found.</td></tr> : rows.map((r) => (
              <tr key={r.user_id} className="border-b border-gray-50">
                <td className="p-2 font-medium text-gray-800">{r.name}</td>
                <td className="p-2 text-right">{r.target > 0 ? money(r.target) : <span className="text-gray-300">—</span>}</td>
                <td className="p-2 text-right text-gray-500">{money(r.sold)}{r.target > 0 && <span className="ml-1 text-[11px] text-gray-400">({Math.round((r.sold / r.target) * 100)}%)</span>}</td>
                <td className="p-2"><span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${SOURCE_TONE[r.source]}`}>{SOURCE_LABEL[r.source]}</span>{r.source === 'month' && r.every_month != null && <span className="ml-1 text-[11px] text-gray-400">(every month: {money(r.every_month)})</span>}</td>
                <td className="p-2"><input type="number" min={0} className={`${inp} w-32`} placeholder="Amount" value={edit[r.user_id] ?? ''} onChange={(e) => setEdit({ ...edit, [r.user_id]: e.target.value })} /></td>
                <td className="p-2"><select className={inp} value={scope[r.user_id] ?? 'month'} onChange={(e) => setScope({ ...scope, [r.user_id]: e.target.value as 'month' | 'every' })}>
                  <option value="month">This month only</option><option value="every">Every month</option></select></td>
                <td className="p-2 whitespace-nowrap">
                  <button disabled={busy === r.user_id} onClick={() => save(r)} className="px-3 py-1.5 bg-indigo-600 text-white rounded-lg text-xs disabled:opacity-50">Save</button>
                  {r.source === 'month' && <button disabled={busy === r.user_id} onClick={() => clearMonth(r)} className="ml-2 text-xs text-gray-500 hover:underline">Use every-month</button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  )
}
