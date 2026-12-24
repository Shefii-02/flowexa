import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { usePermission } from '@/store'

// the lead sources an ignored number can be limited to (keys = LeadSourceGate::SOURCES)
const SOURCE_CHIPS: [string, string][] = [['wa_chat', 'WA Chat'], ['whatsapp_cloud', 'WA Cloud'], ['instagram', 'Instagram'], ['website', 'Website chat'], ['meta_ads', 'Meta Ads'], ['flow', 'Flow Builder'], ['api', 'Lead API']]

export const CONTACT_ACTIONS: { key: string; icon: string; label: string; hint: string }[] = [
  { key: 'phone_call',    icon: '📞', label: 'Phone call',        hint: 'Dials the customer from the phone' },
  { key: 'ivr_call',      icon: '☎️', label: 'IVR call',          hint: 'Not available yet — shown greyed out' },
  { key: 'quick_message', icon: '💬', label: 'Quick message',     hint: 'Send a saved WhatsApp message in one tap' },
  { key: 'check_in',      icon: '📍', label: 'Check in (visit)',  hint: 'Staff check in at the customer’s location' },
  { key: 'quotation',     icon: '🧾', label: 'Quotation',         hint: 'Still needs the quotation permission' },
  { key: 'wa_chat',       icon: '🟢', label: 'WA Chat',           hint: 'Chat with the customer from the WA Chat number' },
  { key: 'wa_inbox',      icon: '📥', label: 'WA shared inbox',   hint: 'Open the customer’s shared-inbox conversation' },
]

