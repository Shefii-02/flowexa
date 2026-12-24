// "What does a tap on this button mean?" — shared by the tree editor and the canvas editor so both behave the same.
//   Don't capture · Capture as a LEAD (one or several lead categories) · Not an enquiry (technical issue, complaint …) → kept in Lead Review (Held),
//   where it can still be moved to Leads.
import { useEffect, useState } from 'react'

export type CaptureMode = '' | 'lead' | 'other'
export interface CaptureValue { capture_mode: CaptureMode; lead_categories: string[]; capture_topic: string }

export const OTHER_TOPICS: [string, string][] = [['technical', 'Technical issue'], ['complaint', 'Complaint'], ['billing', 'Billing'], ['existing_customer', 'Existing customer'], ['other', 'Something else']]

/** The editor's fields from a saved node (older nodes with one lead_category read as "lead"). */
export const captureFromNode = (n: any): CaptureValue => ({
  capture_mode: (n?.capture_mode || (n?.lead_category ? 'lead' : '')) as CaptureMode,
  lead_categories: (n?.lead_categories?.length ? n.lead_categories : n?.lead_category ? [n.lead_category] : []) as string[],
  capture_topic: n?.capture_topic || 'technical',
})

/** What to send to the API (lead_category stays the first category — reports and older flows read that one). */
export const capturePayload = (f: Partial<CaptureValue> & { lead_category?: string }) => {
  const mode = f.capture_mode || ''
  const cats = (f.lead_categories ?? []).map((c) => c.trim()).filter(Boolean)
  if (mode === 'other') return { capture_mode: 'other', capture_topic: f.capture_topic || 'other', lead_categories: [], lead_category: null }
  if (mode === 'lead' && cats.length) return { capture_mode: 'lead', capture_topic: null, lead_categories: cats, lead_category: cats[0] }
  return { capture_mode: null, capture_topic: null, lead_categories: [], lead_category: null }
}

export default function FlowCaptureFields({ value, onChange }: { value: CaptureValue; onChange: (v: CaptureValue) => void }) {
  const [known, setKnown] = useState<string[]>([])
  const [typed, setTyped] = useState('')
  useEffect(() => { import('@/api').then(({ leadCategoryApi }: any) => leadCategoryApi?.list({}).then((r: any) => setKnown((r.data.categories || []).map((c: any) => c.name))).catch(() => setKnown([]))) }, [])
  const set = (patch: Partial<CaptureValue>) => onChange({ ...value, ...patch })
  const toggle = (c: string) => set({ lead_categories: value.lead_categories.includes(c) ? value.lead_categories.filter((x) => x !== c) : [...value.lead_categories, c] })
  const addTyped = () => { const t = typed.trim(); if (t && !value.lead_categories.includes(t)) set({ lead_categories: [...value.lead_categories, t] }); setTyped('') }
  const options = [...new Set([...known, ...value.lead_categories])]
  const card = (mode: CaptureMode, title: string, hint: string) => (
    <label className={`flex cursor-pointer items-start gap-2 rounded-lg border p-2.5 text-sm ${value.capture_mode === mode ? 'border-brand-500 bg-brand-50' : 'border-gray-200 hover:bg-gray-50'}`}>
      <input type="radio" className="mt-0.5" checked={value.capture_mode === mode} onChange={() => set({ capture_mode: mode })} />
      <span><b className="text-gray-800">{title}</b><span className="block text-xs text-gray-500">{hint}</span></span>
    </label>
  )
  return (
    <div className="space-y-2" data-testid="flow-capture">
      <label className="label">When the customer taps this <span className="text-xs text-gray-400">(capture)</span></label>
      <div className="grid gap-2">
        {card('', 'Nothing', 'Just continue the chat — no lead is made.')}
        {card('lead', 'Capture as a lead', 'An enquiry or admission: the customer becomes a lead in the categories you pick.')}
        {card('other', 'Not an enquiry — keep for review', 'A technical issue, complaint … It is NOT made a lead: it waits in Lead Review (Held) under its type, where it can be moved to Leads.')}
      </div>
      {value.capture_mode === 'lead' && (
        <div className="rounded-lg border border-gray-200 p-2.5 space-y-2">
          <p className="text-xs text-gray-500">Lead categories <span className="text-gray-400">(pick one or more — the first is the main one)</span></p>
          <div className="flex flex-wrap gap-1.5">
            {options.map((c) => { const on = value.lead_categories.includes(c); return (
              <button key={c} type="button" onClick={() => toggle(c)} className={`rounded-full border px-2.5 py-1 text-xs ${on ? 'border-brand-600 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{on && value.lead_categories[0] === c ? '★ ' : ''}{c}</button>
            ) })}
            {options.length === 0 && <span className="text-xs text-gray-400">No categories yet — type one below.</span>}
          </div>
          <div className="flex gap-2">
            <input className="form-control flex-1" placeholder="Add another category…" value={typed} onChange={(e) => setTyped(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addTyped() } }} />
            <button type="button" className="rounded-lg border border-gray-300 px-3 text-sm hover:bg-gray-50" onClick={addTyped}>Add</button>
          </div>
          {value.lead_categories.length === 0 && <p className="text-[11px] text-amber-600">Pick at least one category, or choose “Nothing”.</p>}
        </div>
      )}
      {value.capture_mode === 'other' && (
        <div className="rounded-lg border border-gray-200 p-2.5">
          <label className="text-xs text-gray-500">What kind of conversation is it?
            <select className="form-control mt-1" value={value.capture_topic} onChange={(e) => set({ capture_topic: e.target.value })}>
              {OTHER_TOPICS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
            </select>
          </label>
        </div>
      )}
    </div>
  )
}

/** An extra card: instead of being a button / list row of its parent, this node is sent as its own message right after the parent's message. */
export function SendWithParentToggle({ value, onChange }: { value: boolean; onChange: (v: boolean) => void }) {
  return (
    <label className={`flex cursor-pointer items-start gap-2 rounded-lg border p-2.5 text-sm ${value ? 'border-brand-500 bg-brand-50' : 'border-gray-200 hover:bg-gray-50'}`} data-testid="send-with-parent">
      <input type="checkbox" className="mt-0.5" checked={value} onChange={(e) => onChange(e.target.checked)} />
      <span><b className="text-gray-800">Send automatically after the parent’s message</b>
        <span className="block text-xs text-gray-500">An extra card, not a button: the bot sends this message (with its own buttons / list) right after the parent’s, one by one. A parent can send up to 3.</span></span>
    </label>
  )
}
