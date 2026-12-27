// HR Administration → Sales — record a catalog-item sale, which auto-posts the staff incentive.
import { confirmDialog } from '@/lib/confirmDialog'
import { thisMonth, todayLocal, fmt } from '@/utils'
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { PageHeader, err, inp, money } from './hrShared'

export default function HrSalesPage({ embedded = false }: { embedded?: boolean }) {
  const month = thisMonth()
  const [rows, setRows] = useState<any[]>([])
  const [summary, setSummary] = useState<any[]>([])
  const [staff, setStaff] = useState<any[]>([])
  const [listings, setListings] = useState<any[]>([])
  const [showForm, setShowForm] = useState(false)
  const [f, setF] = useState({ listing_id: '', staff_id: '', amount: '', sold_at: todayLocal(), item_label: '', note: '' })
  const [saving, setSaving] = useState(false)

  const load = useCallback(() => {
    api.get('/hr/sales', { params: { month } }).then(r => setRows(r.data?.data ?? [])).catch(() => {})
    api.get('/hr/sales/summary', { params: { month } }).then(r => setSummary(r.data?.data ?? [])).catch(() => {})
  }, [month])
  useEffect(() => { load() }, [load])
  useEffect(() => {
    api.get('/hr/staff-options').then(r => setStaff(r.data?.data ?? r.data ?? [])).catch(() => {})
    api.get('/listings', { params: { status: 'active' } }).then(r => setListings(r.data?.data ?? r.data ?? [])).catch(() => {})
  }, [])

  const submit = async () => {
    if (!f.staff_id || !f.amount) { toast.error('Pick a staff member and enter the amount'); return }
    if (!f.listing_id && !f.item_label.trim()) { toast.error('Pick a catalog item or type an item name'); return }
    setSaving(true)
    try {
      const res = await api.post('/hr/sales', {
        listing_id: f.listing_id ? Number(f.listing_id) : null,
        staff_id: Number(f.staff_id),
        amount: Number(f.amount),
        sold_at: f.sold_at,
        item_label: f.item_label.trim() || undefined,
        note: f.note.trim() || undefined,
      })
      const inc = res.data?.data?.incentive
      if (inc && Number(inc.amount) > 0) toast.success('Sale recorded — incentive posted.')
      else toast.success('Sale recorded. No incentive was posted — no incentive rule matched this sale.')
      setShowForm(false)
      setF({ listing_id: '', staff_id: '', amount: '', sold_at: todayLocal(), item_label: '', note: '' })
      load()
    } catch (e) { toast.error(err(e)) }
    finally { setSaving(false) }
  }

  const voidSale = async (id: number) => {
    if (!(await confirmDialog('Void this sale? Its unpaid incentive is removed too.'))) return
    try { await api.delete(`/hr/sales/${id}`); load() } catch (e) { toast.error(err(e)) }
  }

  return (
    <div className={embedded ? 'space-y-4' : 'p-6 mx-auto space-y-4'}>
      {!embedded && <PageHeader icon="🧾" title="Sales" sub="Record what each staff member sold — the incentive posts automatically" />}

      <div className="bg-indigo-50 border border-indigo-200 rounded-xl px-4 py-2.5 text-xs text-indigo-700">
        Recording a sale credits the staff member automatically — the incentive uses the item's own % if set, otherwise the matching category rule. A lead reaching <b>enrolled</b> with an item + amount also records a sale on its own.
      </div>

      {summary.length > 0 && (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
          {summary.map(s => (
            <div key={s.staff_id} className="bg-white border border-gray-200 rounded-xl p-3">
              <div className="text-sm font-medium">{s.staff_name}</div>
              <div className="text-xs text-gray-500 mt-1">{s.sales_count} sales · incentive {money(s.incentive_total)}</div>
              <div className="text-lg font-bold mt-1">{money(s.sold_total)}{s.target > 0 && <span className="text-xs font-normal text-gray-400"> / {money(s.target)}</span>}</div>
              {s.progress != null && (
                <div className="h-1.5 bg-gray-100 rounded-full overflow-hidden mt-1.5">
                  <div className={`h-full rounded-full ${s.progress >= 100 ? 'bg-green-500' : 'bg-indigo-400'}`} style={{ width: `${Math.min(s.progress, 100)}%` }} />
                </div>
              )}
            </div>
          ))}
        </div>
      )}

      <div className="flex items-center justify-between">
        <h3 className="text-sm font-semibold text-gray-700">Sales this month</h3>
        <button onClick={() => setShowForm(v => !v)} className="text-sm bg-indigo-600 text-white rounded-lg px-3 py-2">{showForm ? 'Cancel' : '+ Record sale'}</button>
      </div>

      {showForm && (
        <div className="bg-white border border-gray-200 rounded-xl p-4 grid grid-cols-2 gap-3">
          <label className="block"><span className="block text-xs font-medium text-gray-600 mb-1">Catalog item</span>
            <select value={f.listing_id} onChange={e => setF(p => ({ ...p, listing_id: e.target.value }))} className={inp}>
              <option value="">— catalog item —</option>
              {listings.map((l: any) => <option key={l.id} value={l.id}>{l.title}{l.price ? ` (${money(l.price)})` : ''}</option>)}
            </select></label>
          <label className="block"><span className="block text-xs font-medium text-gray-600 mb-1">Item name <span className="font-normal text-gray-400">(if not in the catalog)</span></span>
            <input value={f.item_label} onChange={e => setF(p => ({ ...p, item_label: e.target.value }))} placeholder="…or type an item name" className={inp} /></label>
          <label className="block"><span className="block text-xs font-medium text-gray-600 mb-1">Staff member</span>
            <select value={f.staff_id} onChange={e => setF(p => ({ ...p, staff_id: e.target.value }))} className={inp}>
              <option value="">— staff member —</option>
              {staff.map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select></label>
          <label className="block"><span className="block text-xs font-medium text-gray-600 mb-1">Sale amount (₹)</span>
            <input type="number" value={f.amount} onChange={e => setF(p => ({ ...p, amount: e.target.value }))} placeholder="Sale amount" className={inp} /></label>
          <label className="block"><span className="block text-xs font-medium text-gray-600 mb-1">Sale date</span>
            <input type="date" value={f.sold_at} onChange={e => setF(p => ({ ...p, sold_at: e.target.value }))} className={inp} /></label>
          <label className="block"><span className="block text-xs font-medium text-gray-600 mb-1">Note <span className="font-normal text-gray-400">(optional)</span></span>
            <input value={f.note} onChange={e => setF(p => ({ ...p, note: e.target.value }))} placeholder="Note (optional)" className={inp} /></label>
          <div className="col-span-2 flex justify-end">
            <button onClick={submit} disabled={saving} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">{saving ? 'Saving…' : 'Record sale'}</button>
          </div>
        </div>
      )}

      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm">
          <thead><tr className="text-left text-gray-400 border-b border-gray-100">
            <th className="p-2">Customer</th><th className="p-2">Item</th><th className="p-2">Staff</th><th className="p-2">Lead created</th><th className="p-2">Closed</th><th className="p-2 text-right">Deal value</th><th className="p-2 text-right">Lead value</th><th className="p-2">Admission</th><th className="p-2 text-right">Counted</th><th className="p-2">Incentive</th><th className="p-2">Date</th><th className="p-2"></th>
          </tr></thead>
          <tbody>
            {rows.map(r => (
              <tr key={r.id} className="border-b border-gray-50">
                <td className="p-2 min-w-[150px]">
                  {r.deal?.customer?.name || r.contact?.name ? <p className="font-medium text-gray-800">{r.deal?.customer?.name ?? r.contact?.name}</p> : <p className="text-gray-300">—</p>}
                  {(r.deal?.customer?.phone ?? r.contact?.phone) && <p className="text-[11px] text-gray-400 font-mono">{r.deal?.customer?.phone ?? r.contact?.phone}</p>}
                  {r.deal?.customer?.email && <p className="text-[11px] text-gray-400">{r.deal.customer.email}</p>}
                  {(r.deal?.category || r.deal?.source) && <div className="mt-1 flex flex-wrap gap-1">
                    {r.deal?.category && <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-medium text-indigo-700">{r.deal.category}</span>}
                    {r.deal?.source && <span className="rounded-full bg-sky-50 px-2 py-0.5 text-[10px] font-medium text-sky-700">{String(r.deal.source).replace(/_/g, ' ')}</span>}
                  </div>}
                </td>
                <td className="p-2">{r.item_label || r.listing?.title || '—'}{r.lead_id && <span className="text-[10px] text-gray-400 ml-1">· from lead</span>}</td>
                <td className="p-2">{r.staff?.name}</td>
                <td className="p-2 text-xs text-gray-500 whitespace-nowrap">{r.deal?.lead_created_at ? fmt.date(r.deal.lead_created_at) : '—'}</td>
                <td className="p-2 text-xs text-gray-500 whitespace-nowrap">{r.deal?.lead_closed_at ? fmt.date(r.deal.lead_closed_at) : '—'}</td>
                <td className="p-2 text-right">{r.deal?.deal_value != null ? money(r.deal.deal_value) : '—'}</td>
                <td className="p-2 text-right text-gray-500">{r.deal?.lead_value != null ? money(r.deal.lead_value) : '—'}</td>
                <td className="p-2 text-xs whitespace-nowrap">
                  {r.deal?.admission === 'installment' ? <>
                    <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700">Installment</span>
                    <p className="mt-0.5 text-gray-500">Paid {money(r.deal.installment.paid)} / {money(r.deal.installment.total)}</p>
                    <p className="text-gray-400">Balance {money(r.deal.installment.balance)}</p>
                    <p className="text-gray-400" title="What the incentive is calculated on (Installment settings)">Incentive on: {r.deal.installment.incentive_on}</p>
                  </> : r.deal?.admission === 'full' ? <span className="rounded-full bg-green-50 px-2 py-0.5 text-[11px] font-medium text-green-700">Full payment</span> : <span className="text-gray-300">—</span>}
                </td>
                <td className="p-2 text-right" title="The amount this row credits to the target (an installment row = that payment)">{money(r.amount)}</td>
                <td className="p-2">{r.incentive
                  ? <>{money(r.incentive.amount)} <span className="text-[10px] text-gray-400">{r.incentive.status}</span></>
                  : <span className="text-[11px] text-gray-400" title={String(r.note ?? '').startsWith('Installment payment') ? 'Counts toward the target; the incentive for this payment is recorded separately under the installment rules' : 'No incentive on this sale'}>{String(r.note ?? '').startsWith('Installment payment') ? 'via installment rules' : '—'}</span>}</td>
                <td className="p-2 text-gray-500">{fmt.date(String(r.sold_at).slice(0, 10))}</td>
                <td className="p-2"><button onClick={() => voidSale(r.id)} className="text-xs text-red-500 hover:underline">Void</button></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan={12} className="p-4 text-center text-gray-400 text-sm">No sales recorded this month.</td></tr>}
          </tbody>
        </table>
      </div>
    </div>
  )
}
