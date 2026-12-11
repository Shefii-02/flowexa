import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { inr } from '../shared'
import { cls, day, Empty } from './shared'

type Row = { id: number; name: string; phone: string | null; gstin: string | null; city: string | null; credit_limit: number; credit_days: number; credit_hold: boolean; due: number; overdue: number; open_documents: number; last_activity: string | null; transactions: number }

/** Customers or suppliers with what they owe / you owe, overdue, credit terms and last activity. Open one to see its ledger statement. */
function PartiesView({ kind }: { kind: 'customer' | 'supplier' }) {
  const nav = useNavigate()
  const [rows, setRows] = useState<Row[] | null>(null); const [totals, setTotals] = useState({ due: 0, overdue: 0, count: 0 }); const [q, setQ] = useState('')
  useEffect(() => { setRows(null); const t = setTimeout(() => api.get('/accounts/parties', { params: { kind, search: q || undefined } }).then(r => { setRows(r.data.data); setTotals(r.data.totals) }).catch(() => setRows([])), q ? 250 : 0); return () => clearTimeout(t) }, [kind, q])
  const cust = kind === 'customer'
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-3 gap-3 text-center">
        {[[cust ? 'Customers' : 'Suppliers', String(totals.count)], [cust ? 'Owed to you' : 'You owe', inr(totals.due)], ['Overdue', inr(totals.overdue)]].map(([l, v]) => <div key={l} className="bg-white border border-gray-200 rounded-xl p-3"><p className="text-xs text-gray-500">{l}</p><p className={`text-lg font-semibold ${l === 'Overdue' && totals.overdue ? 'text-red-600' : 'text-gray-900'}`}>{v}</p></div>)}
      </div>
      <input className={`${cls} w-72`} placeholder="Search name, phone or GSTIN…" value={q} onChange={e => setQ(e.target.value)} />
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{[cust ? 'Customer' : 'Supplier', 'Contact', cust ? 'Credit' : 'Terms', cust ? 'Owes' : 'You owe', 'Overdue', 'Last activity'].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows === null && <tr><td colSpan={6}><div className="flex justify-center py-8"><Spinner /></div></td></tr>}
            {rows?.length === 0 && <tr><td colSpan={6}><Empty>None found. Add {cust ? 'customers' : 'suppliers'} as ledgers under Chart of accounts.</Empty></td></tr>}
            {rows?.map(r => (
              <tr key={r.id} onClick={() => nav(`/accounts/reports?report=ledger&ledger_id=${r.id}`)} className="border-b border-gray-50 cursor-pointer hover:bg-gray-50">
                <td className="px-3 py-2 font-medium text-gray-800">{r.name}{r.credit_hold && <span className="ml-2 text-[10px] px-1.5 py-0.5 rounded bg-red-50 text-red-700">credit hold</span>}<span className="block text-xs text-gray-400 font-normal">{[r.gstin, r.city].filter(Boolean).join(' · ')}</span></td>
                <td className="px-3 text-xs text-gray-500">{r.phone ?? '—'}</td>
                <td className="px-3 text-xs text-gray-500">{r.credit_limit > 0 ? `limit ${inr(r.credit_limit)} · ` : ''}{r.credit_days ? `${r.credit_days} days` : '—'}</td>
                <td className="px-3 font-medium">{inr(r.due)}<span className="block text-[11px] text-gray-400 font-normal">{r.open_documents} open</span></td>
                <td className={`px-3 ${r.overdue ? 'text-red-600 font-medium' : 'text-gray-300'}`}>{r.overdue ? inr(r.overdue) : '—'}</td>
                <td className="px-3 text-xs text-gray-500">{day(r.last_activity)}{r.transactions ? ` · ${r.transactions} txns` : ''}</td></tr>))}</tbody></table>
      </div>
    </div>
  )
}
export const CustomersPage = () => <AccountsPageFrame path="customers"><PartiesView kind="customer" /></AccountsPageFrame>
export const SuppliersPage = () => <AccountsPageFrame path="suppliers"><PartiesView kind="supplier" /></AccountsPageFrame>
