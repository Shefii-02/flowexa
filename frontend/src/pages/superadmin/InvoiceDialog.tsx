// Superadmin: view one paid order's bill (plan, limits, features, validities, add-ons, GST) and download it as a PDF.
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { superadminApi } from '@/api'
import { Button, Drawer, Spinner } from '@/components/ui'
import { getError } from '@/utils'

const inr = (n: number | string | null | undefined) => `₹${Number(n ?? 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`
const unl = (v: number | null | undefined) => v === null || v === undefined ? 'Unlimited' : Number(v).toLocaleString('en-IN')

export default function InvoiceDialog({ companyId, orderId, onClose, onBillingChanged }: {
  companyId: number
  orderId: number | null
  onClose: () => void
  onBillingChanged?: () => void
}) {
  const [v, setV] = useState<any>(null)
  const [withGst, setWithGst] = useState(true)
  const [rate, setRate] = useState('18')
  const [seller, setSeller] = useState<any>(null)
  const [showSeller, setShowSeller] = useState(false)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    if (!orderId) return
    superadminApi.invoiceSettings().then(r => { setSeller(r.data.seller); setRate(String(r.data.gst_percent ?? 18)) }).catch(() => {})
  }, [orderId])

  // the on-screen figures follow the GST choice, exactly like the PDF
  useEffect(() => {
    if (!orderId) { setV(null); return }
    const t = setTimeout(() => {
      superadminApi.invoiceDetails(companyId, orderId, { gst: withGst ? 1 : 0, rate: +rate || 18 }).then(r => setV(r.data)).catch(e => { toast.error(getError(e)); onClose() })
    }, 250)
    return () => clearTimeout(t)
  }, [orderId, companyId, withGst, rate])   // eslint-disable-line react-hooks/exhaustive-deps

  const saveSeller = async () => {
    setBusy(true)
    try { const r = await superadminApi.saveInvoiceSettings(seller); setSeller(r.data.seller); toast.success('Our company details saved'); setShowSeller(false); onBillingChanged?.() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const download = async () => {
    if (!orderId) return
    setBusy(true)
    try {
      const r = await superadminApi.invoicePdf(companyId, orderId, { gst: withGst ? 1 : 0, rate: +rate || 18 })
      const url = URL.createObjectURL(r.data as Blob)
      const a = document.createElement('a'); a.href = url; a.download = `${v?.number ?? `invoice-${orderId}`}.pdf`; a.click()
      setTimeout(() => URL.revokeObjectURL(url), 5000)
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const party = (p: any) => [p.address, p.state].filter(Boolean).join(', ')

  return (
    <Drawer open={!!orderId} onClose={onClose} size="lg" title={v ? `Bill ${v.number}` : 'Bill'}
      footer={<><Button variant="secondary" onClick={onClose} disabled={busy}>Close</Button><Button loading={busy} disabled={!v} onClick={download}>⬇ Download PDF</Button></>}>
      {!v ? <div className="flex justify-center p-8"><Spinner /></div> : (
        <div className="space-y-5 text-sm">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div><p className="text-lg font-semibold text-gray-900">{v.gst > 0 ? 'Tax invoice' : 'Invoice'}</p>
              <p className="text-xs text-gray-500">{new Date(v.date).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' })}</p></div>
            <p className="text-right text-xs text-gray-500 capitalize">{v.payment.gateway}{v.payment.method ? ` / ${String(v.payment.method).replace('_', ' ')}` : ''}<span className="block normal-case">{v.payment.reference}</span></p>
          </div>

          <div className="grid gap-3 sm:grid-cols-2">
            {([['From', v.seller], ['Bill to', v.buyer]] as const).map(([h, p]) => (
              <div key={h} className="rounded-xl border border-gray-200 p-3">
                <p className="text-[11px] uppercase tracking-wide text-gray-400">{h}</p>
                <p className="font-medium text-gray-900">{p.name}</p>
                {party(p) && <p className="text-xs text-gray-600">{party(p)}</p>}
                <p className="text-xs text-gray-600">GSTIN: {p.gstin || <span className="text-amber-600">not set</span>}{p.pan ? ` · PAN ${p.pan}` : ''}</p>
                <p className="text-xs text-gray-500">{[p.phone, p.email, p.website].filter(Boolean).join(' · ') || '—'}</p>
              </div>))}
          </div>

          <div>
            <p className="mb-1 font-semibold text-gray-800">Items</p>
            <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200">
              {v.lines.map((l: any, i: number) => (
                <li key={i} className="flex items-start justify-between gap-2 px-3 py-2"><span>{l.desc}<span className="block text-[11px] text-gray-400">{l.period}</span></span><span className="font-medium">{inr(l.amount)}</span></li>))}
            </ul>
            <div className="mt-2 ml-auto w-full max-w-xs space-y-0.5 text-xs text-gray-600">
              {v.discount > 0 && <><div className="flex justify-between"><span>Price (before coupon)</span><span>{inr(v.subtotal)}</span></div>
                <div className="flex justify-between text-green-700"><span>Coupon applied{v.payment.coupon_code ? `: ${v.payment.coupon_code}` : ''}</span><span>− {inr(v.discount)}</span></div></>}
              {v.gst > 0 && <><div className="flex justify-between"><span>Taxable value</span><span>{inr(v.taxable)}</span></div>
                <div className="flex justify-between"><span>CGST {v.gst / 2}% + SGST {v.gst / 2}%</span><span>{inr(v.taxAmount)}</span></div></>}
              <div className="flex justify-between border-t border-gray-200 pt-1 text-sm font-semibold text-gray-900"><span>Total paid{v.gst > 0 ? ' (incl. GST)' : ''}</span><span>{inr(v.total)}</span></div>
            </div>
          </div>

          {v.plan && (
            <div>
              <p className="mb-1 font-semibold text-gray-800">Plan — {v.plan.name} <span className="text-xs font-normal text-gray-400">(valid {v.plan.valid_to})</span></p>
              <p className="mb-2 text-xs text-gray-500">Messages included: {unl(v.plan.messages)}</p>
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="rounded-xl border border-gray-200 p-3">
                  <p className="mb-1 text-[11px] uppercase tracking-wide text-gray-400">Limits</p>
                  {v.plan.limits.map((l: any) => <div key={l.label} className="flex justify-between text-xs"><span className="text-gray-600">{l.label}{l.monthly ? ' (per month)' : ''}</span><span className="font-medium">{unl(l.value)}</span></div>)}
                </div>
                <div className="space-y-3">
                  <div className="rounded-xl border border-gray-200 p-3">
                    <p className="mb-1 text-[11px] uppercase tracking-wide text-gray-400">Included features &amp; validity</p>
                    {v.plan.features.map((f: any) => <div key={f.label} className="flex justify-between text-xs"><span className="text-gray-600">{f.label}</span><span>{f.valid}</span></div>)}
                  </div>
                  {v.plan.complimentary.length > 0 && <div className="rounded-xl border border-amber-200 bg-amber-50/40 p-3">
                    <p className="mb-1 text-[11px] uppercase tracking-wide text-gray-400">Complimentary (free)</p>
                    {v.plan.complimentary.map((f: any) => <div key={f.label} className="flex justify-between text-xs"><span className="text-gray-600">{f.label}</span><span>{f.valid}</span></div>)}
                  </div>}
                </div>
              </div>
            </div>)}

          {v.addons.length > 0 && (
            <div>
              <p className="mb-1 font-semibold text-gray-800">Add-ons</p>
              <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200">
                {v.addons.map((a: any, i: number) => <li key={i} className="flex justify-between px-3 py-2 text-xs"><span>{a.name} <span className="text-gray-400">· {a.type}</span></span><span>{a.period}</span></li>)}
              </ul>
            </div>)}

          <div className="space-y-3 rounded-xl bg-gray-50 p-3">
            <label className="flex items-start gap-2 text-sm text-gray-800">
              <input type="checkbox" className="mt-1" checked={withGst} onChange={e => setWithGst(e.target.checked)} />
              <span>Include GST <span className="block text-xs text-gray-500">The amount paid already includes GST; this prints the tax split. Untick for a bill with no GST.</span></span></label>
            {withGst && <label className="block text-xs font-medium text-gray-600">GST rate (%)
              <input type="number" min={0} max={40} className="input mt-1 block w-24" value={rate} onChange={e => setRate(e.target.value)} /></label>}
            <div>
              <div className="flex items-center justify-between"><p className="text-xs font-medium text-gray-700">Our company details on the bill</p>
                <button type="button" className="text-xs text-brand-600 hover:underline" onClick={() => setShowSeller(x => !x)}>{showSeller ? 'Hide' : 'Edit'}</button></div>
              {seller && showSeller && (
                <div className="mt-2 space-y-2">
                  {([['name', 'Name'], ['gstin', 'GSTIN'], ['pan', 'PAN'], ['phone', 'Phone'], ['email', 'Email'], ['website', 'Website'], ['state', 'State'], ['address', 'Address']] as const).map(([k, l]) => (
                    <label key={k} className="block text-xs font-medium text-gray-600">{l}
                      <input className={`input mt-1 block w-full ${k === 'gstin' || k === 'pan' ? 'uppercase' : ''}`} value={seller[k] ?? ''} onChange={e => setSeller({ ...seller, [k]: e.target.value })} /></label>))}
                  <Button size="sm" loading={busy} onClick={() => saveSeller().then(() => setWithGst(g => g))}>Save our details</Button>
                </div>)}
            </div>
          </div>
        </div>)}
    </Drawer>
  )
}
