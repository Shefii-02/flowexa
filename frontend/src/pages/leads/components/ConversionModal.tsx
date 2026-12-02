// Shown when a lead reaches Enrolled: confirm the product / item, what it was worth and what the lead cost, how it is being paid (in full
// or in installments — number of payments and their dates) and a note. An installment purchase is saved straight into the lead's
// installment plan, so the Installments page follows it up.
import { useEffect, useMemo, useState } from 'react'
import toast from 'react-hot-toast'
import { installmentApi, leadActivityApi, leadApi } from '@/api'
import { Button, Modal } from '@/components/ui'
import { usePermission } from '@/store'
import { fmt, getError } from '@/utils'

type Item = { id: number; title: string; price?: number | string | null }
type Row = { due_date: string; amount: string }

const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const addMonths = (iso: string, n: number) => { const d = new Date(iso + 'T00:00:00'); const day = d.getDate(); d.setMonth(d.getMonth() + n); if (d.getDate() < day) d.setDate(0); return ymd(d) }
const addDays = (iso: string, n: number) => { const d = new Date(iso + 'T00:00:00'); d.setDate(d.getDate() + n); return ymd(d) }
const r2 = (n: number) => Math.round(n * 100) / 100

/** `moveToStage` = opened from a tap on the pipeline's Enrolled step: saving also moves the lead to Enrolled — after the item, value and plan are in,
 *  so the sale (and incentive) is recorded with the right amounts. */
