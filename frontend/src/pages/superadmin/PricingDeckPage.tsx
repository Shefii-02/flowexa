// Superadmin: the Teamzo services & pricing deck, built from src/lib/salesPricing.ts.
// Browse slides here, or press Present for full screen (← → / Space to move, Esc to leave).
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { Button } from '@/components/ui'
import { cn } from '@/utils'
import { usePricing } from '@/lib/usePricing'
import {
  SERVICES, COMBOS, BUNDLE_TIERS, ADD_ONS, INCLUDED_IN_EVERY_PLAN, MONTHLY_MARKUP,
  monthlyFromYearly, quoteCombo, quoteCustom, serviceById, withGst, inr, type SalesService, type SalesCombo,
} from '@/lib/salesPricing'

const W = 1920
const H = 1080

const CSS = `
.pd{width:${W}px;height:${H}px;box-sizing:border-box;padding:110px 128px;display:flex;flex-direction:column;gap:44px;
  background:#F5F6FA;color:#14213D;font-family:'DM Sans',Inter,system-ui,sans-serif;overflow:hidden}
.pd *{box-sizing:border-box}
.pd p,.pd h1,.pd h2,.pd h3,.pd h4,.pd ul{margin:0}
.pd.dark{background:#14213D;color:#F2F4FA}
.pd.accent{background:#0F7B5A;color:#F3FCF8;justify-content:center}
.pd .eb{font-size:24px;font-weight:700;letter-spacing:3px;text-transform:uppercase;color:#0F7B5A}
.pd.dark .eb{color:#7FDDB8}
.pd h2{font-size:64px;line-height:1.1;font-weight:700;letter-spacing:-1px}
.pd .head{display:flex;flex-direction:column;gap:14px}
.pd .grid{display:grid;gap:28px}
.pd .card{background:#FDFDFE;border:2px solid #DCE1EC;border-radius:24px;padding:32px;display:flex;flex-direction:column;gap:12px}
.pd .card h3{font-size:32px;line-height:1.2}
.pd .card .t{font-size:26px;line-height:1.4;color:#4A5568}
.pd .note{font-size:28px;line-height:1.45;background:#DDF3EA;border-left:6px solid #0F7B5A;padding:20px 28px;border-radius:12px}
.pd .acc{color:#0F7B5A}
.pd .mut{color:#4A5568}
.pd table{border-collapse:collapse;width:100%;font-size:26px}
.pd th{background:#14213D;color:#F2F4FA;padding:12px 14px;text-align:center;font-weight:700}
.pd th:first-child,.pd td:first-child{text-align:left}
.pd td{border-bottom:2px solid #DCE1EC;padding:10px 14px;text-align:center;background:#FDFDFE}
.pd tr.tot td{background:#DDF3EA;color:#0F7B5A;font-weight:800}
.pd tr.bold td{font-weight:800}
.pd .pill{font-size:24px;font-weight:600;padding:10px 24px;border-radius:40px;background:#1E2E52;color:#E6EAF5;border:2px solid #34466F}
.pd .pill.on{background:#0F7B5A;border-color:#0F7B5A;color:#F3FCF8}
.pd .pbox{background:#14213D;color:#F2F4FA;border-radius:24px;padding:36px;display:flex;flex-direction:column;gap:14px}
.pd .pbox .k{font-size:22px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#7FDDB8}
.pd .pbox .v{font-size:26px;line-height:1.35;color:#E6EAF5}
.pd .pbox hr{border:0;border-top:2px solid #34466F;margin:2px 0;width:100%}
.pd .fi{border-left:4px solid #0F7B5A;padding-left:18px}
.pd .fi h4{font-size:27px;line-height:1.2}
.pd .fi p{font-size:23px;line-height:1.35;color:#4A5568;margin-top:4px}
.pd .big{font-size:72px;font-weight:800;line-height:1}
`

function Head({ eb, title }: { eb: string; title: ReactNode }) {
  return <div className="head"><p className="eb">{eb}</p><h2>{title}</h2></div>
}

