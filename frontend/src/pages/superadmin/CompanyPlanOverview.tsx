// Company detail → "Plan & features": what this company's plan (and add-ons) give it, what it has used, what it paid,
// and a way to move it to another plan.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { superadminApi, planApi } from '@/api'
import { Badge, Button, Drawer, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import CompanyPlanUpgradeModal from './CompanyPlanUpgradeModal'
import CompanyAddonPurchaseModal from './CompanyAddonPurchaseModal'

type Mod = { key: string; label: string; icon: string; group: string; enabled: boolean; source: 'plan' | 'addon' | 'complimentary' | null; complimentary_until?: string | null; disabled?: boolean }
type Use = { key: string; label: string; kind: string; used: number; limit: number | null; plan_limit: number | null; addon_extra: number; percent: number | null; exceeded: boolean }

function Switch({ on, onChange }: { on: boolean; onChange: (v: boolean) => void }) {
  return (
    <button type="button" role="switch" aria-checked={on} onClick={() => onChange(!on)}
      className={`relative h-5 w-9 shrink-0 rounded-full transition-colors ${on ? 'bg-brand-600' : 'bg-gray-300'}`}>
      <span className={`absolute top-0.5 h-4 w-4 rounded-full bg-white shadow transition-all ${on ? 'left-[18px]' : 'left-0.5'}`} />
    </button>
  )
}

const money = (n: number | string | null | undefined) => `₹${fmt.number(Math.round(Number(n ?? 0)))}`

export default function CompanyPlanOverview({ companyId, onChanged }: { companyId: number; onChanged: () => void }) {
  const [d, setD] = useState<any>(null)
  const [plans, setPlans] = useState<any[]>([])
  const [pick, setPick] = useState('')
  const [expires, setExpires] = useState('')
  const [busy, setBusy] = useState(false)
  const [upgrading, setUpgrading] = useState(false)
  const [buyingAddon, setBuyingAddon] = useState(false)
  const [invoiceFor, setInvoiceFor] = useState<number | null>(null)
  const [withGst, setWithGst] = useState(true)
  const [gstRate, setGstRate] = useState('18')
  const [seller, setSeller] = useState<any>(null)
  const [showSeller, setShowSeller] = useState(false)
  const [editBilling, setEditBilling] = useState(false)
  const [bill, setBill] = useState<any>({})
  // which validity is being extended: 'plan' or a complimentary module key
  const [ext, setExt] = useState<string | null>(null)
  const [extDays, setExtDays] = useState('1')
  const [extUnit, setExtUnit] = useState<'months' | 'days'>('months')
  const [extNote, setExtNote] = useState('')
  const [extAction, setExtAction] = useState<'extend' | 'reduce'>('extend')

  const load = useCallback(() => {
    superadminApi.planOverview(companyId).then(r => setD(r.data)).catch(e => toast.error(getError(e)))
  }, [companyId])
  useEffect(() => { load(); planApi.saPlans().then(r => setPlans((r.data.plans ?? []).filter((p: any) => !p.deleted_at))).catch(() => {}) }, [load])

  const assign = async () => {
    if (!pick) return
    setBusy(true)
    try {
      await planApi.saAssignCustom({ company_id: companyId, plan_id: +pick, expires_at: expires || null, notes: 'Assigned by superadmin' })
      toast.success('Plan assigned'); setPick(''); setExpires(''); load(); onChanged()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const toggle = async (module: string, enabled: boolean) => {
    try { await superadminApi.toggleModule(companyId, module, enabled); toast.success(enabled ? 'Feature turned on' : 'Feature turned off'); load(); onChanged() }
    catch (e) { toast.error(getError(e)) }
  }

  const extend = async () => {
    if (!ext || !+extDays) return
    setBusy(true)
    try {
      const body = { [extUnit]: +extDays, note: extNote || undefined, action: extAction }
      if (ext === 'plan') await superadminApi.extendPlan(companyId, body); else await superadminApi.extendComplimentary(companyId, { module: ext, ...body })
      toast.success(extAction === 'reduce' ? 'Validity reduced' : 'Validity extended'); setExt(null); setExtAction('extend'); setExtNote(''); setExtDays('1'); setExtUnit('months'); load(); onChanged()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const openInvoice = (orderId: number) => {
    setInvoiceFor(orderId)
    if (!seller) superadminApi.invoiceSettings().then(r => { setSeller(r.data.seller); setGstRate(String(r.data.gst_percent ?? 18)) }).catch(() => {})
  }
  const saveSeller = async () => {
    setBusy(true)
    try { const r = await superadminApi.saveInvoiceSettings(seller); setSeller(r.data.seller); toast.success('Our company details saved'); setShowSeller(false) }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const downloadInvoice = async () => {
    if (!invoiceFor) return
    setBusy(true)
    try {
      const r = await superadminApi.invoicePdf(companyId, invoiceFor, { gst: withGst ? 1 : 0, rate: +gstRate || 18 })
      const url = URL.createObjectURL(r.data as Blob)
      const a = document.createElement('a'); a.href = url; a.download = `invoice-${invoiceFor}.pdf`; a.click()
      setTimeout(() => URL.revokeObjectURL(url), 5000)
      setInvoiceFor(null)
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const saveBilling = async () => {
    setBusy(true)
    try { await superadminApi.saveBillingDetails(companyId, bill); toast.success('Billing details saved'); setEditBilling(false); load() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!d) return <div className="card p-6 flex justify-center"><Spinner /></div>
  const mods: Mod[] = d.modules
  const usage: Use[] = d.usage
  const sub = d.subscription
  const left = sub.plan_expires_at ? Math.ceil((new Date(sub.plan_expires_at).getTime() - Date.now()) / 86400000) : null

  return (
    <div className="card">
      <div className="card-header flex flex-wrap items-center justify-between gap-2">
        <h3 className="card-title">Plan &amp; features</h3>
        <Button size="sm" onClick={() => setUpgrading(true)}>🚀 Upgrade plan</Button>
        {d.plan && <span className="flex gap-1">
          {d.plan.archived && <Badge variant="red">Archived plan</Badge>}
          {d.plan.removed && <Badge variant="red">Removed plan</Badge>}
          {d.plan.is_public === false && !d.plan.archived && <Badge variant="purple">Private plan</Badge>}
        </span>}
      </div>
      <div className="card-body space-y-6">
        {/* subscription */}
        <div className="grid grid-cols-2 gap-4 md:grid-cols-4">
          <div><p className="stat-label">Plan</p><p className="font-medium text-gray-900">{d.plan?.name ?? 'No plan'}</p><p className="text-xs text-gray-400">{d.plan ? `${money(d.plan.price)}/mo` : ''}</p></div>
          <div><p className="stat-label">Status</p><p className="font-medium capitalize text-gray-900">{sub.status}</p>
            <p className="text-xs text-gray-400">{sub.duration_type ? `${sub.duration_type.replace('month', ' month')} · paid ${money(sub.amount_paid)}` : ''}</p></div>
          <div><p className="stat-label">{sub.status === 'trial' ? 'Trial ends' : 'Plan expires'}</p>
            <p className="font-medium text-gray-900">{(sub.status === 'trial' ? sub.trial_ends_at : sub.plan_expires_at) ? fmt.date(sub.status === 'trial' ? sub.trial_ends_at : sub.plan_expires_at) : 'No expiry'}</p>
            {left !== null && sub.status !== 'trial' && <p className={`text-xs ${left < 0 ? 'text-red-600' : left <= 7 ? 'text-amber-600' : 'text-gray-400'}`}>{left < 0 ? `expired ${-left} d ago` : `${left} days left`}</p>}
            {sub.status !== 'trial' && <button type="button" className="text-xs text-brand-600 hover:underline" onClick={() => { setExtAction('extend'); setExt('plan') }}>± Extend / reduce validity</button>}
            {(d.extensions ?? []).some((x: any) => x.kind === 'plan') && <p className="text-[11px] font-medium text-purple-600">⏱ Adjusted by staff ({(() => { const n = (d.extensions as any[]).filter(x => x.kind === 'plan').reduce((t, x) => t + x.days, 0); return `${n >= 0 ? '+' : '−'}${Math.abs(n)}` })()} d)</p>}</div>
          <div><p className="stat-label">Messages included</p><p className="font-medium text-gray-900">{d.plan ? fmt.number(d.plan.messages_limit) : '—'}</p></div>
        </div>

        {/* features: plan + add-on, then complimentary, shown separately */}
        <div>
          <p className="mb-2 text-sm font-semibold text-gray-800">Plan included features <span className="font-normal text-gray-400">({mods.filter(m => m.enabled && m.source !== 'complimentary').length} on · switch to turn off for this company)</span></p>
          <ul className="grid gap-1.5 sm:grid-cols-2">
            {mods.filter(m => m.source === 'plan' || m.source === 'addon' || (m.disabled && m.source !== 'complimentary')).map(m => (
              <li key={m.key} className={`flex items-center justify-between gap-2 rounded-xl border px-3 py-2 text-sm ${m.disabled ? 'border-red-200 bg-red-50' : 'border-gray-200 bg-white'}`}>
                <span className={m.disabled ? 'text-gray-500 line-through' : 'text-gray-800'}>{m.icon} {m.label}
                  {m.source === 'addon' && <span className="ml-1 text-[11px] text-indigo-600">add-on</span>}
                  {m.disabled && <span className="ml-1 text-[11px] font-medium text-red-600 no-underline">turned off</span>}</span>
                <Switch on={!m.disabled} onChange={v => toggle(m.key, v)} />
              </li>))}
          </ul>
          {mods.some(m => !m.enabled && !m.disabled && m.source === null) && (
            <p className="mt-2 text-[11px] text-gray-400">Not in this plan: {mods.filter(m => !m.enabled && !m.disabled && m.source === null).map(m => m.label).join(', ')}</p>)}
        </div>

        <div>
          <p className="mb-2 text-sm font-semibold text-gray-800">Complimentary features <span className="font-normal text-gray-400">(free for a limited time)</span></p>
          {(d.complimentary ?? []).length === 0 ? <p className="text-sm text-gray-400">This plan offers no complimentary features.</p> : (
            <ul className="divide-y divide-gray-100 rounded-xl border border-amber-200 bg-amber-50/40 text-sm">
              {(d.complimentary as any[]).map(c => (
                <li key={c.key} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                  <span className="font-medium text-gray-800">{c.icon} {c.label}
                    <span className={`block text-[11px] font-normal ${c.active ? 'text-gray-500' : 'text-red-600'}`}>
                      {c.expires_at ? (c.active ? `free until ${fmt.date(c.expires_at)}` : `ended ${fmt.date(c.expires_at)}`) : `${c.months} month${c.months > 1 ? 's' : ''} free — starts when first used`}
                      {c.extended_days !== 0 && <span className={`ml-1 font-medium ${c.extended_days > 0 ? 'text-purple-600' : 'text-red-600'}`}>⏱ {c.extended_days > 0 ? `extended +${c.extended_days}` : `reduced ${c.extended_days}`} d</span>}</span></span>
                  <span className="flex items-center gap-2">
                    <Button size="sm" variant="secondary" onClick={() => { setExtAction('extend'); setExt(c.key) }}>± Validity</Button>
                    <Switch on={!c.disabled} onChange={v => toggle(c.key, v)} />
                  </span>
                </li>))}
            </ul>)}
        </div>

        <Drawer open={!!ext} onClose={() => { setExt(null); setExtAction('extend') }} size="sm"
          title={`${extAction === 'reduce' ? 'Reduce' : 'Extend'} ${ext === 'plan' ? 'plan validity' : `“${mods.find(m => m.key === ext)?.label ?? ext}” free period`}`}
          footer={<>
            <Button variant="secondary" onClick={() => { setExt(null); setExtAction('extend') }} disabled={busy}>Cancel</Button>
            <Button loading={busy} disabled={!+extDays} variant={extAction === 'reduce' ? 'danger' : undefined} onClick={extend}>{extAction === 'reduce' ? 'Reduce validity' : 'Extend validity'}</Button>
          </>}>
          <div className="space-y-4">
            <div className="grid grid-cols-2 gap-2">
              {([['extend', '➕ Extend'], ['reduce', '➖ Reduce']] as const).map(([k, l]) => (
                <button key={k} type="button" onClick={() => setExtAction(k)}
                  className={`rounded-lg border px-3 py-2 text-sm ${extAction === k ? (k === 'reduce' ? 'border-red-400 bg-red-50 text-red-700' : 'border-brand-500 bg-brand-50 text-brand-700') : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{l}</button>))}
            </div>
            <div className="rounded-xl bg-gray-50 p-3 text-sm">
              <p className="text-gray-500">{ext === 'plan' ? 'Current expiry' : 'Free until'}</p>
              <p className="font-medium text-gray-900">{(() => {
                const cur = ext === 'plan' ? sub.plan_expires_at : (d.complimentary as any[] | undefined)?.find(c => c.key === ext)?.expires_at
                return cur ? fmt.date(cur) : 'No expiry / not started'
              })()}</p>
            </div>
            <label className="block text-xs font-medium text-gray-600">{extAction === 'reduce' ? 'Reduce by' : 'Extend by'}
              <span className="mt-1 flex gap-1">
                <input type="number" min={1} className="input block w-24" value={extDays} onChange={e => setExtDays(e.target.value)} />
                <select className="select !w-auto" value={extUnit} onChange={e => setExtUnit(e.target.value as 'months' | 'days')}><option value="months">months</option><option value="days">days</option></select>
              </span></label>
            <label className="block text-xs font-medium text-gray-600">Reason <span className="text-gray-400">(optional)</span>
              <input className="input mt-1 block w-full" value={extNote} onChange={e => setExtNote(e.target.value)} placeholder={extAction === 'reduce' ? 'e.g. refund, wrong entry' : 'e.g. payment delayed, goodwill'} /></label>
            {extAction === 'reduce' && <p className="text-[11px] text-red-600">Reducing moves the expiry date earlier. If it lands in the past, the {ext === 'plan' ? 'plan' : 'feature'} expires immediately.</p>}
          </div>
        </Drawer>

        {(d.extensions ?? []).length > 0 && (
          <div>
            <p className="mb-2 text-sm font-semibold text-gray-800">Extension history</p>
            <ul className="divide-y divide-gray-100 text-sm">
              {(d.extensions as any[]).map(x => (
                <li key={x.id} className="py-1.5">
                  <span className="font-medium">{x.kind === 'plan' ? 'Plan validity' : (mods.find(m => m.key === x.module)?.label ?? x.module)}</span> {x.days > 0 ? '+' : '−'}{Math.abs(x.days)} d
                  <span className="text-gray-500"> · {x.old_expires_at ? fmt.date(x.old_expires_at) : 'not started'} → {fmt.date(x.new_expires_at)}</span>
                  <span className="block text-[11px] text-gray-400">by {x.extended_by_name ?? 'staff'} · {fmt.date(x.created_at)}{x.note ? ` · ${x.note}` : ''}</span>
                </li>))}
            </ul>
          </div>)}

        {/* limits */}
        {usage.length > 0 && (
          <div>
            <p className="mb-2 text-sm font-semibold text-gray-800">Limits &amp; usage</p>
            <div className="grid gap-x-8 gap-y-3 sm:grid-cols-2">
              {usage.map(u => (
                <div key={u.key}>
                  <div className="mb-1 flex justify-between text-xs text-gray-500">
                    <span>{u.label}{u.kind === 'monthly' ? ' (this month)' : ''}</span>
                    <span className={u.exceeded ? 'font-medium text-red-600' : ''}>{fmt.number(u.used)} / {u.limit === null ? '∞' : fmt.number(u.limit)}{u.addon_extra ? ` (+${fmt.number(u.addon_extra)} add-on)` : ''}</span>
                  </div>
                  <div className="h-1.5 overflow-hidden rounded-full bg-gray-100">
                    <div className={`h-full rounded-full ${u.exceeded ? 'bg-red-500' : (u.percent ?? 0) > 80 ? 'bg-amber-500' : 'bg-brand-500'}`} style={{ width: `${u.limit === null ? 4 : Math.max(u.used ? 3 : 0, u.percent ?? 0)}%` }} />
                  </div>
                </div>))}
            </div>
          </div>)}

        {/* billing / GST details (printed on invoices) */}
        <div className="rounded-xl border border-gray-200 p-3">
          <div className="flex items-center justify-between gap-2">
            <p className="text-sm font-semibold text-gray-800">Billing &amp; GST details <span className="font-normal text-gray-400">(printed on invoices)</span></p>
            <Button size="sm" variant="secondary" onClick={() => { setBill({ legal_name: '', gstin: '', pan: '', address: '', state: '', phone: '', ...(d.billing ?? {}) }); setEditBilling(true) }}>Edit</Button>
          </div>
          <dl className="mt-2 grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
            {([['Legal name', d.billing?.legal_name], ['GSTIN', d.billing?.gstin], ['PAN', d.billing?.pan], ['Phone', d.billing?.phone], ['State', d.billing?.state], ['Address', d.billing?.address]] as const).map(([k, v]) => (
              <div key={k}><dt className="inline text-gray-500">{k}: </dt><dd className="inline text-gray-900">{v || <span className="text-gray-400">not set</span>}</dd></div>))}
          </dl>
        </div>

        <Drawer open={editBilling} onClose={() => setEditBilling(false)} size="sm" title="Billing & GST details"
          footer={<><Button variant="secondary" onClick={() => setEditBilling(false)} disabled={busy}>Cancel</Button><Button loading={busy} onClick={saveBilling}>Save</Button></>}>
          <div className="space-y-3">
            {([['legal_name', 'Legal / business name'], ['gstin', 'GSTIN (15 characters)'], ['pan', 'PAN'], ['phone', 'Phone'], ['state', 'State'], ['address', 'Address']] as const).map(([k, l]) => (
              <label key={k} className="block text-xs font-medium text-gray-600">{l}
                <input className={`input mt-1 block w-full ${k === 'gstin' || k === 'pan' ? 'uppercase' : ''}`} value={bill[k] ?? ''} onChange={e => setBill({ ...bill, [k]: e.target.value })} /></label>))}
          </div>
        </Drawer>

        <Drawer open={!!invoiceFor} onClose={() => setInvoiceFor(null)} size="sm" title="Download invoice"
          footer={<><Button variant="secondary" onClick={() => setInvoiceFor(null)} disabled={busy}>Cancel</Button><Button loading={busy} onClick={downloadInvoice}>⬇ Download PDF</Button></>}>
          <div className="space-y-4">
            <label className="flex items-start gap-2 text-sm text-gray-800">
              <input type="checkbox" className="mt-1" checked={withGst} onChange={e => setWithGst(e.target.checked)} />
              <span>Include GST <span className="block text-xs text-gray-500">The amount paid already includes GST; this prints the tax split (taxable value + CGST/SGST). Leave unticked for an invoice with no GST.</span></span></label>
            {withGst && <label className="block text-xs font-medium text-gray-600">GST rate (%)
              <input type="number" min={0} max={40} className="input mt-1 block w-24" value={gstRate} onChange={e => setGstRate(e.target.value)} /></label>}
            {withGst && !d.billing?.gstin && <p className="text-[11px] text-amber-600">This company has no GSTIN saved — the invoice will print without a customer GST number.</p>}
            <div className="rounded-xl bg-gray-50 p-3 text-sm">
              <div className="flex items-center justify-between"><p className="font-medium text-gray-800">Our company on the invoice</p>
                <button type="button" className="text-xs text-brand-600 hover:underline" onClick={() => setShowSeller(v => !v)}>{showSeller ? 'Hide' : 'Edit'}</button></div>
              {seller && !showSeller && <p className="mt-1 text-xs text-gray-600">{seller.name}{seller.gstin ? ` · GSTIN ${seller.gstin}` : ' · no GSTIN set'}{seller.phone ? ` · ${seller.phone}` : ''}</p>}
              {seller && showSeller && (
                <div className="mt-2 space-y-2">
                  {([['name', 'Name'], ['gstin', 'GSTIN'], ['pan', 'PAN'], ['phone', 'Phone'], ['email', 'Email'], ['website', 'Website'], ['state', 'State'], ['address', 'Address']] as const).map(([k, l]) => (
                    <label key={k} className="block text-xs font-medium text-gray-600">{l}
                      <input className={`input mt-1 block w-full ${k === 'gstin' || k === 'pan' ? 'uppercase' : ''}`} value={seller[k] ?? ''} onChange={e => setSeller({ ...seller, [k]: e.target.value })} /></label>))}
                  <Button size="sm" loading={busy} onClick={saveSeller}>Save our details</Button>
                </div>)}
            </div>
          </div>
        </Drawer>

        {/* add-ons + payments */}
        <div className="grid gap-6 md:grid-cols-2">
          <div>
            <div className="mb-2 flex items-center justify-between gap-2">
              <p className="text-sm font-semibold text-gray-800">Add-ons</p>
              <Button size="sm" onClick={() => setBuyingAddon(true)}>🛒 Buy add-on</Button>
            </div>
            {d.addons.length === 0 ? <p className="text-sm text-gray-400">None bought.</p> : (
              <ul className="divide-y divide-gray-100 text-sm">
                {d.addons.map((a: any) => (
                  <li key={a.id} className="flex items-center justify-between gap-2 py-1.5">
                    <span>{a.name}<span className="block text-[11px] text-gray-400">{a.expires_at ? `until ${fmt.date(a.expires_at)}` : 'one time'} · {money(a.amount_paid)}</span></span>
                    <Badge variant={a.status === 'active' ? 'green' : 'gray'}>{a.status}</Badge>
                  </li>))}
              </ul>)}
          </div>
          <div>
            <p className="mb-2 text-sm font-semibold text-gray-800">Recent payments</p>
            {d.payments.length === 0 ? <p className="text-sm text-gray-400">No payments yet.</p> : (
              <ul className="divide-y divide-gray-100 text-sm">
                {d.payments.map((p: any) => (
                  <li key={p.id} className="flex items-center justify-between gap-2 py-1.5">
                    <span className="capitalize">{p.purpose} <span className="text-[11px] text-gray-400">· {p.gateway}{p.method ? ` / ${String(p.method).replace('_', ' ')}` : ''}{p.coupon_code ? ` · ${p.coupon_code}` : ''}</span>
                      <span className="block text-[11px] text-gray-400">{fmt.date(p.paid_at ?? p.created_at)}</span></span>
                    <span className="flex items-center gap-2">
                      <span className="font-medium">{money(p.amount)}</span>
                      <button type="button" className="text-xs text-brand-600 hover:underline disabled:opacity-50" onClick={() => openInvoice(p.id)}>⬇ Invoice</button>
                    </span>
                  </li>))}
              </ul>)}
          </div>
        </div>

        {/* move to another plan */}
        <div className="flex flex-wrap items-end gap-2 rounded-xl bg-gray-50 p-3">
          <label className="text-xs font-medium text-gray-600">Move to plan
            <select className="select mt-1 block" value={pick} onChange={e => setPick(e.target.value)}>
              <option value="">Choose…</option>
              {plans.map(p => <option key={p.id} value={p.id}>{p.name}{p.archived_at ? ' · archived' : ''}{p.is_public === false ? ' · private' : ''} (₹{p.price})</option>)}
            </select></label>
          <label className="text-xs font-medium text-gray-600">Expires <span className="text-gray-400">(optional)</span>
            <input type="date" className="input mt-1 block" value={expires} onChange={e => setExpires(e.target.value)} /></label>
          <Button size="sm" loading={busy} disabled={!pick} onClick={assign}>Assign plan</Button>
          <p className="basis-full text-[11px] text-gray-400">Recorded as a free, staff-assigned plan. For a paid plan, use Upgrade plan above (online or manual payment).</p>
        </div>
        <CompanyPlanUpgradeModal company={upgrading ? { id: companyId, name: d.company_name ?? `#${companyId}`, plan_id: d.plan?.id } : null}
          onClose={() => setUpgrading(false)} onDone={() => { load(); onChanged() }} />
        <CompanyAddonPurchaseModal company={buyingAddon ? { id: companyId, name: d.company_name ?? `#${companyId}` } : null}
          onClose={() => setBuyingAddon(false)} onDone={() => { load(); onChanged() }} />
      </div>
    </div>
  )
}