/** Company-wide switches for the lead page. Today: which buttons the Contact details card shows. */
export default function LeadSettingsPage() {
  const [v, setV] = useState<Record<string, boolean> | null>(null)
  const [busy, setBusy] = useState<string | null>(null)
  const canManage = usePermission('leads.manage')
  type Ign = { id: number; number: string; label: string | null; sources: string[]; added_by: string | null; added_at: string | null }
  const [ignored, setIgnored] = useState<Ign[] | null>(null)
  const [bulk, setBulk] = useState('')
  const [pickSrc, setPickSrc] = useState<string[]>([])   // none ticked = ignore on every source
  const toggle = (list: string[], k: string) => (list.includes(k) ? list.filter((x) => x !== k) : [...list, k])
  const loadIgnored = () => api.get('/leads/ignored-numbers').then((r) => setIgnored(r.data.data ?? [])).catch(() => setIgnored([]))
  useEffect(() => { void loadIgnored() }, [])
  // one number per line, or paste many: "919876543210, Ravi (sales)" — the label is optional
  const addIgnored = async () => {
    const numbers = bulk.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const [n, ...rest] = l.split(/[,\t;]/); return { number: n.trim(), label: rest.join(' ').trim() || undefined } })
    if (!numbers.length) return toast.error('Enter at least one number.')
    try { const r = await api.post('/leads/ignored-numbers', { numbers, sources: pickSrc }); toast.success(r.data.message); setBulk(''); void loadIgnored() } catch (e) { toast.error(getError(e)) }
  }
  const setRowSources = async (r: Ign, sources: string[]) => {
    setIgnored((l) => (l ?? []).map((x) => (x.id === r.id ? { ...x, sources } : x)))
    try { await api.put(`/leads/ignored-numbers/${r.id}`, { sources }) } catch (e) { toast.error(getError(e)); void loadIgnored() }
  }
  const removeIgnored = async (id: number) => { try { await api.delete(`/leads/ignored-numbers/${id}`); void loadIgnored() } catch (e) { toast.error(getError(e)) } }

  useEffect(() => { api.get('/leads/contact-actions').then((r) => setV(r.data.data)).catch((e) => toast.error(getError(e))) }, [])

  const flip = async (key: string) => {
    if (!v) return
    const next = !v[key]
    setBusy(key); setV({ ...v, [key]: next })
    try { await api.put('/leads/contact-actions', { [key]: next }) }
    catch (e) { setV((p) => (p ? { ...p, [key]: !next } : p)); toast.error(getError(e)) }
    finally { setBusy(null) }
  }

  return (
    <div className="space-y-5 max-w-2xl">
      <div>
        <h1 className="page-title">Leads Settings</h1>
        <p className="page-sub">Choose which action buttons staff see in a lead’s “Contact details” card. Applies to everyone in the company.</p>
      </div>
      <div className="card divide-y divide-gray-100">
        <p className="px-4 py-3 text-sm font-semibold text-gray-800">Contact details — action buttons</p>
        {!v ? <div className="p-6"><Spinner /></div> : CONTACT_ACTIONS.map((a) => (
          <label key={a.key} className="flex items-center gap-3 px-4 py-3 cursor-pointer">
            <span className="text-lg w-6 text-center">{a.icon}</span>
            <span className="flex-1"><span className="block text-sm font-medium text-gray-800">{a.label}</span><span className="block text-xs text-gray-400">{a.hint}</span></span>
            <input type="checkbox" className="h-4 w-4" checked={!!v[a.key]} disabled={!canManage || busy === a.key} onChange={() => void flip(a.key)} />
          </label>
        ))}
      </div>
      <div className="card divide-y divide-gray-100">
        <div className="px-4 py-3">
          <p className="text-sm font-semibold text-gray-800">Ignored numbers</p>
          <p className="text-xs text-gray-400 mt-0.5">Chats from these numbers (for example a staff member’s own one-to-one messages) are never captured as a lead, from any source. Leads that already exist are left as they are.</p>
        </div>
        {canManage && (
          <div className="space-y-2 px-4 py-3">
            <textarea className="input w-full font-mono text-sm" rows={3} value={bulk} onChange={(e) => setBulk(e.target.value)}
              placeholder={'One per line — number, then an optional name:\n919876543210, Ravi (sales)\n98765 43210'} />
            <div>
              <p className="text-xs text-gray-500 mb-1">Ignore on which sources? <span className="text-gray-400">(none ticked = all sources)</span></p>
              <div className="flex flex-wrap gap-1.5">
                {SOURCE_CHIPS.map(([k, l]) => (
                  <button key={k} type="button" onClick={() => setPickSrc(toggle(pickSrc, k))}
                    className={`rounded-full border px-2.5 py-1 text-xs ${pickSrc.includes(k) ? 'border-brand-600 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>{l}</button>
                ))}
              </div>
            </div>
            <div className="flex items-center gap-3">
              <button type="button" className="btn-primary" onClick={() => void addIgnored()}>Add numbers</button>
              <span className="text-xs text-gray-400">9876543210, +91 98765 43210 and 919876543210 are the same number.</span>
            </div>
          </div>
        )}
        {ignored === null ? <div className="p-4"><Spinner /></div> : ignored.length === 0 ? <p className="px-4 py-3 text-sm text-gray-400">No ignored numbers.</p> : ignored.map((r) => (
          <div key={r.id} className="space-y-1.5 px-4 py-2.5 text-sm">
            <div className="flex items-center gap-3">
              <span className="font-mono text-gray-800">+{r.number}</span>
              <span className="flex-1 text-gray-500">{r.label}{r.added_by && <span className="ml-2 text-xs text-gray-300">added by {r.added_by}{r.added_at ? ` · ${new Date(r.added_at).toLocaleDateString()}` : ''}</span>}</span>
              {canManage && <button type="button" className="text-xs text-red-500 hover:underline" onClick={() => void removeIgnored(r.id)}>Remove</button>}
            </div>
            <div className="flex flex-wrap items-center gap-1.5">
              <span className="text-[11px] text-gray-400">{r.sources.length ? 'Ignored on:' : 'Ignored on all sources —'}</span>
              {SOURCE_CHIPS.map(([k, l]) => (
                <button key={k} type="button" disabled={!canManage} onClick={() => void setRowSources(r, toggle(r.sources, k))}
                  className={`rounded-full border px-2 py-0.5 text-[11px] ${r.sources.includes(k) ? 'border-brand-600 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-400'} ${canManage ? 'hover:bg-gray-50' : ''}`}>{l}</button>
              ))}
            </div>
          </div>
        ))}
      </div>
    </div>
  )
}