const Price = ({ n, size = 40, color = '#0F7B5A' }: { n: number; size?: number; color?: string }) => (
  <span style={{ fontSize: size, fontWeight: 800, color }}>{inr(n)}<span style={{ fontSize: 22, fontWeight: 600, color: '#4A5568' }}> /month</span></span>
)

// ── slides ──
function Cover() {
  return (
    <div className="pd dark" style={{ justifyContent: 'space-between' }}>
      <div style={{ display: 'flex', alignItems: 'center', gap: 24 }}>
        <p style={{ width: 88, height: 88, borderRadius: 24, background: '#12A37A', fontSize: 44, fontWeight: 800, textAlign: 'center', lineHeight: '88px' }}>tz</p>
        <div><p style={{ fontSize: 32, fontWeight: 700 }}>Teamzo</p><p style={{ fontSize: 24, color: '#C9D2E6' }}>One team. One app.</p></div>
      </div>
      <div className="head">
        <p className="eb">Services &amp; pricing</p>
        <h1 style={{ fontSize: 112, lineHeight: 1.02, fontWeight: 800, letterSpacing: -3 }}>Pay only for what<br />your team uses</h1>
        <p style={{ fontSize: 40, lineHeight: 1.3, color: '#C9D2E6' }}>11 services, sold one by one or together in combos –<br />monthly or yearly, per company.</p>
      </div>
      <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap' }}>
        <p className="pill on">Per company, per month – yearly plan</p><p className="pill">Launch offer: up to 75% off</p>
        <p className="pill">Best price on yearly plans</p><p className="pill">GST extra</p>
      </div>
    </div>
  )
}

function How() {
  const items = [
    ['👥', 'Per company, per month', 'One monthly price for your company. Each service includes a set number of users, numbers or accounts.'],
    ['⚡', 'Launch offer', 'Every service is up to 75% below its list price while the offer runs.'],
    ['🧩', 'One service or a combo', 'Take only what you need, or pick a combo and pay even less.'],
    ['⭐', 'Best price yearly', `Prices shown are per month on a yearly plan. Paying month to month costs about ${Math.round(MONTHLY_MARKUP * 100)}% more.`],
  ]
  return (
    <div className="pd">
      <Head eb="How pricing works" title="Simple prices, paid per company" />
      <div className="grid" style={{ gridTemplateColumns: 'repeat(4,1fr)', flex: 1 }}>
        {items.map(([i, t, x]) => <div key={t} className="card"><p style={{ fontSize: 44 }}>{i}</p><h3>{t}</h3><p className="t">{x}</p></div>)}
      </div>
      <p className="note">All prices are <b>before GST (18%)</b>. WhatsApp message charges and ad spend are paid to Meta, at cost.</p>
    </div>
  )
}

function Glance() {
  const best = Math.max(...COMBOS.map(c => Math.round(quoteCombo(c).saving * 100)))
  return (
    <div className="pd">
      <Head eb="All services · yearly plan rate, per month" title="11 services at a glance" />
      <div className="grid" style={{ gridTemplateColumns: 'repeat(4,1fr)', gap: 22, flex: 1 }}>
        {SERVICES.map(s => (
          <div key={s.id} className="card" style={{ padding: '20px 24px', gap: 4 }}>
            <h3 style={{ fontSize: 28 }}>{s.name}</h3>
            <p><Price n={s.yearly} /> <s className="mut" style={{ fontSize: 22 }}>{inr(s.list)}</s></p>
            <p className="t" style={{ fontSize: 22 }}>Monthly plan {inr(monthlyFromYearly(s.yearly))} · {s.included}</p>
          </div>
        ))}
        <div className="card" style={{ background: '#0F7B5A', borderColor: '#0F7B5A', color: '#F3FCF8', padding: '20px 24px' }}>
          <h3 style={{ fontSize: 28 }}>Combos</h3><p style={{ fontSize: 40, fontWeight: 800 }}>Up to {best}% less</p>
          <p style={{ fontSize: 22 }}>7 ready-made plans, or build your own.</p>
        </div>
      </div>
    </div>
  )
}

