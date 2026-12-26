// Superadmin: change prices and content for the Pricing Calculator and Pricing Deck — services, features, combos, add-ons and the "included in every plan" lines.
// Every save is a new version that can be restored; "Back to built-in" returns to the list written in src/lib/salesPricing.ts.
import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { pricingApi, type PricingVersion } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { applyPricing, SERVICES, COMBOS, ADD_ONS, INCLUDED_IN_EVERY_PLAN, type PricingData, type SalesCombo, type SalesService } from '@/lib/salesPricing'
import { usePricing } from '@/lib/usePricing'
import { cn, getError } from '@/utils'

const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v))
const live = (): PricingData => clone({ services: SERVICES, combos: COMBOS, add_ons: ADD_ONS, included: INCLUDED_IN_EVERY_PLAN })
const TABS = [['services', 'Services'], ['combos', 'Combos'], ['addons', 'Add-ons'], ['included', 'Included in every plan'], ['history', 'History']] as const
const slug = (s: string) => s.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 28)

function Field({ label, children, className }: { label: string; children: React.ReactNode; className?: string }) {
  return <label className={cn('block text-xs text-gray-500', className)}>{label}<div className="mt-0.5">{children}</div></label>
}
const move = <T,>(a: T[], i: number, d: number) => { const n = [...a]; const j = i + d; if (j < 0 || j >= n.length) return n; [n[i], n[j]] = [n[j], n[i]]; return n }

