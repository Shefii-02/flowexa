import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { inr, useCanManage } from '../shared'
import { cls, day, Empty, today, useBankAccounts, useParties } from './shared'

type Chq = { id: number; direction: 'received' | 'issued'; number: string; bank_name: string | null; party: string | null; bank: string | null; amount: number; cheque_date: string; status: string; post_dated: boolean; days_to_date: number }
const ST: Record<string, string> = { pending: 'bg-amber-50 text-amber-700', deposited: 'bg-blue-50 text-blue-700', cleared: 'bg-green-50 text-green-700', bounced: 'bg-red-50 text-red-700', cancelled: 'bg-gray-100 text-gray-500' }

/** Cheque and post-dated cheque register. Nothing is booked until a cheque clears; then the receipt / payment is booked against the party and the invoices it settles. */
function ChequesView() {
  const canManage = useCanManage()
  const [rows, setRows] = useState<Chq[] | null>(null); const [sum, setSum] = useState<any>({})
  const [dir, setDir] = useState('')
  const [f, setF] = useState({ direction: 'received', number: '', bank_name: '', party_ledger_id: '', bank_ledger_id: '', amount: '', cheque_date: today() })
  const customers = useParties('customer'); const suppliers = useParties('supplier'); const banks = useBankAccounts()
  const load = useCallback(() => { api.get('/accounts/cheques', { params: { direction: dir || undefined } }).then(r => { setRows(r.data.data); setSum(r.data.summary) }).catch(() => setRows([])) }, [dir])
  useEffect(() => { load() }, [load])
  const add = async () => { try { await api.post('/accounts/cheques', { ...f, party_ledger_id: Number(f.party_ledger_id), bank_ledger_id: Number(f.bank_ledger_id), amount: Number(f.amount) }); setF({ ...f, number: '', amount: '' }); load(); toast.success('Cheque added.') } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Check the details.') } }
  const act = async (c: Chq, a: string) => { try { const r = await api.post(`/accounts/cheques/${c.id}/${a}`); toast.success(r.data.message); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not do that.') } }
  const remove = async (c: Chq) => { if (!window.confirm('Delete this cheque?')) return; try { await api.delete(`/accounts/cheques/${c.id}`); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not delete.') } }
  const parties = f.direction === 'received' ? customers : suppliers
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 lg:grid-cols-5 gap-3 text-center">
        {[['Received, not cleared', inr(sum.received_pending)], ['Issued, not cleared', inr(sum.issued_pending)], ['Post-dated', String(sum.post_dated ?? 0)], ['Due this week', String(sum.due_this_week ?? 0)], ['Bounced', String(sum.bounced ?? 0)]].map(([l, v]) => <div key={l} className="bg-white border border-gray-200 rounded-xl p-3"><p className="text-xs text-gray-500">{l}</p><p className={`text-lg font-semibold ${l === 'Bounced' && sum.bounced ? 'text-red-600' : 'text-gray-900'}`}>{v}</p></div>)}
      </div>
      {canManage && (
        <div className="bg-white border border-gray-200 rounded-xl p-3 flex flex-wrap gap-2 items-end">
          <select className={cls} value={f.direction} onChange={e => setF({ ...f, direction: e.target.value, party_ledger_id: '' })}><option value="received">Received from a customer</option><option value="issued">Issued to a supplier</option></select>
          <select className={cls} value={f.party_ledger_id} onChange={e => setF({ ...f, party_ledger_id: e.target.value })}><option value="">{f.direction === 'received' ? 'Customer…' : 'Supplier…'}</option>{parties.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <select className={cls} value={f.bank_ledger_id} onChange={e => setF({ ...f, bank_ledger_id: e.target.value })}><option value="">Our bank account…</option>{banks.map(b => <option key={b.id} value={b.id}>{b.name}</option>)}</select>
          <input className={`${cls} w-28`} placeholder="Cheque no." value={f.number} onChange={e => setF({ ...f, number: e.target.value })} />
          <input className={`${cls} w-32`} placeholder="Drawn on bank" value={f.bank_name} onChange={e => setF({ ...f, bank_name: e.target.value })} />
          <input className={`${cls} w-28`} type="number" placeholder="Amount ₹" value={f.amount} onChange={e => setF({ ...f, amount: e.target.value })} />
          <input className={cls} type="date" title="Cheque date — after today = post-dated" value={f.cheque_date} onChange={e => setF({ ...f, cheque_date: e.target.value })} />
          <button disabled={!f.party_ledger_id || !f.bank_ledger_id || !f.number || !f.amount} onClick={add} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Add</button>
        </div>)}
      <select className={cls} value={dir} onChange={e => setDir(e.target.value)}><option value="">All cheques</option><option value="received">Received</option><option value="issued">Issued</option></select>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Cheque', 'Party', 'Date', 'Amount', 'Status', ''].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows === null && <tr><td colSpan={6}><div className="flex justify-center py-8"><Spinner /></div></td></tr>}{rows?.length === 0 && <tr><td colSpan={6}><Empty>No cheques yet.</Empty></td></tr>}
            {rows?.map(c => (
              <tr key={c.id} className="border-b border-gray-50">
                <td className="px-3 py-2"><span className={`text-[10px] px-1.5 py-0.5 rounded mr-1.5 ${c.direction === 'received' ? 'bg-green-50 text-green-700' : 'bg-orange-50 text-orange-700'}`}>{c.direction === 'received' ? 'IN' : 'OUT'}</span>{c.number}<span className="block text-xs text-gray-400">{[c.bank_name, c.bank].filter(Boolean).join(' → ')}</span></td>
                <td className="px-3">{c.party}</td><td className="px-3 whitespace-nowrap">{day(c.cheque_date)}{c.post_dated && <span className="ml-1 text-[10px] px-1.5 py-0.5 rounded bg-purple-50 text-purple-700">post-dated</span>}</td>
                <td className="px-3 font-medium">{inr(c.amount)}</td><td className="px-3"><span className={`text-xs px-2 py-0.5 rounded-full ${ST[c.status]}`}>{c.status}</span></td>
                <td className="px-3 text-right whitespace-nowrap text-xs">{canManage && !['cleared', 'cancelled'].includes(c.status) && <>
                  {c.status === 'pending' && c.direction === 'received' && <button onClick={() => act(c, 'deposit')} className="text-indigo-600 hover:underline mr-3">Deposited</button>}
                  <button onClick={() => act(c, 'clear')} className="text-green-700 hover:underline mr-3">Cleared</button><button onClick={() => act(c, 'bounce')} className="text-red-600 hover:underline mr-3">Bounced</button><button onClick={() => act(c, 'cancel')} className="text-gray-400 hover:underline">Cancel</button></>}
                  {canManage && c.status !== 'cleared' && <button onClick={() => remove(c)} className="ml-3 text-gray-300 hover:text-red-600">✕</button>}</td></tr>))}</tbody></table>
      </div>
    </div>
  )
}
export default function ChequesPage() { return <AccountsPageFrame path="cheques"><ChequesView /></AccountsPageFrame> }