function EveryPlan() {
  return (
    <div className="pd">
      <Head eb="Free with every plan" title="Included in every plan, whatever you buy" />
      <div className="grid" style={{ gridTemplateColumns: 'repeat(4,1fr)', flex: 1 }}>
        {INCLUDED_IN_EVERY_PLAN.map(f => <div key={f.name} className="card"><h3>{f.name}</h3><p className="t">{f.desc}</p></div>)}
      </div>
    </div>
  )
}

function Divider({ n, title, lead }: { n: string; title: string; lead: string }) {
  return (
    <div className="pd accent">
      <p style={{ fontSize: 200, fontWeight: 800, lineHeight: 1, color: '#B5EBD5' }}>{n}</p>
      <h2 style={{ fontSize: 96 }}>{title}</h2>
      <p style={{ fontSize: 32, color: '#E3F7EF' }}>{lead}</p>
    </div>
  )
}

function ServiceSlide({ s }: { s: SalesService }) {
  const cols = s.features.length > 8 ? 3 : 2
  const off = Math.round((1 - s.yearly / s.list) * 100)
  return (
    <div className="pd">
      <Head eb={`Service · ${s.features.length} features`} title={s.name} />
      <div style={{ display: 'grid', gridTemplateColumns: '500px 1fr', gap: 48, flex: 1, minHeight: 0 }}>
        <div className="pbox">
          <p className="k">Yearly plan · {off}% off list</p>
          <p className="v" style={{ color: '#9DAAC8' }}>List price <s>{inr(s.list)}</s></p>
          <p style={{ fontSize: 72, fontWeight: 800, lineHeight: 1 }}>{inr(s.yearly)}<span style={{ fontSize: 24, color: '#C9D2E6' }}> /month</span></p>
          <p className="v">Billed {inr(s.yearly * 12)} a year</p>
          <p className="v">Monthly plan: <b>{inr(monthlyFromYearly(s.yearly))}</b> /month</p>
          <hr /><p className="k">Included</p><p className="v">{s.included}</p>
          <hr /><p className="k">Add more</p><p className="v">{s.addon}</p>
        </div>
        <div style={{ display: 'grid', gridTemplateColumns: `repeat(${cols},1fr)`, gap: '26px 36px', alignContent: 'start' }}>
          {s.features.map(f => <div key={f.name} className="fi"><h4>{f.name}</h4><p>{f.desc}</p></div>)}
        </div>
      </div>
    </div>
  )
}

function Matrix() {
  return (
    <div className="pd">
      <Head eb="Combos at a glance" title="Which services each combo includes" />
      <table style={{ fontSize: 23 }}>
        <thead><tr><th>Service</th>{COMBOS.map(c => <th key={c.id}>{c.name.replace('Small Business ', '')}</th>)}</tr></thead>
        <tbody>
          {SERVICES.map(s => (
            <tr key={s.id}><td style={{ padding: '6px 14px' }}>{s.name}</td>
              {COMBOS.map(c => <td key={c.id} style={{ padding: '6px 14px', color: c.services.includes(s.id) ? '#0F7B5A' : '#B7BECE', fontWeight: 800 }}>{c.services.includes(s.id) ? '✓' : '–'}</td>)}
            </tr>
          ))}
          <tr className="tot"><td>Yearly plan (per month)</td>{COMBOS.map(c => <td key={c.id}>{inr(c.yearly)}</td>)}</tr>
          <tr className="bold"><td>Monthly plan</td>{COMBOS.map(c => <td key={c.id}>{inr(monthlyFromYearly(c.yearly))}</td>)}</tr>
        </tbody>
      </table>
    </div>
  )
}

