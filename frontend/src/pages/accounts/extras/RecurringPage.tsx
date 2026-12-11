import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { inr, useCanManage } from '../shared'
import { cls, day, Empty, today, useParties } from './shared'

type T = { id: number; kind: string; title: string; party: string | null; frequency: string; next_date: string; end_date: string | null; is_active: number | boolean; template: { items?: { description: string; qty: number; rate: number; gst_rate: number }[] } }

/** Recurring invoices and bills (rent, subscriptions, retainers): set it up once, and the voucher is created on each due date (every night at 1:15). */
function RecurringView() {
  const canManage = useCanManage()
  const [rows, setRows] = useState<T[] | null>(null)
  const [f, setF] = useState({ kind: 'sales', title: '', party_ledger_id: '', frequency: 'monthly', next_date: today(), description: '', rate: '', gst_rate: '0' })
  const customers = useParties('customer'); const suppliers = useParties('supplier')
  const load = useCallback(() => { api.get('/accounts/recurring').then(r => setRows(r.data.data)).catch(() => setRows([])) }, [])
  useEffect(() => { load() }, [load])
  const add = async () => {
    try { await api.post('/accounts/recurring', { kind: f.kind, title: f.title, party_ledger_id: Number(f.party_ledger_id), frequency: f.frequency, next_date: f.next_date, template: { items: [{ description: f.description || f.title, qty: 1, rate: Number(f.rate), gst_rate: Number(f.gst_rate) }] } }); setF({ ...f, title: '', description: '', rate: '' }); load(); toast.success('Set up.') }
    catch (e: any) { toast.error(e?.response?.data?.message ?? 'Check the details.') }
  }
  const toggle = async (t: T) => { await api.patch(`/accounts/recurring/${t.id}`, { is_active: !t.is_active }); load() }
  const run = async (t: T) => { try { const r = await api.post(`/accounts/recurring/${t.id}/run`); toast.success(r.data.message); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not create it.') } }
  const remove = async (t: T) => { if (window.confirm(`Delete “${t.title}”? Vouchers already created stay.`)) { await api.delete(`/accounts/recurring/${t.id}`); load() } }
  const parties = f.kind === 'sales' ? customers : suppliers
  return (
    <div className="space-y-4">
      {canManage && (
        <div className="bg-white border border-gray-200 rounded-xl p-3 flex flex-wrap gap-2 items-end">
          <select className={cls} value={f.kind} onChange={e => setF({ ...f, kind: e.target.value, party_ledger_id: '' })}><option value="sales">Invoice (to a customer)</option><option value="purchase">Bill (from a supplier)</option></select>
          <select className={cls} value={f.party_ledger_id} onChange={e => setF({ ...f, party_ledger_id: e.target.value })}><option value="">{f.kind === 'sales' ? 'Customer…' : 'Supplier…'}</option>{parties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <input className={`${cls} w-44`} placeholder="Name, e.g. Office rent" value={f.title} onChange={e => setF({ ...f, title: e.target.value })} />
          <input className={`${cls} w-40`} placeholder="Line description" value={f.description} onChange={e => setF({ ...f, description: e.target.value })} />
          <input className={`${cls} w-24`} type="number" placeholder="Amount ₹" value={f.rate} onChange={e => setF({ ...f, rate: e.target.value })} />
          <select className={`${cls} w-24`} value={f.gst_rate} onChange={e => setF({ ...f, gst_rate: e.target.value })}>{[0, 5, 12, 18, 28].map(g => <option key={g} value={g}>GST {g}%</option>)}</select>
          <select className={cls} value={f.frequency} onChange={e => setF({ ...f, frequency: e.target.value })}>{['weekly', 'monthly', 'quarterly', 'yearly'].map(x => <option key={x} value={x}>{x}</option>)}</select>
          <label className="text-xs text-gray-500">First on<input className={`block ${cls}`} type="date" value={f.next_date} onChange={e => setF({ ...f, next_date: e.target.value })} /></label>
          <button disabled={!f.party_ledger_id || !f.title || !f.rate} onClick={add} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Add</button>
        </div>)}
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Name', 'Party', 'Amount', 'Repeats', 'Next', ''].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows === null && <tr><td colSpan={6}><div className="flex justify-center py-8"><Spinner /></div></td></tr>}{rows?.length === 0 && <tr><td colSpan={6}><Empty>No recurring invoices or bills yet.</Empty></td></tr>}
            {rows?.map(t => { const it = t.template.items?.[0]; return (
              <tr key={t.id} className={`border-b border-gray-50 ${t.is_active ? '' : 'opacity-50'}`}>
                <td className="px-3 py-2 font-medium">{t.title}<span className="block text-xs text-gray-400 capitalize">{t.kind === 'sales' ? 'invoice' : 'bill'}</span></td><td className="px-3">{t.party}</td>
                <td className="px-3">{it ? inr(it.rate * it.qty) : '—'}{it && it.gst_rate ? <span className="text-xs text-gray-400"> + {it.gst_rate}% GST</span> : ''}</td><td className="px-3 capitalize">{t.frequency}</td><td className="px-3">{t.is_active ? day(t.next_date) : 'paused'}</td>
                <td className="px-3 text-right whitespace-nowrap text-xs">{canManage && <><button onClick={() => run(t)} disabled={!t.is_active} className="text-indigo-600 hover:underline mr-3 disabled:opacity-30">Run now</button><button onClick={() => toggle(t)} className="text-gray-500 hover:underline mr-3">{t.is_active ? 'Pause' : 'Resume'}</button><button onClick={() => remove(t)} className="text-gray-300 hover:text-red-600">✕</button></>}</td></tr>) })}</tbody></table>
      </div>
    </div>
  )
}
export default function RecurringPage() { return <AccountsPageFrame path="recurring"><RecurringView /></AccountsPageFrame> }
