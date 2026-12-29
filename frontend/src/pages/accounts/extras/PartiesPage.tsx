import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { Button, Input, Modal, Select, Spinner } from '@/components/ui'
import { accountsApi } from '@/api'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import LeadDuesPanel from '../leadsales/LeadDuesPanel'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { inr, GST_STATES, useCanManage } from '../shared'
import { cls, day, Empty } from './shared'

type Row = { id: number; name: string; phone: string | null; gstin: string | null; city: string | null; credit_limit: number; credit_days: number; credit_hold: boolean; due: number; overdue: number; open_documents: number; last_activity: string | null; transactions: number }

/** Customers or suppliers with what they owe / you owe, overdue, credit terms and last activity. Open one to see its ledger statement. */
function PartiesView({ kind }: { kind: 'customer' | 'supplier' }) {
  const nav = useNavigate()
  const [rows, setRows] = useState<Row[] | null>(null); const [totals, setTotals] = useState({ due: 0, overdue: 0, count: 0 }); const [q, setQ] = useState('')
  const [tick, setTick] = useState(0)
  const [form, setForm] = useState<any>(null); const [saving, setSaving] = useState(false)
  const canManage = useCanManage()
  useEffect(() => { setRows(null); const t = setTimeout(() => api.get('/accounts/parties', { params: { kind, search: q || undefined } }).then(r => { setRows(r.data.data); setTotals(r.data.totals) }).catch(() => setRows([])), q ? 250 : 0); return () => clearTimeout(t) }, [kind, q, tick])
  const cust = kind === 'customer'
  const set = (k: string, v: any) => setForm((f: any) => ({ ...f, [k]: v }))
  const save = async () => {
    if (!form.name.trim()) { toast.error('Enter the name'); return }
    setSaving(true)
    try {
      await accountsApi.createLedger({
        name: form.name.trim(), group: cust ? 'debtor' : 'creditor', nature: cust ? 'asset' : 'liability', opening_balance: 0, opening_type: cust ? 'dr' : 'cr',
        gstin: form.gstin || null, state_code: form.state_code || null, phone: form.phone || null, email: form.email || null, address: form.address || null, city: form.city || null, pincode: form.pincode || null,
        ...(cust ? { credit_limit: Number(form.credit_limit) || 0, credit_days: Number(form.credit_days) || 0 } : {}),
      })
      toast.success(`${cust ? 'Customer' : 'Supplier'} added`); setForm(null); setTick(t => t + 1)
    } catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-3 gap-3 text-center">
        {[[cust ? 'Customers' : 'Suppliers', String(totals.count)], [cust ? 'Owed to you' : 'You owe', inr(totals.due)], ['Overdue', inr(totals.overdue)]].map(([l, v]) => <div key={l} className="bg-white border border-gray-200 rounded-xl p-3"><p className="text-xs text-gray-500">{l}</p><p className={`text-lg font-semibold ${l === 'Overdue' && totals.overdue ? 'text-red-600' : 'text-gray-900'}`}>{v}</p></div>)}
      </div>
      <div className="flex flex-wrap items-center gap-3">
        <input className={`${cls} w-72`} placeholder="Search name, phone or GSTIN…" value={q} onChange={e => setQ(e.target.value)} />
        {canManage && <Button onClick={() => setForm({ name: '', gstin: '', state_code: '', phone: '', email: '', address: '', city: '', pincode: '', credit_limit: '', credit_days: '' })}>+ New {cust ? 'customer' : 'supplier'}</Button>}
      </div>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{[cust ? 'Customer' : 'Supplier', 'Contact', cust ? 'Credit' : 'Terms', cust ? 'Owes' : 'You owe', 'Overdue', 'Last activity'].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows === null && <tr><td colSpan={6}><div className="flex justify-center py-8"><Spinner /></div></td></tr>}
            {rows?.length === 0 && <tr><td colSpan={6}><Empty>None yet. Press “+ New {cust ? 'customer' : 'supplier'}” to add one.</Empty></td></tr>}
            {rows?.map(r => (
              <tr key={r.id} onClick={() => nav(`/accounts/reports?report=ledger&ledger_id=${r.id}`)} className="border-b border-gray-50 cursor-pointer hover:bg-gray-50">
                <td className="px-3 py-2 font-medium text-gray-800">{r.name}{r.credit_hold && <span className="ml-2 text-[10px] px-1.5 py-0.5 rounded bg-red-50 text-red-700">credit hold</span>}<span className="block text-xs text-gray-400 font-normal">{[r.gstin, r.city].filter(Boolean).join(' · ')}</span></td>
                <td className="px-3 text-xs text-gray-500">{r.phone ?? '—'}</td>
                <td className="px-3 text-xs text-gray-500">{r.credit_limit > 0 ? `limit ${inr(r.credit_limit)} · ` : ''}{r.credit_days ? `${r.credit_days} days` : '—'}</td>
                <td className="px-3 font-medium">{inr(r.due)}<span className="block text-[11px] text-gray-400 font-normal">{r.open_documents} open</span></td>
                <td className={`px-3 ${r.overdue ? 'text-red-600 font-medium' : 'text-gray-300'}`}>{r.overdue ? inr(r.overdue) : '—'}</td>
                <td className="px-3 text-xs text-gray-500">{day(r.last_activity)}{r.transactions ? ` · ${r.transactions} txns` : ''}</td></tr>))}</tbody></table>
      </div>
      <Modal open={!!form} onClose={() => setForm(null)} title={`New ${cust ? 'customer' : 'supplier'}`}
        footer={<><Button variant="secondary" onClick={() => setForm(null)}>Cancel</Button><Button onClick={save} loading={saving}>Save</Button></>}>
        {form && (
          <div className="grid sm:grid-cols-2 gap-4">
            <div className="sm:col-span-2"><Input label="Name" value={form.name} onChange={e => set('name', e.target.value)} /></div>
            <Input label="Phone" value={form.phone} onChange={e => set('phone', e.target.value)} />
            <Input label="Email" value={form.email} onChange={e => set('email', e.target.value)} />
            <Input label="GSTIN" value={form.gstin} onChange={e => set('gstin', e.target.value.toUpperCase())} />
            <Select label="State" value={form.state_code} onChange={e => set('state_code', e.target.value)} options={[{ value: '', label: 'Select state' }, ...GST_STATES.map(([c, n]) => ({ value: c, label: `${c} — ${n}` }))]} />
            <div className="sm:col-span-2"><Input label="Address" value={form.address} onChange={e => set('address', e.target.value)} /></div>
            <Input label="City" value={form.city} onChange={e => set('city', e.target.value)} />
            <Input label="Pincode" maxLength={6} value={form.pincode} onChange={e => set('pincode', e.target.value.replace(/\D/g, ''))} />
            {cust && <>
              <Input label="Credit limit (0 = none)" type="number" min="0" value={form.credit_limit} onChange={e => set('credit_limit', e.target.value)} />
              <Input label="Payment terms (days)" type="number" min="0" value={form.credit_days} onChange={e => set('credit_days', e.target.value)} />
            </>}
            <p className="text-xs text-gray-500 sm:col-span-2">Opening balances are set on the ledger under Chart of accounts.</p>
          </div>)}
      </Modal>
    </div>
  )
}
export const CustomersPage = () => <AccountsPageFrame path="customers"><div className="space-y-8"><LeadDuesPanel title="Installments & follow-ups — customers who converted" /><PartiesView kind="customer" /></div></AccountsPageFrame>
export const SuppliersPage = () => <AccountsPageFrame path="suppliers"><PartiesView kind="supplier" /></AccountsPageFrame>