function ComboCard({ c, on }: { c: SalesCombo; on?: boolean }) {
  const q = quoteCombo(c)
  const all = c.services.length === SERVICES.length
  return (
    <div className="card" style={{ border: on ? '3px solid #0F7B5A' : undefined, gap: 10 }}>
      <h3 style={{ fontSize: 34 }}>{c.name}</h3>
      <p className="t" style={{ fontSize: 23 }}>{c.bestFor}</p>
      <p><Price n={c.yearly} size={52} /></p>
      <p className="t" style={{ fontSize: 23 }}>Monthly plan: <b>{inr(q.monthly)}</b></p>
      <p style={{ alignSelf: 'flex-start', fontSize: 22, fontWeight: 800, padding: '6px 16px', borderRadius: 30, background: '#DDF3EA', color: '#0F7B5A' }}>
        Save {Math.round(q.saving * 100)}% vs <s>{inr(q.separate)}</s></p>
      {all ? <p style={{ fontSize: 23, lineHeight: 1.45 }}><b>All 11 services</b> – every service in one plan.</p>
        : <ul style={{ paddingLeft: 28, fontSize: 23, lineHeight: 1.45 }}>{c.services.map(id => <li key={id}>{serviceById(id).name}</li>)}</ul>}
    </div>
  )
}

function SmallCombos() {
  const pick = ['Small Business Starter', 'Team & Payroll', 'Sales Growth'].map(n => COMBOS.find(c => c.name === n)).filter((c): c is SalesCombo => !!c)
  return (
    <div className="pd">
      <Head eb="Combos for small businesses" title="Start small, pay less" />
      <div className="grid" style={{ gridTemplateColumns: 'repeat(3,1fr)', flex: 1 }}>{pick.map((c, i) => <ComboCard key={c.id} c={c} on={i === 0} />)}</div>
    </div>
  )
}

function GrowthCombos() {
  const pick = ['One Inbox', 'Lead-to-Cash', 'Marketing Pro', 'Full Teamzo'].map(n => COMBOS.find(c => c.name === n)).filter((c): c is SalesCombo => !!c)
  return (
    <div className="pd">
      <Head eb="Combos for growing companies" title="More teams, more channels" />
      <div className="grid" style={{ gridTemplateColumns: 'repeat(4,1fr)', flex: 1 }}>{pick.map((c, i) => <ComboCard key={c.id} c={c} on={i === 3} />)}</div>
    </div>
  )
}

function WhichFits() {
  const rows = [
    ['Just starting out?', 'Leads and WhatsApp chats in one place', 'Small Business Starter'],
    ['Sales team with targets?', 'Leads, instalments and incentives', 'Sales Growth'],
    ['Lots of chats?', 'WhatsApp, Instagram, website and AI', 'One Inbox'],
    ['Staff and salaries?', 'Attendance, payroll and accounts', 'Team & Payroll'],
    ['Collect in instalments?', 'Enquiry to payment to books', 'Lead-to-Cash'],
    ['Running ads?', 'Ads, bots and campaigns', 'Marketing Pro'],
    ['Need it all?', 'All 11 services', 'Full Teamzo'],
  ]
  return (
    <div className="pd">
      <Head eb="Which combo fits?" title="Ask one question, suggest one plan" />
      <div className="grid" style={{ gridTemplateColumns: 'repeat(4,1fr)', flex: 1, gap: 24 }}>
        {rows.map(([q, x, c], i) => (
          <div key={q} className="card" style={{ padding: 26 }}>
            <p style={{ width: 48, height: 48, borderRadius: 24, background: '#0F7B5A', color: '#F3FCF8', fontSize: 24, fontWeight: 700, textAlign: 'center', lineHeight: '48px' }}>{i + 1}</p>
            <h3 style={{ fontSize: 30 }}>{q}</h3><p className="t" style={{ fontSize: 23 }}>{x}</p>
            <p className="acc" style={{ fontSize: 26, fontWeight: 800 }}>→ {c}</p>
          </div>
        ))}
        <div className="card" style={{ background: '#FFF4E5', borderColor: '#F3D9B5', padding: 26 }}>
          <h3 style={{ fontSize: 30, color: '#7A3A06' }}>None fits?</h3><p className="t" style={{ fontSize: 23, color: '#4A2A0C' }}>Build your own combo – next slide.</p>
        </div>
      </div>
    </div>
  )
}