export default function ConversionModal({ open, lead, listings, onClose, onSaved, moveToStage }: {
  open: boolean; lead: any; listings: Item[]; onClose: () => void; onSaved: (opts: { installments: boolean }) => void; moveToStage?: boolean
}) {
  const [listingId, setListingId] = useState('')
  const [sale, setSale] = useState('')
  const [cost, setCost] = useState('')
  const [pay, setPay] = useState<'full' | 'installments'>('full')
  const [count, setCount] = useState('3')
  const [every, setEvery] = useState<'month' | 'week'>('month')
  const [first, setFirst] = useState(() => addDays(ymd(new Date()), 30))
  const [rows, setRows] = useState<Row[]>([])
  const [note, setNote] = useState('')
  const [hasPlan, setHasPlan] = useState(false)
  const [saving, setSaving] = useState(false)
  const canCost = usePermission('leads.manage')   // the lead cost is a team-head figure (same rule as the call log)

  // start from what the lead already has
  useEffect(() => {
    if (!open || !lead) return
    setListingId(lead.listing_id ? String(lead.listing_id) : ''); setSale(lead.sale_value != null ? String(lead.sale_value) : ''); setCost(lead.cost != null ? String(lead.cost) : '')
    setPay('full'); setCount('3'); setEvery('month'); setFirst(addDays(ymd(new Date()), 30)); setNote('')
    installmentApi.forLead(lead.id).then((r) => setHasPlan(!!r.data?.plan)).catch(() => setHasPlan(false))
  }, [open, lead?.id])  // eslint-disable-line react-hooks/exhaustive-deps

  const item = listings.find((l) => String(l.id) === listingId)
  const pickItem = (id: string) => {
    setListingId(id)
    const p = listings.find((l) => String(l.id) === id)?.price
    if (p != null && p !== '') setSale(String(p))   // the item's price is the starting deal value
  }

  // split the deal value evenly across the chosen number of payments (the last absorbs the rounding); dates follow the interval
  const total = +sale || 0
  useEffect(() => {
    if (pay !== 'installments') return
    const n = Math.max(1, Math.min(60, Math.floor(+count) || 1))
    const base = Math.floor((total / n) * 100) / 100
    const out: Row[] = Array.from({ length: n }, (_, i) => ({ due_date: every === 'month' ? addMonths(first, i) : addDays(first, 7 * i), amount: String(base) }))
    if (out.length) out[n - 1].amount = String(r2(total - base * (n - 1)))
    setRows(out)
  }, [pay, count, every, first, total])
  const sum = useMemo(() => r2(rows.reduce((a, r) => a + (+r.amount || 0), 0)), [rows])
  const planOk = pay === 'full' || (total > 0 && rows.length > 0 && Math.abs(sum - total) <= 0.009 && rows.every((r) => r.due_date))

  const save = async () => {
    if (!lead) return
    setSaving(true)
    try {
      await leadApi.update(lead.id, { listing_id: listingId ? Number(listingId) : null, ...(sale !== '' ? { sale_value: Number(sale) } : {}) })
      if (canCost && cost !== '') await leadActivityApi.setCost(lead.id, Number(cost))
      if (pay === 'installments') {
        await installmentApi.createPlan(lead.id, { total_amount: total, installments: rows.map((r) => ({ due_date: r.due_date, amount: +r.amount })), note: note.trim().slice(0, 255) || undefined })
      }
      if (moveToStage && lead.stage !== 'enrolled') await leadApi.update(lead.id, { stage: 'enrolled', reason: note.trim() || undefined })
      if (note.trim()) await leadApi.addNote(lead.id, `Sale: ${note.trim()}`)
      toast.success(pay === 'installments' ? `Saved — ${rows.length} installment${rows.length === 1 ? '' : 's'} set up.` : 'Conversion details saved.')
      onSaved({ installments: pay === 'installments' })
    } catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }

  const setRow = (i: number, k: keyof Row, v: string) => setRows((rs) => rs.map((r, j) => (j === i ? { ...r, [k]: v } : r)))

  return (
    <Modal open={open} onClose={onClose} title={moveToStage ? 'Enrolled — conversion & payment details' : 'Conversion details'} size="lg"
      footer={<div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" onClick={onClose}>{moveToStage ? 'Cancel' : 'Skip for now'}</Button>
        <Button onClick={save} loading={saving} disabled={!planOk}>{pay === 'installments' ? (moveToStage ? 'Enroll & create installments' : 'Save & create installments') : (moveToStage ? 'Enroll' : 'Save')}</Button>
      </div>}>
      <div className="space-y-4 text-sm">
        <p className="text-gray-600">{moveToStage ? 'Enter what was bought and how it is paid — the lead moves to Enrolled when you save.' : 'Nice — this lead is converted. Confirm what was bought and how it is paid, so reports, incentives and follow-ups are right. You can change these later.'} You can change these later.</p>

        <label className="block"><span className="label">Product / item</span>
          <select className="select w-full mt-1" value={listingId} onChange={(e) => pickItem(e.target.value)} data-testid="conv-item">
            <option value="">— Select the item they bought —</option>
            {listings.map((it) => <option key={it.id} value={it.id}>{it.title}{it.price ? ` (${fmt.currency(Number(it.price))})` : ''}</option>)}
          </select>
          {item?.price ? <span className="text-xs text-gray-400">Listed price {fmt.currency(Number(item.price))} — change the deal value below if a discount was given.</span> : null}
        </label>

        <div className="grid grid-cols-2 gap-3">
          <label className="block"><span className="label">Deal value (₹)</span>
            <input type="number" min={0} className="input w-full mt-1" placeholder="Total amount for this sale" value={sale} onChange={(e) => setSale(e.target.value)} /></label>
          {canCost && (
            <label className="block"><span className="label">Lead cost (₹)</span>
              <input type="number" min={0} className="input w-full mt-1" placeholder="Ad spend etc. — optional" value={cost} onChange={(e) => setCost(e.target.value)} /></label>
          )}
        </div>

        <div>
          <span className="label">Payment</span>
          <div className="mt-1 flex gap-4">
            <label className="flex items-center gap-1.5"><input type="radio" checked={pay === 'full'} onChange={() => setPay('full')} /> Paid in full</label>
            <label className="flex items-center gap-1.5"><input type="radio" checked={pay === 'installments'} onChange={() => setPay('installments')} /> In installments</label>
          </div>
        </div>

        {pay === 'installments' && (
          <div className="rounded-lg border border-gray-200 p-3 space-y-3" data-testid="conv-installments">
            {hasPlan && <p className="rounded bg-amber-50 border border-amber-200 px-2.5 py-1.5 text-xs text-amber-800">This lead already has an installment plan. Saving replaces it (not possible once a payment has been recorded — edit the installments instead).</p>}
            {total <= 0 && <p className="text-xs text-amber-700">Enter the deal value above first — it is split across the payments.</p>}
            <div className="grid grid-cols-3 gap-3">
              <label className="block"><span className="label">No. of payments</span>
                <input type="number" min={1} max={60} className="input w-full mt-1" value={count} onChange={(e) => setCount(e.target.value)} /></label>
              <label className="block"><span className="label">First due date</span>
                <input type="date" className="input w-full mt-1" value={first} onChange={(e) => setFirst(e.target.value)} /></label>
              <label className="block"><span className="label">Repeats</span>
                <select className="select w-full mt-1" value={every} onChange={(e) => setEvery(e.target.value as 'month' | 'week')}><option value="month">Every month</option><option value="week">Every week</option></select></label>
            </div>
            <div className="max-h-52 overflow-y-auto divide-y divide-gray-100 border border-gray-100 rounded-md">
              {rows.map((r, i) => (
                <div key={i} className="flex items-center gap-2 px-2.5 py-1.5">
                  <span className="w-6 text-xs text-gray-400">#{i + 1}</span>
                  <input type="date" className="input !py-1 flex-1" value={r.due_date} onChange={(e) => setRow(i, 'due_date', e.target.value)} />
                  <input type="number" min={0} step="0.01" className="input !py-1 w-32" value={r.amount} onChange={(e) => setRow(i, 'amount', e.target.value)} />
                </div>
              ))}
            </div>
            <p className={`text-xs ${Math.abs(sum - total) <= 0.009 ? 'text-gray-500' : 'text-red-600'}`}>
              Total of installments {fmt.currency(sum)} · deal value {fmt.currency(total)}{Math.abs(sum - total) > 0.009 ? ' — they must match' : ' ✓'}
            </p>
          </div>
        )}

        <label className="block"><span className="label">Description / note</span>
          <textarea className="textarea w-full mt-1" rows={2} placeholder="Anything worth remembering about this sale — discount given, payment promise, batch…" value={note} onChange={(e) => setNote(e.target.value)} /></label>
      </div>
    </Modal>
  )
}
