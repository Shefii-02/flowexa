// src/pages/services/ServicesPricingPage.tsx — a company's own "Services & Pricing": the platform price list with a Request button on every service, combo and add-on
import { useCallback, useEffect, useMemo, useState } from 'react'
import { serviceRequestApi, type ServiceRequestRow } from '@/api'
import { Badge, Button, Input, Modal, Spinner, Textarea, EmptyState } from '@/components/ui'
import { applyPricing, SERVICES, COMBOS, ADD_ONS, INCLUDED_IN_EVERY_PLAN, GST_RATE, inr, monthlyFromYearly, quoteCombo, serviceById } from '@/lib/salesPricing'
import { useAppSelector } from '@/store'
import { getError } from '@/utils'
import toast from 'react-hot-toast'

type Target = { kind: 'service' | 'combo' | 'addon'; id: string | null; name: string; price: number | null }
const STATUS: Record<string, { label: string; variant: 'blue' | 'yellow' | 'green' | 'red' }> = {
  new: { label: 'Sent', variant: 'blue' }, contacted: { label: 'We contacted you', variant: 'yellow' }, won: { label: 'Done', variant: 'green' }, lost: { label: 'Closed', variant: 'red' },
}
const TIMES = ['Any time', 'Morning (9–12)', 'Afternoon (12–4)', 'Evening (4–7)']