function BuildYourOwn() {
  const ex = quoteCustom(['crm', 'wa_cloud', 'insta', 'widget'])
  return (
    <div className="pd">
      <Head eb="Build your own combo" title="Pick any services, save more" />
      <div style={{ display: 'flex', gap: 24 }}>
        {[...BUNDLE_TIERS].reverse().map(t => (
          <div key={t.min} className="card" style={{ flex: 1, textAlign: 'center', padding: 26 }}>
            <p className="big acc">{Math.round(t.discount * 100)}%</p><p style={{ fontSize: 28, fontWeight: 600 }}>{t.label}</p>
          </div>
        ))}
      </div>
      <table>
        <thead><tr><th>Example: CRM + WA Cloud + Instagram + Widget</th><th>Yearly plan (per month)</th><th>Monthly plan</th></tr></thead>
        <tbody>
          <tr><td>Separately</td><td>{inr(ex.separateYearly)}</td><td>{inr(ex.separateMonthly)}</td></tr>
          <tr><td>{ex.count} services: {Math.round(ex.discount * 100)}% off</td><td>− {inr(ex.separateYearly - ex.yearly)}</td><td>− {inr(ex.separateMonthly - ex.monthly)}</td></tr>
          <tr className="tot"><td>Client pays per month</td><td>{inr(ex.yearly)}</td><td>{inr(ex.monthly)}</td></tr>
        </tbody>
      </table>
      <p className="note">Custom price = sum of the picked services × (1 – discount). Do it once with the yearly-plan rates and once with the monthly-plan prices.</p>
    </div>
  )
}

function Yearly() {
  const c = COMBOS.find(x => x.name === 'Sales Growth') ?? COMBOS[0]
  if (!c) return <div className="pd"><Head eb="Yearly plans and GST" title="Yearly plans get the lowest price" /><p className="note">Add a combo in the price editor to show a yearly example here.</p></div>
  const m = monthlyFromYearly(c.yearly)
  const my = m * 12, yy = c.yearly * 12
  return (
    <div className="pd">
      <Head eb="Yearly plans and GST" title="Yearly plans get the lowest price" />
      <table>
        <thead><tr><th>Example: {c.name}</th><th>Monthly plan</th><th>Yearly plan</th></tr></thead>
        <tbody>
          <tr><td>Price per month</td><td>{inr(m)}</td><td className="acc" style={{ fontWeight: 800 }}>{inr(c.yearly)}</td></tr>
          <tr><td>Paid for the year</td><td>{inr(my)}</td><td className="acc" style={{ fontWeight: 800 }}>{inr(yy)}</td></tr>
          <tr><td>GST 18%</td><td>{inr(withGst(my) - my)}</td><td>{inr(withGst(yy) - yy)}</td></tr>
          <tr className="tot"><td>Total for the year with GST</td><td>{inr(withGst(my))}</td><td>{inr(withGst(yy))}</td></tr>
        </tbody>
      </table>
      <div className="grid" style={{ gridTemplateColumns: '1fr 1fr' }}>
        <div className="card"><h3>⭐ Client saves {inr(withGst(my) - withGst(yy))}</h3><p className="t">On {c.name}, by paying yearly (with GST).</p></div>
        <div className="card"><h3>🕒 Monthly stays flexible</h3><p className="t">A little more each month, but it can be stopped or changed any month.</p></div>
      </div>
    </div>
  )
}