export default function PricingEditorPage() {
  const { ready, reload } = usePricing()
  const [draft, setDraft] = useState<PricingData | null>(null)
  const [saved, setSaved] = useState('')
  const [tab, setTab] = useState<(typeof TABS)[number][0]>('services')
  const [sel, setSel] = useState(0)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [versions, setVersions] = useState<PricingVersion[]>([])
  const [info, setInfo] = useState<{ version: number; updated_at: string | null; updated_by: string | null } | null>(null)

  const sync = async () => {
    await reload()
    const d = live(); setDraft(d); setSaved(JSON.stringify(d)); setSel((s) => Math.min(s, Math.max(0, d.services.length - 1)))
    pricingApi.get().then((r) => setInfo({ version: r.data.version, updated_at: r.data.updated_at, updated_by: r.data.updated_by })).catch(() => undefined)
    pricingApi.history().then((r) => setVersions(r.data.versions)).catch(() => undefined)
  }
  useEffect(() => { if (ready && !draft) void sync() }, [ready]) // eslint-disable-line react-hooks/exhaustive-deps
  const dirty = useMemo(() => !!draft && JSON.stringify(draft) !== saved, [draft, saved])
  if (!draft) return <div className="flex justify-center py-16"><Spinner size="lg" /></div>

  const set = (fn: (d: PricingData) => void) => setDraft((p) => { const n = clone(p!); fn(n); return n })
  const svc = draft.services[sel]
  const patchSvc = (patch: Partial<SalesService>) => set((d) => { Object.assign(d.services[sel], patch) })
  const run = async (fn: () => Promise<unknown>, ok: string) => { setBusy(true); try { await fn(); toast.success(ok); setNote(''); await sync() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) } }

  const addService = () => set((d) => {
    let id = 'new_service', n = 1; while (d.services.some((s) => s.id === id)) { id = `new_service_${++n}` }
    d.services.push({ id, name: 'New service', list: 0, yearly: 0, included: '', addon: '', features: [] }); setSel(d.services.length - 1)
  })
  const removeService = (i: number) => {
    const s = draft.services[i]
    const used = draft.combos.filter((c) => c.services.includes(s.id))
    if (!window.confirm(`Delete “${s.name}”?${used.length ? ` It is also taken out of ${used.length} combo(s); a combo left with no service is deleted.` : ''}`)) return
    set((d) => { d.services.splice(i, 1); d.combos = d.combos.map((c) => ({ ...c, services: c.services.filter((x) => x !== s.id) })).filter((c) => c.services.length > 0) })
    setSel(Math.max(0, i - 1))
  }
  const num = (v: string) => (v === '' ? 0 : Number(v))

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div><h1 className="page-title">Edit prices &amp; content</h1><p className="page-sub">What the Pricing Calculator and Pricing Deck show. Prices are per month, before GST. {info?.version ? <>Saved version <b>{info.version}</b>{info.updated_by ? ` by ${info.updated_by}` : ''}.</> : 'Showing the built-in list.'}</p></div>
        <div className="flex gap-2"><Link to="/superadmin/pricing-calculator"><Button variant="secondary">🧮 Calculator</Button></Link><Link to="/superadmin/pricing-deck"><Button variant="secondary">🖥️ Deck</Button></Link></div>
      </div>

      <div className="flex gap-1 border-b border-gray-200">{TABS.map(([k, l]) => <button key={k} type="button" onClick={() => setTab(k)} className={cn('px-3 py-1.5 text-sm -mb-px border-b-2', tab === k ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700')}>{l}</button>)}</div>

      {tab === 'services' && (
        <div className="grid gap-5 lg:grid-cols-[260px_1fr]">
          <div className="card divide-y divide-gray-100">
            {draft.services.map((s, i) => <button key={s.id} type="button" onClick={() => setSel(i)} className={cn('flex w-full items-center justify-between px-3 py-2 text-left text-sm', i === sel ? 'bg-brand-50 text-brand-700 font-medium' : 'hover:bg-gray-50')}><span className="truncate">{s.name}</span><span className="text-xs text-gray-400">₹{s.yearly}</span></button>)}
            <button type="button" className="w-full px-3 py-2 text-left text-sm text-brand-600 hover:bg-gray-50" onClick={addService}>+ Add a service</button>
          </div>
          {svc && (
            <div className="card space-y-4 p-4">
              <div className="grid gap-3 sm:grid-cols-2">
                <Field label="Name"><input className="input w-full" value={svc.name} onChange={(e) => patchSvc({ name: e.target.value })} /></Field>
                <Field label="Id (letters, digits, _ — fixed once used in a combo)"><input className="input w-full" value={svc.id} onChange={(e) => { const id = slug(e.target.value); set((d) => { const old = d.services[sel].id; d.services[sel].id = id; d.combos.forEach((c) => { c.services = c.services.map((x) => (x === old ? id : x)) }) }) }} /></Field>
                <Field label="List price per month (shown crossed out) ₹"><input type="number" min={0} className="input w-full" value={svc.list} onChange={(e) => patchSvc({ list: num(e.target.value) })} /></Field>
                <Field label="Price per month on a yearly plan ₹"><input type="number" min={0} className="input w-full" value={svc.yearly} onChange={(e) => patchSvc({ yearly: num(e.target.value) })} /></Field>
                <Field label="What is included"><input className="input w-full" value={svc.included} onChange={(e) => patchSvc({ included: e.target.value })} /></Field>
                <Field label="Add more (shown under “Add more”)"><input className="input w-full" value={svc.addon} onChange={(e) => patchSvc({ addon: e.target.value })} /></Field>
              </div>
              <div>
                <div className="mb-1 flex items-center justify-between"><p className="text-sm font-semibold text-gray-800">Features ({svc.features.length})</p><button type="button" className="text-xs text-brand-600 hover:underline" onClick={() => set((d) => { d.services[sel].features.push({ name: '', desc: '' }) })}>+ Add a feature</button></div>
                <div className="space-y-2">{svc.features.map((f, i) => (
                  <div key={i} className="flex gap-2">
                    <input className="input w-56" placeholder="Name" value={f.name} onChange={(e) => set((d) => { d.services[sel].features[i].name = e.target.value })} />
                    <input className="input flex-1" placeholder="What it does" value={f.desc} onChange={(e) => set((d) => { d.services[sel].features[i].desc = e.target.value })} />
                    <button type="button" title="Up" className="text-gray-400 hover:text-gray-700" onClick={() => set((d) => { d.services[sel].features = move(d.services[sel].features, i, -1) })}>↑</button>
                    <button type="button" title="Down" className="text-gray-400 hover:text-gray-700" onClick={() => set((d) => { d.services[sel].features = move(d.services[sel].features, i, 1) })}>↓</button>
                    <button type="button" title="Delete" className="text-gray-400 hover:text-red-600" onClick={() => set((d) => { d.services[sel].features.splice(i, 1) })}>✕</button>
                  </div>))}</div>
              </div>
              <div className="border-t border-gray-100 pt-3"><button type="button" className="text-sm text-red-600 hover:underline" onClick={() => removeService(sel)}>Delete this service</button></div>
            </div>
          )}
        </div>
      )}

      {tab === 'combos' && (
        <div className="space-y-3">
          {draft.combos.map((c: SalesCombo, i) => (
            <div key={c.id + i} className="card space-y-3 p-4">
              <div className="grid gap-3 sm:grid-cols-[1fr_1fr_160px_auto]">
                <Field label="Name"><input className="input w-full" value={c.name} onChange={(e) => set((d) => { d.combos[i].name = e.target.value; })} /></Field>
                <Field label="Best for"><input className="input w-full" value={c.bestFor} onChange={(e) => set((d) => { d.combos[i].bestFor = e.target.value })} /></Field>
                <Field label="Per month, yearly plan ₹"><input type="number" min={0} className="input w-full" value={c.yearly} onChange={(e) => set((d) => { d.combos[i].yearly = num(e.target.value) })} /></Field>
                <button type="button" className="self-end pb-2 text-sm text-red-600 hover:underline" onClick={() => { if (window.confirm(`Delete the combo “${c.name}”?`)) set((d) => { d.combos.splice(i, 1) }) }}>Delete</button>
              </div>
              <div className="flex flex-wrap gap-x-4 gap-y-1">{draft.services.map((s) => <label key={s.id} className="flex items-center gap-1.5 text-xs text-gray-700"><input type="checkbox" checked={c.services.includes(s.id)} onChange={(e) => set((d) => { const l = d.combos[i].services; d.combos[i].services = e.target.checked ? [...l, s.id] : l.filter((x) => x !== s.id) })} />{s.name}</label>)}</div>
            </div>))}
          <button type="button" className="text-sm text-brand-600 hover:underline" onClick={() => set((d) => { let id = 'new_combo', n = 1; while (d.combos.some((c) => c.id === id)) { id = `new_combo_${++n}` } d.combos.push({ id, name: 'New combo', bestFor: '', yearly: 0, services: d.services.slice(0, 1).map((s) => s.id) }) })}>+ Add a combo</button>
        </div>
      )}

      {tab === 'addons' && (
        <div className="card space-y-2 p-4">
          <p className="text-xs text-gray-500">The Add-ons slide in the deck. The price is free text, so you can write “₹199 /month” or “Paid to Meta, at cost”.</p>
          {draft.add_ons.map((a, i) => (
            <div key={i} className="flex gap-2">
              <input className="input flex-1" placeholder="Add-on" value={a.name} onChange={(e) => set((d) => { d.add_ons[i].name = e.target.value })} />
              <input className="input w-56" placeholder="Price" value={a.price} onChange={(e) => set((d) => { d.add_ons[i].price = e.target.value })} />
              <button type="button" className="text-gray-400 hover:text-gray-700" onClick={() => set((d) => { d.add_ons = move(d.add_ons, i, -1) })}>↑</button>
              <button type="button" className="text-gray-400 hover:text-gray-700" onClick={() => set((d) => { d.add_ons = move(d.add_ons, i, 1) })}>↓</button>
              <button type="button" className="text-gray-400 hover:text-red-600" onClick={() => set((d) => { d.add_ons.splice(i, 1) })}>✕</button>
            </div>))}
          <button type="button" className="text-sm text-brand-600 hover:underline" onClick={() => set((d) => { d.add_ons.push({ name: '', price: '' }) })}>+ Add an add-on</button>
        </div>
      )}

      {tab === 'included' && (
        <div className="card space-y-2 p-4">
          <p className="text-xs text-gray-500">Free with every plan — shown on the “Included in every plan” slide.</p>
          {draft.included.map((a, i) => (
            <div key={i} className="flex gap-2">
              <input className="input w-64" placeholder="Name" value={a.name} onChange={(e) => set((d) => { d.included[i].name = e.target.value })} />
              <input className="input flex-1" placeholder="What it is" value={a.desc} onChange={(e) => set((d) => { d.included[i].desc = e.target.value })} />
              <button type="button" className="text-gray-400 hover:text-gray-700" onClick={() => set((d) => { d.included = move(d.included, i, -1) })}>↑</button>
              <button type="button" className="text-gray-400 hover:text-gray-700" onClick={() => set((d) => { d.included = move(d.included, i, 1) })}>↓</button>
              <button type="button" className="text-gray-400 hover:text-red-600" onClick={() => set((d) => { d.included.splice(i, 1) })}>✕</button>
            </div>))}
          <button type="button" className="text-sm text-brand-600 hover:underline" onClick={() => set((d) => { d.included.push({ name: '', desc: '' }) })}>+ Add a line</button>
        </div>
      )}

      {tab === 'history' && (
        <div className="card divide-y divide-gray-100">
          {versions.length === 0 && <p className="p-6 text-center text-sm text-gray-400">Nothing saved yet — the built-in list is showing.</p>}
          {versions.map((v) => (
            <div key={v.id} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm">
              <span className="font-medium text-gray-800">Version {v.id}</span><span className="flex-1 text-xs text-gray-500">{v.built_in ? 'Built-in list' : `${v.services} services · ${v.combos} combos`}{v.note ? ` · ${v.note}` : ''}{v.by ? ` · ${v.by}` : ''}{v.at ? ` · ${new Date(v.at).toLocaleString('en-IN')}` : ''}</span>
              {v.id !== info?.version && <button type="button" disabled={busy || dirty} className="text-brand-600 hover:underline disabled:opacity-40" title={dirty ? 'Save or discard your changes first' : ''} onClick={() => { if (window.confirm(`Restore version ${v.id}? It becomes a new version.`)) void run(() => pricingApi.restore(v.id), 'Restored') }}>Restore</button>}
              {v.id === info?.version && <span className="rounded bg-emerald-50 px-1.5 py-0.5 text-xs text-emerald-700">current</span>}
            </div>))}
        </div>
      )}

      {tab !== 'history' && (
        <div className="sticky bottom-3 flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-white p-3 shadow">
          <input className="input flex-1 min-w-[200px]" placeholder="What changed? (optional note for the history)" value={note} onChange={(e) => setNote(e.target.value)} />
          <Button disabled={!dirty} loading={busy} onClick={() => void run(() => pricingApi.save(draft, note || undefined), 'Saved — the calculator and deck now use it')}>Save changes</Button>
          <Button variant="secondary" disabled={!dirty || busy} onClick={() => { const d = JSON.parse(saved) as PricingData; setDraft(d); setSel(0) }}>Discard</Button>
          <button type="button" disabled={busy} className="text-xs text-gray-500 hover:underline" onClick={() => { if (window.confirm('Go back to the built-in price list? The saved versions stay in History.')) void run(() => pricingApi.reset().then(() => applyPricing(null)), 'Back to the built-in list') }}>Back to built-in</button>
          {dirty && <span className="text-xs text-amber-600">Unsaved changes</span>}
        </div>
      )}
    </div>
  )
}
