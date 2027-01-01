// Superadmin: buy add-ons for a company and take payment — online (Razorpay checkout) or manual (cash / bank / UPI).
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { planApi } from '@/api'
import { Button, Modal } from '@/components/ui'
import { getError } from '@/utils'
import { loadRazorpay } from '../plan-purchase/razorpay'

const CYCLES = [{ key: 'monthly', label: 'Monthly' }, { key: 'yearly', label: 'Yearly' }] as const
const METHODS = [
  { key: 'cash', label: 'Cash' }, { key: 'bank_transfer', label: 'Bank transfer' }, { key: 'upi', label: 'UPI' },
  { key: 'cheque', label: 'Cheque' }, { key: 'other', label: 'Other' },
]
const inr = (n: number | string | null | undefined) => `₹${Number(n ?? 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`

export default function CompanyAddonPurchaseModal({ company, onClose, onDone }: {
  company: { id: number; name: string } | null
  onClose: () => void
  onDone: () => void
}) {
  const [addons, setAddons] = useState<any[]>([])
  const [picked, setPicked] = useState<number[]>([])
  const [cycle, setCycle] = useState<'monthly' | 'yearly'>('monthly')
  const [coupon, setCoupon] = useState('')
  const [mode, setMode] = useState<'online' | 'manual'>('online')
  const [method, setMethod] = useState('bank_transfer')
  const [reference, setReference] = useState('')
  const [note, setNote] = useState('')
  const [quote, setQuote] = useState<any>(null)
  const [quoting, setQuoting] = useState(false)
  const [busy, setBusy] = useState(false)

  // reset whenever a different company is opened
  useEffect(() => {
    if (!company) return
    setPicked([]); setCycle('monthly'); setCoupon(''); setMode('online'); setMethod('bank_transfer'); setReference(''); setNote(''); setQuote(null)
    planApi.saAddons().then(r => setAddons((r.data.addons ?? []).filter((a: any) => !a.deleted_at && a.is_active))).catch(() => {})
  }, [company?.id])

  const fetchQuote = async (code = coupon) => {
    if (!company || !picked.length) { setQuote(null); return }
    setQuoting(true)
    try {
      const { data } = await planApi.saAddonQuote(company.id, { addon_ids: picked, billing_cycle: cycle, coupon_code: code || undefined })
      setQuote(data)
    } catch (e) { setQuote(null); toast.error(getError(e)) } finally { setQuoting(false) }
  }
  // price refreshes when the selection or cycle changes
  useEffect(() => { fetchQuote() }, [picked, cycle])

  const toggle = (id: number) => setPicked(p => p.includes(id) ? p.filter(x => x !== id) : [...p, id])
  const finish = (msg: string) => { toast.success(msg); onDone(); onClose() }
  const body = () => ({ addon_ids: picked, billing_cycle: cycle, coupon_code: coupon || undefined })

  const payOnline = async () => {
    if (!company || !picked.length) return
    setBusy(true)
    try {
      const { data } = await planApi.saAddonOrder(company.id, body())
      if (data.free) { finish(data.message || 'Add-ons activated'); return }
      await loadRazorpay()
      const rzp = new window.Razorpay({
        key: data.razorpay_key, amount: data.amount, currency: data.currency || 'INR', order_id: data.order_id,
        name: 'Teamzo By Univexa Technologies', description: `${company.name} — ${picked.length} add-on${picked.length > 1 ? 's' : ''}`,
        theme: { color: '#1D9E75' },
        handler: async (resp: any) => {
          try {
            const res = await planApi.saAddonVerify(company.id, {
              razorpay_order_id: resp.razorpay_order_id, razorpay_payment_id: resp.razorpay_payment_id, razorpay_signature: resp.razorpay_signature,
            })
            finish(res.data.message || 'Add-ons activated')
          } catch (e) { toast.error(getError(e)); setBusy(false) }
        },
        modal: { ondismiss: () => setBusy(false) },
      })
      rzp.open()
    } catch (e) { toast.error(getError(e)); setBusy(false) }
  }

  const payManual = async () => {
    if (!company || !picked.length) return
    setBusy(true)
    try {
      const res = await planApi.saAddonManual(company.id, { ...body(), method, reference: reference || undefined, note: note || undefined })
      finish(res.data.message || 'Add-ons activated')
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const canSubmit = !!picked.length && !!quote && !quoting && !busy
  const priceOf = (a: any) => a.billing_cycle === 'one_time' ? `${inr(a.price)} one time` : cycle === 'yearly' ? `${inr(a.price_yearly ?? a.price * 12)}/yr` : `${inr(a.price)}/mo`

  return (
    <Modal open={!!company} onClose={onClose} title={`Buy add-on — ${company?.name ?? ''}`} size="md"
      footer={<>
        <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
        <Button loading={busy} disabled={!canSubmit} onClick={mode === 'online' ? payOnline : payManual}>
          {mode === 'online' ? (quote?.final === 0 ? 'Activate add-ons' : `Pay ${quote ? inr(quote.final) : ''} online`) : 'Record payment & activate'}
        </Button>
      </>}>
      <div className="space-y-4">
        <div>
          <p className="mb-1 text-xs font-medium text-gray-600">Add-ons</p>
          <div className="max-h-56 space-y-1.5 overflow-y-auto">
            {addons.length === 0 && <p className="text-sm text-gray-400">No add-ons available.</p>}
            {addons.map(a => (
              <button key={a.id} type="button" onClick={() => toggle(a.id)}
                className={`flex w-full items-center justify-between gap-2 rounded-lg border px-3 py-2 text-left text-sm ${picked.includes(a.id) ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>
                <span>{picked.includes(a.id) ? '☑' : '☐'} {a.name}</span>
                <span className="text-xs text-gray-500">{priceOf(a)}</span>
              </button>))}
          </div>
        </div>

        <div>
          <p className="mb-1 text-xs font-medium text-gray-600">Billing</p>
          <div className="grid grid-cols-2 gap-2">
            {CYCLES.map(c => (
              <button key={c.key} type="button" onClick={() => setCycle(c.key)}
                className={`rounded-lg border px-2 py-1.5 text-xs ${cycle === c.key ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{c.label}</button>))}
          </div>
        </div>

        <div>
          <p className="mb-1 text-xs font-medium text-gray-600">Coupon <span className="text-gray-400">(optional)</span></p>
          <div className="flex gap-2">
            <input className="input flex-1 uppercase" value={coupon} placeholder="CODE" onChange={e => setCoupon(e.target.value.toUpperCase())} />
            <Button size="sm" variant="secondary" disabled={!picked.length || quoting} onClick={() => fetchQuote()}>Apply</Button>
          </div>
        </div>

        {quote && (
          <div className="rounded-xl bg-gray-50 p-3 text-sm">
            {quote.lines.map((l: any) => <div key={l.addon_id} className="flex justify-between text-gray-600"><span>{l.name}</span><span>{inr(l.price)}</span></div>)}
            <div className="mt-2 flex justify-between border-t border-gray-200 pt-1 text-gray-600"><span>Price</span><span>{inr(quote.subtotal)}</span></div>
            {quote.discount > 0 && <div className="flex justify-between text-green-700"><span>Coupon {quote.coupon?.code}</span><span>− {inr(quote.discount)}</span></div>}
            <div className="mt-1 flex justify-between border-t border-gray-200 pt-1 font-semibold text-gray-900"><span>Total</span><span>{inr(quote.final)}</span></div>
          </div>)}

        <div>
          <p className="mb-1 text-xs font-medium text-gray-600">Payment</p>
          <div className="grid grid-cols-2 gap-2">
            {([['online', '💳 Online (Razorpay)'], ['manual', '🏦 Manual (cash / bank / UPI)']] as const).map(([k, l]) => (
              <button key={k} type="button" onClick={() => setMode(k)}
                className={`rounded-lg border px-3 py-2 text-sm ${mode === k ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{l}</button>))}
          </div>
        </div>

        {mode === 'online'
          ? <p className="text-[11px] text-gray-400">The Razorpay payment window opens here; the add-ons switch on as soon as the payment is confirmed.</p>
          : (
            <div className="space-y-3">
              <label className="block text-xs font-medium text-gray-600">Method
                <select className="select mt-1 block w-full" value={method} onChange={e => setMethod(e.target.value)}>
                  {METHODS.map(m => <option key={m.key} value={m.key}>{m.label}</option>)}</select></label>
              <label className="block text-xs font-medium text-gray-600">Reference <span className="text-gray-400">(UTR / receipt no., optional)</span>
                <input className="input mt-1 block w-full" value={reference} onChange={e => setReference(e.target.value)} /></label>
              <label className="block text-xs font-medium text-gray-600">Note <span className="text-gray-400">(optional)</span>
                <input className="input mt-1 block w-full" value={note} onChange={e => setNote(e.target.value)} /></label>
              <p className="text-[11px] text-gray-400">Confirm you have received the money — the add-ons are activated immediately and counted in revenue as a manual payment.</p>
            </div>)}
      </div>
    </Modal>
  )
}