function AddOns() {
  return (
    <div className="pd">
      <Head eb="Add-ons and extra charges" title="Grow without changing plan" />
      <table style={{ fontSize: 25 }}>
        <thead><tr><th>Add-on</th><th>Price</th></tr></thead>
        <tbody>{ADD_ONS.map(a => <tr key={a.name}><td style={{ padding: '8px 14px' }}>{a.name}</td><td style={{ padding: '8px 14px' }}>{a.price}</td></tr>)}</tbody>
      </table>
    </div>
  )
}

function NextSteps() {
  const steps = [['1. Demo', 'See the services you need, on your own data.'], ['2. Choose', 'A service, a combo, or your own mix – monthly or yearly.'], ['3. Go live', 'We set up your workspaces and train each team.']]
  return (
    <div className="pd dark">
      <Head eb="Next steps" title="Let’s pick your plan" />
      <div className="grid" style={{ gridTemplateColumns: 'repeat(3,1fr)' }}>
        {steps.map(([t, x]) => <div key={t} className="card" style={{ background: '#1E2E52', borderColor: '#34466F' }}><h3 style={{ color: '#F2F4FA' }}>{t}</h3><p className="t" style={{ color: '#C9D2E6' }}>{x}</p></div>)}
      </div>
      <p style={{ fontSize: 96, fontWeight: 800, letterSpacing: -2, marginTop: 'auto' }}>Questions?</p>
    </div>
  )
}

/** Built on every render of the deck, so a price or service changed in the editor shows at once. */
const buildSlides = (): { title: string; el: ReactNode }[] => [
  { title: 'Cover', el: <Cover /> },
  { title: 'How pricing works', el: <How /> },
  { title: 'Services at a glance', el: <Glance /> },
  { title: 'Included in every plan', el: <EveryPlan /> },
  { title: '01 · Services', el: <Divider n="01" title="Each service, one by one" lead="What is inside each service, what is included, and what it costs on its own." /> },
  ...SERVICES.map(s => ({ title: s.name, el: <ServiceSlide s={s} /> })),
  { title: '02 · Combos', el: <Divider n="02" title="Combo plans" lead="Several services in one plan, for less than buying them one by one." /> },
  { title: 'Combo grid', el: <Matrix /> },
  { title: 'Small business combos', el: <SmallCombos /> },
  { title: 'Growth combos', el: <GrowthCombos /> },
  { title: 'Which combo fits?', el: <WhichFits /> },
  { title: 'Build your own', el: <BuildYourOwn /> },
  { title: 'Yearly plans & GST', el: <Yearly /> },
  { title: 'Add-ons', el: <AddOns /> },
  { title: 'Next steps', el: <NextSteps /> },
]

/** Draws a 1920×1080 slide scaled to fit its box. */
function Stage({ children, className }: { children: ReactNode; className?: string }) {
  const ref = useRef<HTMLDivElement>(null)
  const [scale, setScale] = useState(0.4)
  useLayoutEffect(() => {
    const el = ref.current
    if (!el) return
    const fit = () => setScale(Math.min(el.clientWidth / W, el.clientHeight / H))
    fit()
    const ro = new ResizeObserver(fit)
    ro.observe(el)
    return () => ro.disconnect()
  }, [])
  return (
    <div ref={ref} className={cn('relative overflow-hidden', className)}>
      <div style={{ width: W, height: H, transform: `scale(${scale})`, transformOrigin: 'top left', position: 'absolute',
        left: `calc(50% - ${(W * scale) / 2}px)`, top: `calc(50% - ${(H * scale) / 2}px)` }}>
        {children}
      </div>
    </div>
  )
}

