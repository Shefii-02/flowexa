import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { usePermission } from '@/store'

export const CONTACT_ACTIONS: { key: string; icon: string; label: string; hint: string }[] = [
  { key: 'phone_call',    icon: '📞', label: 'Phone call',        hint: 'Dials the customer from the phone' },
  { key: 'ivr_call',      icon: '☎️', label: 'IVR call',          hint: 'Not available yet — shown greyed out' },
  { key: 'quick_message', icon: '💬', label: 'Quick message',     hint: 'Send a saved WhatsApp message in one tap' },
  { key: 'check_in',      icon: '📍', label: 'Check in (visit)',  hint: 'Staff check in at the customer’s location' },
  { key: 'quotation',     icon: '🧾', label: 'Quotation',         hint: 'Still needs the quotation permission' },
  { key: 'wa_chat',       icon: '🟢', label: 'WA Chat',           hint: 'Chat with the customer from the WA Chat number' },
  { key: 'wa_inbox',      icon: '📥', label: 'WA shared inbox',   hint: 'Open the customer’s shared-inbox conversation' },
]

type Rules = { verify_converted: boolean; verify_closed: boolean; verify_deleted: boolean; cover_mode: 'date' | 'datetime' }

/** Verification (converted · closed · deleted) needed or not, and how Follow-up Cover works. Switching a verification OFF approves what is waiting. */
function LeadRulesSetup() {
  const canManage = usePermission('leads.manage')
  const [r, setR] = useState<Rules | null>(null)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')   // a failed load shows a message + Retry instead of a spinner that never ends
  const load = () => { setErr(''); api.get('/leads/rules').then((x) => setR(x.data.data)).catch((e) => setErr(getError(e))) }
  useEffect(load, [])
  const save = async (patch: Partial<Rules>) => {
    if (!r) return
    const prev = r; setR({ ...r, ...patch }); setBusy(true)
    try { const x = await api.put('/leads/rules', patch); setR(x.data.data) } catch (e) { setR(prev); toast.error(getError(e)) } finally { setBusy(false) }
  }
  const row = (key: 'verify_converted' | 'verify_closed' | 'verify_deleted', icon: string, label: string, hint: string) => (
    <label key={key} className="flex items-center gap-3 px-4 py-3 cursor-pointer">
      <span className="text-lg w-6 text-center">{icon}</span>
      <span className="flex-1"><span className="block text-sm font-medium text-gray-800">{label}</span><span className="block text-xs text-gray-400">{hint}</span></span>
      <input type="checkbox" className="h-4 w-4" checked={!!r?.[key]} disabled={!canManage || busy} onChange={(e) => void save({ [key]: e.target.checked } as Partial<Rules>)} />
    </label>
  )
  return (
    <div className="card divide-y divide-gray-100">
      <p className="px-4 py-3 text-sm font-semibold text-gray-800">Verification &amp; follow-up cover</p>
      {!r ? (err ? <div className="p-4 text-sm text-red-600">Could not load these settings: {err} <button type="button" className="ml-2 underline" onClick={load}>Retry</button></div> : <div className="p-6"><Spinner /></div>) : <>
        {row('verify_converted', '🏆', 'Verify converted / enrolled leads', 'On: a converted lead waits in Verify Leads. Off: it is approved automatically (and the ones already waiting are approved now).')}
        {row('verify_closed', '❌', 'Verify closed / lost leads', 'On: a closed lead waits in Verify Leads. Off: it is approved automatically (and the ones already waiting are approved now).')}
        {row('verify_deleted', '🗑️', 'Verify deleted leads', 'On: a deleted lead must be verified (Deleted Leads page) before it can be deleted permanently. Off: no verification.')}
        <div className="flex items-center gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🔄</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Follow-up cover works on</span><span className="block text-xs text-gray-400">Date only: the whole day. Date &amp; time: also pick a time of day, and each follow-up shows its time.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.cover_mode} onChange={(e) => void save({ cover_mode: e.target.value as Rules['cover_mode'] })}>
            <option value="datetime">Date &amp; time</option><option value="date">Date only</option>
          </select>
        </div>
      </>}
      <LeadRulesSetup />
    </div>
  )
}

/** Company-wide switches for the lead page. Today: which buttons the Contact details card shows. */
export default function LeadSettingsPage() {
  const [v, setV] = useState<Record<string, boolean> | null>(null)
  const [busy, setBusy] = useState<string | null>(null)
  const canManage = usePermission('leads.manage')
  const [loadErr, setLoadErr] = useState('')
  const loadActions = () => { setLoadErr(''); api.get('/leads/contact-actions').then((r) => setV(r.data.data)).catch((e) => setLoadErr(getError(e))) }
  useEffect(loadActions, [])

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
        {!v ? (loadErr ? <div className="p-4 text-sm text-red-600">Could not load: {loadErr} <button type="button" className="ml-2 underline" onClick={loadActions}>Retry</button></div> : <div className="p-6"><Spinner /></div>) : CONTACT_ACTIONS.map((a) => (
          <label key={a.key} className="flex items-center gap-3 px-4 py-3 cursor-pointer">
            <span className="text-lg w-6 text-center">{a.icon}</span>
            <span className="flex-1"><span className="block text-sm font-medium text-gray-800">{a.label}</span><span className="block text-xs text-gray-400">{a.hint}</span></span>
            <input type="checkbox" className="h-4 w-4" checked={!!v[a.key]} disabled={!canManage || busy === a.key} onChange={() => void flip(a.key)} />
          </label>
        ))}
      </div>
      <LeadRulesSetup />
    </div>
  )
}
