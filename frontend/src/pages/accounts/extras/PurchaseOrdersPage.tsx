import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { inr, useCanManage } from '../shared'
import { cls, day, Empty, today, useParties } from './shared'

type Line = { description: string; qty: string; rate: string; gst_rate: string }
type PO = { id: number; number: string; date: string; expected_date: string | null; party: string; status: string; total: number; items: { description: string; qty: number; rate: number }[]; converted_voucher_id: number | null }
const ST: Record<string, string> = { draft: 'bg-gray-100 text-gray-600', sent: 'bg-blue-50 text-blue-700', received: 'bg-green-50 text-green-700', cancelled: 'bg-gray-100 text-gray-400' }
const blank = (): Line => ({ description: '', qty: '1', rate: '', gst_rate: '0' })

/** Purchase orders to suppliers: draft → sent → received. "Receive as bill" books the purchase bill with the same lines. */
function PurchaseOrdersView() {
  const canManage = useCanManage()
  const suppliers = useParties('supplier')
  const [rows, setRows] = useState<PO[] | null>(null)
  const [sup, setSup] = useState(''); const [date, setDate] = useState(today()); const [exp, setExp] = useState(''); const [lines, setLines] = useState<Line[]>([blank()])
  const load = useCallback(() => { api.get('/accounts/purchase-orders').then(r => setRows(r.data.data)).catch(() => setRows([])) }, [])
  useEffect(() => { load() }, [load])
  const total = lines.reduce((a, l) => a + (Number(l.qty) || 0) * (Number(l.rate) || 0) * (1 + (Number(l.gst_rate) || 0) / 100), 0)
  const set = (i: number, k: keyof Line, v: string) => setLines(ls => ls.map((l, n) => n === i ? { ...l, [k]: v } : l))
  const create = async () => {
    try { const r = await api.post('/accounts/purchase-orders', { party_ledger_id: Number(sup), date, expected_date: exp || null, items: lines.filter(l => l.description && l.rate).map(l => ({ description: l.description, qty: Number(l.qty), rate: Number(l.rate), gst_rate: Number(l.gst_rate) })) }); toast.success(r.data.message); setLines([blank()]); setSup(''); setExp(''); load() }
    catch (e: any) { toast.error(e?.response?.data?.message ?? 'Check the order.') }
  }
  const status = async (o: PO, s: string) => { try { await api.post(`/accounts/purchase-orders/${o.id}/status`, { status: s }); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not update.') } }
  const receive = async (o: PO) => { if (!window.confirm(`Book ${o.number} as a bill from ${o.party}?`)) return; try { const r = await api.post(`/accounts/purchase-orders/${o.id}/receive`); toast.success(r.data.message); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not book it.') } }
  return (
    <div className="space-y-4">
      {canManage && (
        <div className="bg-white border border-gray-200 rounded-xl p-3 space-y-2">
          <div className="flex flex-wrap gap-2 items-end">
            <select className={cls} value={sup} onChange={e => setSup(e.target.value)}><option value="">Supplier…</option>{suppliers.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
            <label className="text-xs text-gray-500">Date<input type="date" className={`block ${cls}`} value={date} onChange={e => setDate(e.target.value)} /></label>
            <label className="text-xs text-gray-500">Expected<input type="date" className={`block ${cls}`} value={exp} onChange={e => setExp(e.target.value)} /></label>
          </div>
          {lines.map((l, i) => <div key={i} className="flex flex-wrap gap-2"><input className={`${cls} flex-1 min-w-[180px]`} placeholder="Item / description" value={l.description} onChange={e => set(i, 'description', e.target.value)} /><input className={`${cls} w-20`} type="number" placeholder="Qty" value={l.qty} onChange={e => set(i, 'qty', e.target.value)} /><input className={`${cls} w-28`} type="number" placeholder="Rate ₹" value={l.rate} onChange={e => set(i, 'rate', e.target.value)} /><select className={`${cls} w-24`} value={l.gst_rate} onChange={e => set(i, 'gst_rate', e.target.value)}>{[0, 5, 12, 18, 28].map(g => <option key={g} value={g}>GST {g}%</option>)}</select>{lines.length > 1 && <button onClick={() => setLines(ls => ls.filter((_, n) => n !== i))} className="text-gray-300 hover:text-red-600">✕</button>}</div>)}
          <div className="flex items-center gap-3"><button onClick={() => setLines(ls => [...ls, blank()])} className="text-xs text-indigo-600 hover:underline">+ Add line</button><span className="flex-1" /><span className="text-sm text-gray-600">Total {inr(total)}</span><button disabled={!sup || !lines.some(l => l.description && l.rate)} onClick={create} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Create purchase order</button></div>
        </div>)}
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Order', 'Supplier', 'Date', 'Total', 'Status', ''].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows === null && <tr><td colSpan={6}><div className="flex justify-center py-8"><Spinner /></div></td></tr>}{rows?.length === 0 && <tr><td colSpan={6}><Empty>No purchase orders yet.</Empty></td></tr>}
            {rows?.map(o => (
              <tr key={o.id} className="border-b border-gray-50"><td className="px-3 py-2 font-medium">{o.number}<span className="block text-xs text-gray-400 font-normal">{o.items.map(i => `${i.description} ×${i.qty}`).join(', ').slice(0, 60)}</span></td><td className="px-3">{o.party}</td><td className="px-3">{day(o.date)}{o.expected_date && <span className="block text-xs text-gray-400">expected {day(o.expected_date)}</span>}</td><td className="px-3 font-medium">{inr(o.total)}</td>
                <td className="px-3"><span className={`text-xs px-2 py-0.5 rounded-full ${ST[o.status]}`}>{o.status}</span></td>
                <td className="px-3 text-right whitespace-nowrap text-xs">{canManage && ['draft', 'sent'].includes(o.status) && <>{o.status === 'draft' && <button onClick={() => status(o, 'sent')} className="text-indigo-600 hover:underline mr-3">Mark sent</button>}<button onClick={() => receive(o)} className="text-green-700 hover:underline mr-3">Receive as bill</button><button onClick={() => status(o, 'cancelled')} className="text-gray-400 hover:underline">Cancel</button></>}</td></tr>))}</tbody></table>
      </div>
    </div>
  )
}
export default function PurchaseOrdersPage() { return <AccountsPageFrame path="purchases/purchase-orders"><PurchaseOrdersView /></AccountsPageFrame> }