export default function PricingDeckPage() {
  const { tick } = usePricing()
  const SLIDES = useMemo(buildSlides, [tick]) // eslint-disable-line react-hooks/exhaustive-deps
  const [i, setI] = useState(0)
  const [presenting, setPresenting] = useState(false)
  const presentRef = useRef<HTMLDivElement>(null)
  const n = SLIDES.length
  const go = useCallback((d: number) => setI(v => Math.min(n - 1, Math.max(0, v + d))), [n])

  const present = async () => {
    setPresenting(true)
    try { await presentRef.current?.requestFullscreen() } catch { /* fullscreen blocked: still show the overlay */ }
  }
  const stop = useCallback(() => {
    setPresenting(false)
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {})
  }, [])

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const tag = (e.target as HTMLElement)?.tagName
      if (tag === 'INPUT' || tag === 'TEXTAREA') return
      if (['ArrowRight', 'ArrowDown', 'PageDown', ' '].includes(e.key)) { e.preventDefault(); go(1) }
      else if (['ArrowLeft', 'ArrowUp', 'PageUp'].includes(e.key)) { e.preventDefault(); go(-1) }
      else if (e.key === 'Home') setI(0)
      else if (e.key === 'End') setI(n - 1)
      else if (e.key === 'Escape' && presenting) stop()
    }
    const onFs = () => { if (!document.fullscreenElement) setPresenting(false) }
    window.addEventListener('keydown', onKey)
    document.addEventListener('fullscreenchange', onFs)
    return () => { window.removeEventListener('keydown', onKey); document.removeEventListener('fullscreenchange', onFs) }
  }, [go, n, presenting, stop])

  return (
    <div className="space-y-4">
      <style>{CSS}</style>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="page-title">Pricing Deck</h1>
          <p className="page-sub">Services and pricing slides for client meetings. Prices come from the same list as the calculator.</p>
        </div>
        <div className="flex gap-2">
          <Link to="/superadmin/pricing-calculator"><Button variant="secondary">🧮 Calculator</Button></Link>
          <Link to="/superadmin/pricing-editor"><Button variant="secondary">✏️ Edit prices &amp; content</Button></Link>
          <Button onClick={present}>▶ Present</Button>
        </div>
      </div>

      <div className="grid gap-4 lg:grid-cols-[220px_1fr]">
        <div className="card max-h-[70vh] space-y-2 overflow-y-auto p-2">
          {SLIDES.map((s, k) => (
            <button key={k} onClick={() => setI(k)}
              className={cn('block w-full rounded-lg border-2 p-1 text-left', k === i ? 'border-brand-500' : 'border-transparent hover:border-gray-200')}>
              <Stage className="aspect-video w-full rounded bg-gray-100">{s.el}</Stage>
              <p className="mt-1 truncate px-1 text-xs text-gray-600">{k + 1}. {s.title}</p>
            </button>
          ))}
        </div>
        <div>
          <Stage className="aspect-video w-full rounded-xl border border-gray-200 bg-gray-100 shadow-sm">{SLIDES[i].el}</Stage>
          <div className="mt-3 flex items-center justify-between text-sm text-gray-500">
            <Button variant="secondary" size="sm" onClick={() => go(-1)} disabled={i === 0}>← Previous</Button>
            <span>Slide {i + 1} of {n} · use ← → keys</span>
            <Button variant="secondary" size="sm" onClick={() => go(1)} disabled={i === n - 1}>Next →</Button>
          </div>
        </div>
      </div>

      {/* Full-screen presenter */}
      <div ref={presentRef} className={cn('fixed inset-0 z-[100] bg-black', presenting ? 'block' : 'hidden')}
        onClick={e => { const x = e.clientX / window.innerWidth; go(x < 0.3 ? -1 : 1) }}>
        {presenting && <Stage className="h-full w-full">{SLIDES[i].el}</Stage>}
        {presenting && (
          <div className="absolute bottom-4 right-4 flex items-center gap-3 rounded-full bg-black/60 px-4 py-2 text-sm text-white" onClick={e => e.stopPropagation()}>
            <button onClick={() => go(-1)} aria-label="Previous slide">←</button>
            <span>{i + 1} / {n}</span>
            <button onClick={() => go(1)} aria-label="Next slide">→</button>
            <button onClick={stop} className="ml-2 opacity-80 hover:opacity-100">Exit (Esc)</button>
          </div>
        )}
      </div>
    </div>
  )
}
