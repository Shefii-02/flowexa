// Superadmin: work out a customer's price. Tick services for a custom combo, or compare the ready-made combos.
// Prices and rules come from src/lib/salesPricing.ts.
import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { Button } from '@/components/ui'
import { cn } from '@/utils'
import { usePricing } from '@/lib/usePricing'
import {
  SERVICES, COMBOS, BUNDLE_TIERS, GST_RATE, MONTHLY_MARKUP, type ServiceId,
  monthlyFromYearly, quoteCustom, quoteCombo, serviceById, inr,
} from '@/lib/salesPricing'

const pct = (n: number) => `${Math.round(n * 100)}%`

export default function PricingCalculatorPage() {
  const { tick } = usePricing()
  const [pickedRaw, setPicked] = useState<ServiceId[]>(['crm', 'wa_cloud', 'insta', 'widget'])
  const picked = useMemo(() => pickedRaw.filter(id => SERVICES.some(s => s.id === id)), [pickedRaw, tick]) // a service deleted in the editor drops out of the pick
  const q = useMemo(() => quoteCustom(picked), [picked, tick])

  const toggle = (id: ServiceId) => setPicked(p => (p.includes(id) ? p.filter(x => x !== id) : [...p, id]))
  const loadCombo = (ids: ServiceId[]) => { setPicked(ids); window.scrollTo({ top: 0, behavior: 'smooth' }) }

  // Cheapest ready-made combo that has every picked service, if it beats the custom price.
  const better = useMemo(() => {
    if (picked.length < 2) return null
    const fits = COMBOS.filter(c => picked.every(id => c.services.includes(id)) && c.yearly < q.yearly)
    return fits.sort((a, b) => a.yearly - b.yearly)[0] ?? null
  }, [picked, q.yearly])

  const copyQuote = async () => {
    const names = SERVICES.filter(s => picked.includes(s.id)).map(s => s.name).join(', ')
    const text = [
      `Teamzo quote – ${names}`,
      `Yearly plan: ${inr(q.yearly)}/month (billed ${inr(q.yearTotalYearly)} a year + GST = ${inr(q.yearTotalYearlyGst)})`,
      `Monthly plan: ${inr(q.monthly)}/month + GST`,
      q.discount > 0 ? `Includes ${pct(q.discount)} bundle discount for ${q.count} services.` : '',
      `Prices before GST (${pct(GST_RATE)}). WhatsApp message charges and ad spend are paid to Meta at cost.`,
    ].filter(Boolean).join('\n')
    try { await navigator.clipboard.writeText(text); toast.success('Quote copied.') } catch { toast.error('Could not copy.') }
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="page-title">Pricing Calculator</h1>
          <p className="page-sub">Tick the services a customer wants. Prices are per company, per month, before GST.</p>
        </div>
        <div className="flex gap-2"><Link to="/superadmin/pricing-editor"><Button variant="secondary">✏️ Edit prices &amp; content</Button></Link><Link to="/superadmin/pricing-deck"><Button variant="secondary">🖥️ Open pricing deck</Button></Link></div>
      </div>

      <div className="grid gap-6 lg:grid-cols-[1fr_380px]">
        {/* Services */}
        <div className="card overflow-hidden">
          <div className="flex items-center justify-between border-b border-gray-100 px-4 py-3">
            <p className="font-semibold text-gray-900">Services</p>
            <div className="flex gap-3 text-xs">
              <button className="text-brand-600 hover:underline" onClick={() => setPicked(SERVICES.map(s => s.id))}>Select all</button>
              <button className="text-gray-500 hover:underline" onClick={() => setPicked([])}>Clear</button>
            </div>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-gray-50 text-left text-xs text-gray-500">
                <tr>
                  <th className="w-10 px-4 py-2" />
                  <th className="px-2 py-2">Service</th>
                  <th className="px-2 py-2 text-right">List</th>
                  <th className="px-2 py-2 text-right">Yearly plan /mo</th>
                  <th className="px-4 py-2 text-right">Monthly plan</th>
                </tr>
              </thead>
              <tbody>
                {SERVICES.map(s => {
                  const on = picked.includes(s.id)
                  return (
                    <tr key={s.id} onClick={() => toggle(s.id)}
                      className={cn('cursor-pointer border-t border-gray-100', on ? 'bg-brand-50/60' : 'hover:bg-gray-50')}>
                      <td className="px-4 py-2.5">
                        <input type="checkbox" checked={on} onChange={() => toggle(s.id)} onClick={e => e.stopPropagation()}
                          className="h-4 w-4 rounded border-gray-300 text-brand-600" aria-label={s.name} />
                      </td>
                      <td className="px-2 py-2.5">
                        <p className="font-medium text-gray-900">{s.name}</p>
                        <p className="text-xs text-gray-400">{s.included}</p>
                      </td>
                      <td className="px-2 py-2.5 text-right text-gray-400 line-through">{inr(s.list)}</td>
                      <td className="px-2 py-2.5 text-right font-semibold text-brand-700">{inr(s.yearly)}</td>
                      <td className="px-4 py-2.5 text-right text-gray-700">{inr(monthlyFromYearly(s.yearly))}</td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        </div>

        {/* Quote */}
        <div className="space-y-4 lg:sticky lg:top-4 lg:self-start">
          <div className="card p-5">
            <p className="text-xs font-semibold uppercase tracking-wider text-brand-600">Custom combo</p>
            <p className="mt-1 text-sm text-gray-500">
              {q.count === 0 ? 'No services picked.' : `${q.count} service${q.count > 1 ? 's' : ''} · ${q.discount > 0 ? `${pct(q.discount)} bundle discount` : 'no bundle discount'}`}
            </p>

            <div className="mt-4 grid grid-cols-2 gap-3">
              <div className="rounded-xl bg-brand-600 p-3 text-white">
                <p className="text-xs opacity-80">Yearly plan</p>
                <p className="text-2xl font-bold">{inr(q.yearly)}</p>
                <p className="text-xs opacity-80">per month</p>
              </div>
              <div className="rounded-xl border border-gray-200 p-3">
                <p className="text-xs text-gray-500">Monthly plan</p>
                <p className="text-2xl font-bold text-gray-900">{inr(q.monthly)}</p>
                <p className="text-xs text-gray-400">per month</p>
              </div>
            </div>

            <table className="mt-4 w-full text-sm">
              <thead><tr className="text-xs text-gray-400"><th /><th className="text-right font-medium">Yearly</th><th className="text-right font-medium">Monthly</th></tr></thead>
              <tbody className="[&_td]:py-1">
                <tr><td className="text-gray-500">Separately</td><td className="text-right">{inr(q.separateYearly)}</td><td className="text-right">{inr(q.separateMonthly)}</td></tr>
                <tr><td className="text-gray-500">Discount {pct(q.discount)}</td>
                  <td className="text-right text-red-500">− {inr(q.separateYearly - q.yearly)}</td>
                  <td className="text-right text-red-500">− {inr(q.separateMonthly - q.monthly)}</td></tr>
                <tr className="border-t border-gray-100 font-semibold"><td>Per month</td><td className="text-right">{inr(q.yearly)}</td><td className="text-right">{inr(q.monthly)}</td></tr>
                <tr><td className="text-gray-500">12 months</td><td className="text-right">{inr(q.yearTotalYearly)}</td><td className="text-right">{inr(q.yearTotalMonthly)}</td></tr>
                <tr><td className="text-gray-500">+ GST {pct(GST_RATE)}</td><td className="text-right font-semibold">{inr(q.yearTotalYearlyGst)}</td><td className="text-right font-semibold">{inr(q.yearTotalMonthlyGst)}</td></tr>
              </tbody>
            </table>

            {q.count > 0 && (
              <p className="mt-3 rounded-lg bg-brand-50 px-3 py-2 text-sm text-brand-800">
                Paying yearly saves <b>{inr(q.yearlySaving)}</b> a year (with GST).
              </p>
            )}
            {better && (
              <button onClick={() => loadCombo(better.services)}
                className="mt-2 w-full rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-left text-sm text-amber-800 hover:bg-amber-100">
                💡 <b>{better.name}</b> has all of these{better.services.length > picked.length ? ' and more' : ''} for {inr(better.yearly)}/month (yearly). Switch to it?
              </button>
            )}
            <Button className="mt-4 w-full" onClick={copyQuote} disabled={q.count === 0}>📋 Copy quote</Button>
          </div>

          <div className="card p-4 text-xs text-gray-500 space-y-1.5">
            <p className="font-semibold text-gray-700">How it is worked out</p>
            <p>Custom price = sum of picked services × (1 − bundle discount), once with yearly-plan rates and once with monthly-plan prices.</p>
            <p>Bundle discount: {[...BUNDLE_TIERS].reverse().map(t => `${t.label} ${pct(t.discount)}`).join(' · ')}.</p>
            <p>Monthly plan of a service = yearly rate + {pct(MONTHLY_MARKUP)}, rounded to end in 49/99.</p>
          </div>
        </div>
      </div>

      {/* Ready-made combos */}
      <div>
        <h2 className="mb-3 text-lg font-semibold text-gray-900">Ready-made combos</h2>
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          {COMBOS.map(c => {
            const cq = quoteCombo(c)
            return (
              <div key={c.id} className="card flex flex-col p-4">
                <p className="font-semibold text-gray-900">{c.name}</p>
                <p className="text-xs text-gray-400">{c.bestFor}</p>
                <p className="mt-3 text-2xl font-bold text-brand-700">{inr(c.yearly)}<span className="text-xs font-normal text-gray-400"> /mo yearly</span></p>
                <p className="text-sm text-gray-600">Monthly plan: <b>{inr(cq.monthly)}</b></p>
                <p className="mt-1 text-xs text-gray-400">Separately <s>{inr(cq.separate)}</s> · save {pct(cq.saving)}</p>
                <p className="mt-2 flex-1 text-xs text-gray-600">{c.services.map(id => serviceById(id).name).join(' · ')}</p>
                <Button size="sm" variant="secondary" className="mt-3" onClick={() => loadCombo(c.services)}>Load into calculator</Button>
              </div>
            )
          })}
        </div>
        <p className="mt-2 text-xs text-gray-400">Loading a combo ticks its services above; the calculator then shows the custom-combo price. Quote the combo price shown on its card.</p>
      </div>
    </div>
  )
}
