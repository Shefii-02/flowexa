// Shown when a lead reaches Enrolled: confirm the product / item, what it was worth and what the lead cost, how it is being paid (in full
// or in installments — number of payments and their dates) and a note. An installment purchase is saved straight into the lead's
// installment plan, so the Installments page follows it up.
import { useEffect, useMemo, useState } from 'react'
import toast from 'react-hot-toast'
import { installmentApi, leadActivityApi, leadApi } from '@/api'
import { Button, Modal } from '@/components/ui'
import { usePermission, useModule } from '@/store'
import { fmt, getError } from '@/utils'
import { useLeadRules } from '@/lib/useLeadRules'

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
  const hasInstallments = useModule('installments')   // paying in parts is the Installments & Incentives service
  const [listingId, setListingId] = useState('')
  const [sale, setSale] = useState('')
  const [cost, setCost] = useState('')
  const [pay, setPay] = useState<'full' | 'installments'>('full')
  const [count, setCount] = useState('3')
  const [every, setEvery] = useState<'month' | 'week'>('month')
  const [first, setFirst] = useState(() => ymd(new Date()))   // the first payment is today unless changed
  const [rows, setRows] = useState<Row[]>([])
  const [note, setNote] = useState('')
  const [admissionDate, setAdmissionDate] = useState(() => ymd(new Date()))   // the day it was won — today unless changed
  const [hasPlan, setHasPlan] = useState(false)
  // the first installment can be taken right now: mark it paid with how it was paid
  const [paidNow, setPaidNow] = useState(false)
  const [pf, setPf] = useState({ amount: '', paid_on: ymd(new Date()), method: 'UPI', reference: '' })
  const [saving, setSaving] = useState(false)
  const rules = useLeadRules()
  const canCost = usePermission('leads.manage') && rules.show_lead_cost   // the lead cost is a team-head figure (same rule as the call log) and the company can hide it in Leads Settings

  // start from what the lead already has
  useEffect(() => {
    if (!open || !lead) return
    setListingId(lead.listing_id ? String(lead.listing_id) : ''); setSale(lead.sale_value != null ? String(lead.sale_value) : ''); setCost(lead.cost != null ? String(lead.cost) : '')
    setPaidNow(false); setPf({ amount: '', paid_on: ymd(new Date()), method: 'UPI', reference: '' }); setPay('full'); setCount('3'); setEvery('month'); setFirst(ymd(new Date())); setNote(''); setAdmissionDate(ymd(new Date()))
    installmentApi.forLead(lead.id).then((r) => setHasPlan(!!r.data?.plan)).catch(() => setHasPlan(false))
  }, [open, lead?.id])  // eslint-disable-line react-hooks/exhaustive-deps

  const item = listings.find((l) => String(l.id) === listingId)
  const dealVisible = rules.show_deal_value || !item?.price   // hidden: the listed price is the deal value — unless the product has none, then it must be asked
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
  useEffect(() => { if (rules.show_purchase_amount && pay === 'installments') setPaidNow(+pf.amount > 0) }, [pf.amount, pay, rules.show_purchase_amount])   // a purchase amount IS the first payment
  const firstAmt = +rows[0]?.amount || 0
  const payAmt = pf.amount === '' ? firstAmt : +pf.amount
  const paidOk = !paidNow || (payAmt > 0 && payAmt <= firstAmt + 0.009 && !!pf.paid_on && !!pf.method)
  const itemOk = !rules.require_item_on_enroll || !!listingId
  const payFull = pay === 'full' && +pf.amount > 0   // a one-time purchase with money received now
  const fullPaidOk = pay !== 'full' || pf.amount === '' || (total > 0 && +pf.amount <= total + 0.009 && !!pf.paid_on && !!pf.method)
  const planOk = itemOk && (pay === 'full' ? fullPaidOk : (total > 0 && rows.length > 0 && Math.abs(sum - total) <= 0.009 && rows.every((r) => r.due_date) && paidOk))

  const save = async () => {
    if (!lead) return
    setSaving(true)
    try {
      await leadApi.update(lead.id, { listing_id: listingId ? Number(listingId) : null, ...(sale !== '' ? { sale_value: Number(sale) } : {}) })
      let firstInst: any = null
      if (canCost && cost !== '') await leadActivityApi.setCost(lead.id, Number(cost))
      if (pay === 'installments' || payFull) {
        // a one-time purchase that is paid now is kept as one payment, so its method / date / reference are on record
        const planRows = pay === 'full' ? [{ due_date: pf.paid_on, amount: String(total) }] : rows
        const made = await installmentApi.createPlan(lead.id, { total_amount: total, installments: planRows.map((r, i) => ({ due_date: i === 0 && paidNow && pf.paid_on && payAmt >= firstAmt - 0.009 ? pf.paid_on : r.due_date, amount: +r.amount }))  /* an instalment paid in full today is due today, not on its old schedule date */, note: note.trim().slice(0, 255) || undefined })
        firstInst = (made.data?.installments ?? [])[0]
      }
      if (moveToStage && lead.stage !== 'enrolled') await leadApi.update(lead.id, { stage: 'enrolled', reason: note.trim() || undefined, admission_date: admissionDate || undefined })
      // recorded after the stage change, so the sale credit lands on an enrolled lead
      if ((paidNow || payFull) && firstInst) {
        try { await installmentApi.pay(firstInst.id, { amount: payAmt, late_fee_amount: 0, paid_on: pf.paid_on, method: pf.method, reference: pf.reference.trim() || undefined }) }
        catch (e) { toast.error(`Plan saved, but the first payment was not recorded: ${getError(e)} — record it from the Installments tab.`) }
      }
      if (note.trim()) await leadApi.addNote(lead.id, `Sale: ${note.trim()}`)
      toast.success(pay === 'installments' ? `Saved — ${rows.length} installment${rows.length === 1 ? '' : 's'} set up${paidNow ? ', first marked paid' : ''}.` : 'Conversion details saved.')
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

        <label className="block"><span className="label">Product / service{rules.require_item_on_enroll && <span className="text-red-500"> *</span>}</span>
          <select className="select w-full mt-1" value={listingId} onChange={(e) => pickItem(e.target.value)} data-testid="conv-item">
            <option value="">— Select the product / service they bought —</option>
            {listings.map((it) => <option key={it.id} value={it.id}>{it.title}{it.price ? ` (${fmt.currency(Number(it.price))})` : ''}</option>)}
          </select>
          {!itemOk && <span className="text-xs text-red-600">Choose the product / service to enroll this lead.</span>}
        </label>

        {moveToStage && lead?.stage !== 'enrolled' && (
          <label className="block"><span className="label">Admission date</span>
            <input type="date" className="input w-full mt-1" value={admissionDate} max={ymd(new Date())} onChange={(e) => setAdmissionDate(e.target.value)} /></label>
        )}
        <div className="grid grid-cols-2 gap-3">
          {dealVisible && <label className="block"><span className="label">Deal value (₹) <span className="font-normal text-gray-400">— product / service cost</span></span>
            <input type="number" min={0} className="input w-full mt-1" placeholder="Total amount for this sale" value={sale} onChange={(e) => setSale(e.target.value)} />
            {item?.price ? (
              <span className="mt-1 block text-xs text-gray-400">
                Original price {fmt.currency(Number(item.price))}
                {sale !== '' && Number(sale) < Number(item.price) && <span className="text-amber-600"> · discount {fmt.currency(Number(item.price) - Number(sale))} ({Math.round((1 - Number(sale) / Number(item.price)) * 100)}%)</span>}
                {sale !== '' && Number(sale) > Number(item.price) && <span className="text-sky-600"> · {fmt.currency(Number(sale) - Number(item.price))} above the listed price</span>}
              </span>
            ) : null}</label>}
          {canCost && (
            <label className="block"><span className="label">Lead cost (₹)</span>
              <input type="number" min={0} className="input w-full mt-1" placeholder="What this lead cost to get — ad spend etc. (optional)" value={cost} onChange={(e) => setCost(e.target.value)} />
              <span className="mt-1 block text-xs text-gray-400">Not the price — what the company spent to get this lead.</span></label>
          )}
        </div>

        <div>
          <span className="label">Payment type</span>
          <div className="mt-1 flex gap-4">
            <label className="flex items-center gap-1.5"><input type="radio" checked={pay === 'full'} onChange={() => setPay('full')} /> One-time</label>
            {hasInstallments && <label className="flex items-center gap-1.5"><input type="radio" checked={pay === 'installments'} onChange={() => setPay('installments')} /> Installments</label>}
          </div>
          {pay === 'full' && rules.show_purchase_amount && <p className="mt-1.5 text-xs text-gray-500">Purchase amount: <b>{fmt.currency(total)}</b> — a one-time purchase pays the whole deal value.</p>}
        </div>

        {pay === 'full' && (
          <div className="rounded-lg border border-gray-200 p-3 space-y-3" data-testid="conv-full-payment">
            <div className="grid grid-cols-2 gap-3">
              <label className="block"><span className="label">Amount received now (₹)</span>
                <input type="number" min={0} step="0.01" className="input w-full mt-1" placeholder="Leave empty if nothing is paid yet" value={pf.amount} onChange={(e) => setPf({ ...pf, amount: e.target.value })} />
                {payFull && total <= 0 && <span className="text-xs text-red-600">Enter the deal value above first.</span>}
                {payFull && total > 0 && +pf.amount > total + 0.009 && <span className="text-xs text-red-600">More than the deal value ({fmt.currency(total)})</span>}
                {payFull && total > 0 && +pf.amount < total - 0.009 && <span className="text-xs text-gray-500">Part payment — {fmt.currency(total - +pf.amount)} stays due.</span>}</label>
              {payFull && <>
                <label className="block"><span className="label">Paid on</span>
                  <input type="date" className="input w-full mt-1" value={pf.paid_on} max={ymd(new Date())} onChange={(e) => setPf({ ...pf, paid_on: e.target.value })} /></label>
                <label className="block"><span className="label">Payment method</span>
                  <select className="select w-full mt-1" value={pf.method} onChange={(e) => setPf({ ...pf, method: e.target.value })}>
                    {['UPI', 'Cash', 'Card', 'Bank transfer', 'Cheque', 'Other'].map((m) => <option key={m}>{m}</option>)}
                  </select></label>
                <label className="block"><span className="label">Reference no.</span>
                  <input className="input w-full mt-1" placeholder="Transaction id / receipt no." maxLength={100} value={pf.reference} onChange={(e) => setPf({ ...pf, reference: e.target.value })} /></label>
              </>}
            </div>
          </div>
        )}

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
            {rules.show_purchase_amount ? (
              <div>
                <label className="block"><span className="label">Purchase amount (₹) <span className="font-normal text-gray-400">— the first payment, paid now</span></span>
                  <input type="number" min={0} step="0.01" className="input w-full mt-1" placeholder={`Paid now — e.g. ${firstAmt}`} value={pf.amount} onChange={(e) => setPf({ ...pf, amount: e.target.value })} data-testid="conv-purchase" /></label>
                <div className="mt-1 flex items-center gap-3 text-xs text-gray-500">
                  <span>{!paidNow ? 'Leave empty if nothing has been paid yet.' : payAmt > firstAmt + 0.009 ? <span className="text-red-600">More than installment #1 ({fmt.currency(firstAmt)})</span> : payAmt < firstAmt - 0.009 ? `Part payment — ${fmt.currency(firstAmt - payAmt)} of installment #1 stays due.` : 'Installment #1 is marked paid.'}</span>
                  {firstAmt > 0 && <button type="button" className="text-brand-600 hover:underline" onClick={() => setPf({ ...pf, amount: String(firstAmt) })}>Use installment #1 ({fmt.currency(firstAmt)})</button>}
                  {pf.amount !== '' && <button type="button" className="text-gray-500 hover:underline" onClick={() => setPf({ ...pf, amount: '' })}>Clear</button>}
                </div>
              </div>
            ) : (
              <label className="flex items-center gap-2 font-medium text-gray-700">
                <input type="checkbox" checked={paidNow} onChange={(e) => setPaidNow(e.target.checked)} /> First installment is already paid — mark it as paid
              </label>
            )}
            {paidNow && (
              <div className="grid grid-cols-2 gap-3 rounded-md bg-green-50 border border-green-200 p-3" data-testid="conv-first-paid">
                {!rules.show_purchase_amount && <label className="block"><span className="label">Amount paid (₹)</span>
                  <input type="number" min={0} step="0.01" className="input w-full mt-1" placeholder={String(firstAmt)} value={pf.amount} onChange={(e) => setPf({ ...pf, amount: e.target.value })} />
                  {payAmt > firstAmt + 0.009 && <span className="text-xs text-red-600">More than installment #1 ({fmt.currency(firstAmt)})</span>}
                  {payAmt > 0 && payAmt < firstAmt - 0.009 && <span className="text-xs text-gray-500">Part payment — {fmt.currency(firstAmt - payAmt)} stays due.</span>}</label>}
                <label className="block"><span className="label">Paid on</span>
                  <input type="date" className="input w-full mt-1" value={pf.paid_on} max={ymd(new Date())} onChange={(e) => setPf({ ...pf, paid_on: e.target.value })} /></label>
                <label className="block"><span className="label">Method</span>
                  <select className="select w-full mt-1" value={pf.method} onChange={(e) => setPf({ ...pf, method: e.target.value })}>
                    {['UPI', 'Cash', 'Card', 'Bank transfer', 'Cheque', 'Other'].map((m) => <option key={m}>{m}</option>)}
                  </select></label>
                <label className="block"><span className="label">Reference no.</span>
                  <input className="input w-full mt-1" placeholder="Transaction id / receipt no." maxLength={100} value={pf.reference} onChange={(e) => setPf({ ...pf, reference: e.target.value })} /></label>
              </div>
            )}
          </div>
        )}

        <label className="block"><span className="label">Description / note</span>
          <textarea className="textarea w-full mt-1" rows={2} placeholder="Anything worth remembering about this sale — discount given, payment promise, batch…" value={note} onChange={(e) => setNote(e.target.value)} /></label>
      </div>
    </Modal>
  )
}
