import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { fmt } from '@/utils'
import { useStaffOptions, inputCls, PageTitle } from './hrPeople'

type Loan = { id: number; name: string; kind: string; amount: number; monthly_deduction: number; balance: number; status: string; issued_on: string | null; note: string | null }

/** Loans & advances: the instalment is taken off each payslip until the balance is cleared. */
export default function HrLoansPage() {
  const people = useStaffOptions()
  const [rows, setRows] = useState<Loan[]>([])
  const [f, setF] = useState({ user_id: '', kind: 'advance', amount: '', monthly_deduction: '', note: '' })
  const load = useCallback(() => { api.get('/hr/loans').then(r => setRows(r.data?.data ?? [])).catch(() => toast.error('Could not load loans.')) }, [])
  useEffect(() => { load() }, [load])

  const add = async () => {
    try {
      await api.post('/hr/loans', { ...f, user_id: Number(f.user_id), amount: Number(f.amount), monthly_deduction: Number(f.monthly_deduction), issued_on: new Date().toISOString().slice(0, 10) })
      setF({ user_id: '', kind: 'advance', amount: '', monthly_deduction: '', note: '' }); load(); toast.success('Added — it comes off the next payroll run.')
    } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not add.') }
  }
  const close = async (id: number) => { await api.patch(`/hr/loans/${id}`, { status: 'closed' }); load() }

  return (
    <div className="space-y-4">
      <PageTitle sub="Recovered automatically through payroll — each run deducts the monthly amount until the balance reaches zero.">Loans & advances</PageTitle>
      <div className="bg-white border border-gray-200 rounded-xl p-4 flex flex-wrap gap-2 items-end">
        <select className={inputCls} value={f.user_id} onChange={e => setF({ ...f, user_id: e.target.value })}><option value="">Employee…</option>{people.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
        <select className={inputCls} value={f.kind} onChange={e => setF({ ...f, kind: e.target.value })}><option value="advance">Advance</option><option value="loan">Loan</option></select>
        <input className={`${inputCls} w-28`} type="number" placeholder="Amount ₹" value={f.amount} onChange={e => setF({ ...f, amount: e.target.value })} />
        <input className={`${inputCls} w-36`} type="number" placeholder="Monthly deduction ₹" value={f.monthly_deduction} onChange={e => setF({ ...f, monthly_deduction: e.target.value })} />
        <input className={`${inputCls} flex-1 min-w-[140px]`} placeholder="Note (optional)" value={f.note} onChange={e => setF({ ...f, note: e.target.value })} />
        <button disabled={!f.user_id || !f.amount || !f.monthly_deduction} onClick={add} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Add</button>
      </div>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Employee', 'Type', 'Amount', 'Per month', 'Balance', 'Status', ''].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows.length === 0 && <tr><td colSpan={7} className="px-3 py-6 text-center text-gray-400">No loans or advances yet.</td></tr>}
            {rows.map(l => (<tr key={l.id} className="border-b border-gray-50"><td className="px-3 py-2 font-medium">{l.name}</td><td className="px-3 capitalize">{l.kind}</td><td className="px-3">₹{fmt.number(l.amount)}</td><td className="px-3">₹{fmt.number(l.monthly_deduction)}</td>
              <td className="px-3 font-semibold">₹{fmt.number(l.balance)}</td><td className="px-3"><span className={`text-xs px-2 py-0.5 rounded-full ${l.status === 'active' ? 'bg-amber-50 text-amber-700' : 'bg-gray-100 text-gray-500'}`}>{l.status}</span></td>
              <td className="px-3 text-right">{l.status === 'active' && <button onClick={() => close(l.id)} className="text-xs text-gray-500 hover:text-red-600">Close / write off</button>}</td></tr>))}</tbody></table>
      </div>
    </div>
  )
}