export default function ServicesPricingPage() {
  const user = useAppSelector((s) => s.auth.user) as any
  const [ready, setReady] = useState(false)
  const [tick, setTick] = useState(0)
  const [yearly, setYearly] = useState(true)
  const [tab, setTab] = useState<'services' | 'combos' | 'addons' | 'mine'>('services')
  const [mine, setMine] = useState<ServiceRequestRow[]>([])
  const [target, setTarget] = useState<Target | null>(null)
  const [form, setForm] = useState({ phone: '', preferred_time: TIMES[0], message: '' })
  const [sending, setSending] = useState(false)
  const [openId, setOpenId] = useState<string | null>(null)

  const loadMine = useCallback(async () => { try { setMine((await serviceRequestApi.mine()).data.requests) } catch { /* keep what is on screen */ } }, [])
  useEffect(() => {
    (async () => {
      try { applyPricing((await serviceRequestApi.catalog()).data.data) } catch (e) { toast.error(getError(e)) }
      setReady(true); setTick((t) => t + 1)
    })()
    void loadMine()
  }, [loadMine])

  const openFor = useMemo(() => new Set(mine.filter((r) => r.status === 'new' || r.status === 'contacted').map((r) => `${r.kind}:${r.item_name}`)), [mine])
  const monthly = (y: number) => monthlyFromYearly(y)
  const price = (y: number) => (yearly ? y : monthly(y))

  const ask = (t: Target) => { setTarget(t); setForm((f) => ({ ...f, phone: f.phone || user?.phone || '', message: '' })) }
  const send = async () => {
    if (!target) return
    setSending(true)
    try {
      const r = await serviceRequestApi.send({ kind: target.kind, item_id: target.id, item_name: target.name, billing: target.price == null ? null : yearly ? 'yearly' : 'monthly', quoted_price: target.price, phone: form.phone, preferred_time: form.preferred_time, message: form.message || null })
      toast.success(r.data.message); setTarget(null); void loadMine(); setTab('mine')
    } catch (e) { toast.error(getError(e)) } finally { setSending(false) }
  }

  if (!ready) return <div className="flex justify-center py-12"><Spinner size="lg" /></div>
  void tick

  const RequestBtn = ({ t }: { t: Target }) => openFor.has(`${t.kind}:${t.name}`)
    ? <Badge variant="blue">Requested</Badge>
    : <Button size="sm" onClick={() => ask(t)}>Request</Button>

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-xl font-bold text-gray-900">Services & Pricing</h1>
          <p className="text-sm text-gray-500">Pick what you need and press Request — our team will contact you. Prices are per month, GST ({Math.round(GST_RATE * 100)}%) extra.</p>
        </div>
        <div className="inline-flex rounded-lg border border-gray-200 p-0.5 text-sm" role="group" aria-label="Billing">
          {[true, false].map((y) => <button key={String(y)} aria-pressed={yearly === y} onClick={() => setYearly(y)} className={`rounded-md px-3 py-1 ${yearly === y ? 'bg-brand-600 text-white' : 'text-gray-600 hover:bg-gray-50'}`}>{y ? 'Yearly plan' : 'Monthly plan'}</button>)}
        </div>
      </div>

      <div className="flex flex-wrap gap-1 border-b border-gray-200">
        {([['services', 'Services'], ['combos', 'Combos'], ['addons', 'Add-ons'], ['mine', `My requests${mine.length ? ` (${mine.length})` : ''}`]] as const).map(([k, l]) => (
          <button key={k} onClick={() => setTab(k)} className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === k ? 'border-brand-600 font-medium text-brand-700' : 'border-transparent text-gray-500 hover:text-gray-800'}`}>{l}</button>))}
      </div>

      {tab === 'services' && (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {SERVICES.map((s) => (
            <div key={s.id} className="card flex flex-col p-4">
              <div className="flex items-start justify-between gap-2">
                <p className="text-base font-semibold text-gray-900">{s.name}</p>
                <div className="text-right">
                  {s.list > price(s.yearly) && <p className="text-xs text-gray-400 line-through">{inr(s.list)}</p>}
                  <p className="text-lg font-bold text-gray-900">{inr(price(s.yearly))}<span className="text-xs font-normal text-gray-500"> /month</span></p>
                </div>
              </div>
              {s.included && <p className="mt-1 text-sm text-gray-600">{s.included}</p>}
              {s.addon && <p className="text-xs text-gray-400">{s.addon}</p>}
              <button className="mt-3 text-left text-xs font-medium text-brand-600 hover:underline" onClick={() => setOpenId(openId === s.id ? null : s.id)}>{openId === s.id ? 'Hide' : 'See'} what’s included ({s.features.length})</button>
              {openId === s.id && <ul className="mt-2 space-y-1.5 text-sm">{s.features.map((f) => <li key={f.name}><span className="font-medium text-gray-800">{f.name}</span>{f.desc && <span className="text-gray-500"> — {f.desc}</span>}</li>)}</ul>}
              <div className="mt-auto flex justify-end pt-4"><RequestBtn t={{ kind: 'service', id: s.id, name: s.name, price: price(s.yearly) }} /></div>
            </div>))}
        </div>
      )}

      {tab === 'combos' && (COMBOS.length === 0 ? <EmptyState title="No combos yet" /> : (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {COMBOS.map((c) => { const q = quoteCombo(c); return (
            <div key={c.id} className="card flex flex-col p-4">
              <div className="flex items-start justify-between gap-2">
                <p className="text-base font-semibold text-gray-900">{c.name}</p>
                <div className="text-right">
                  <p className="text-lg font-bold text-gray-900">{inr(price(c.yearly))}<span className="text-xs font-normal text-gray-500"> /month</span></p>
                  {q.saving > 0 && <p className="text-xs font-medium text-green-600">Save {Math.round(q.saving * 100)}% vs separate</p>}
                </div>
              </div>
              {c.bestFor && <p className="mt-1 text-sm text-gray-600">Best for {c.bestFor}</p>}
              <div className="mt-2 flex flex-wrap gap-1">{c.services.map((id) => <span key={id} className="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">{serviceById(id).name}</span>)}</div>
              <div className="mt-auto flex justify-end pt-4"><RequestBtn t={{ kind: 'combo', id: c.id, name: c.name, price: price(c.yearly) }} /></div>
            </div>) })}
        </div>))}

      {tab === 'addons' && (
        <div className="space-y-4">
          {ADD_ONS.length === 0 ? <EmptyState title="No add-ons right now" /> : (
            <div className="card divide-y divide-gray-100">
              {ADD_ONS.map((a) => (
                <div key={a.name} className="flex items-center justify-between gap-3 px-4 py-3">
                  <div><p className="text-sm font-medium text-gray-900">{a.name}</p><p className="text-xs text-gray-500">{a.price}</p></div>
                  <RequestBtn t={{ kind: 'addon', id: null, name: a.name, price: null }} />
                </div>))}
            </div>)}
          {INCLUDED_IN_EVERY_PLAN.length > 0 && (
            <div className="card p-4">
              <p className="text-sm font-semibold text-gray-900">Included in every plan</p>
              <ul className="mt-2 grid gap-1.5 text-sm sm:grid-cols-2">{INCLUDED_IN_EVERY_PLAN.map((i) => <li key={i.name}><span className="font-medium text-gray-800">{i.name}</span>{i.desc && <span className="text-gray-500"> — {i.desc}</span>}</li>)}</ul>
            </div>)}
        </div>
      )}

      {tab === 'mine' && (mine.length === 0 ? <EmptyState title="No requests yet" desc="Press Request on any service, combo or add-on and it will show up here." /> : (
        <div className="card divide-y divide-gray-100">
          {mine.map((r) => (
            <div key={r.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
              <div>
                <p className="text-sm font-medium text-gray-900">{r.item_name} <span className="text-xs font-normal capitalize text-gray-400">· {r.kind}</span></p>
                <p className="text-xs text-gray-500">{new Date(r.created_at).toLocaleString()}{r.quoted_price != null && ` · ${inr(r.quoted_price)}/month (${r.billing})`}{r.preferred_time && ` · ${r.preferred_time}`}</p>
              </div>
              <Badge variant={STATUS[r.status]?.variant ?? 'gray'}>{STATUS[r.status]?.label ?? r.status}</Badge>
            </div>))}
        </div>))}

      <Modal open={!!target} onClose={() => setTarget(null)} title={target ? `Request ${target.name}` : ''} size="sm"
        footer={<><Button variant="secondary" onClick={() => setTarget(null)}>Cancel</Button><Button onClick={send} loading={sending} disabled={form.phone.replace(/\D/g, '').length < 7}>Send request</Button></>}>
        <div className="space-y-3">
          {target?.price != null && <p className="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">{target.name} · <b>{inr(target.price)}</b>/month on the {yearly ? 'yearly' : 'monthly'} plan + GST</p>}
          <Input label="Phone / WhatsApp number" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} placeholder="+91 98765 43210" />
          <div>
            <label className="label">Best time to call</label>
            <select className="select" value={form.preferred_time} onChange={(e) => setForm({ ...form, preferred_time: e.target.value })}>{TIMES.map((t) => <option key={t}>{t}</option>)}</select>
          </div>
          <Textarea label="Anything we should know? (optional)" rows={3} value={form.message} onChange={(e) => setForm({ ...form, message: e.target.value })} />
        </div>
      </Modal>
    </div>
  )
}
