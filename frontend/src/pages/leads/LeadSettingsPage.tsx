import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { usePermission } from '@/store'
import AdmissionHandoverSettings from './components/AdmissionHandoverSettings'
import IncentiveCommissionTab from './components/incentive/IncentiveCommissionTab'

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
  const [tab, setTab] = useState<'general' | 'incentive'>('general')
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
    <div className={`space-y-5 ${tab === 'incentive' ? 'max-w-6xl' : 'max-w-2xl'}`}>
      <div>
        <h1 className="page-title">Leads Settings</h1>
        <p className="page-sub">Company-wide switches for the lead pages: how admissions count toward targets and incentives, how temporary cover ends, and which action buttons staff see. Applies to everyone in the company.</p>
      </div>
      <div className="flex gap-1 border-b border-gray-200">
        {([['general', 'General'], ['incentive', 'Incentive & Commission']] as const).map(([k, l]) => <button key={k} type="button" onClick={() => setTab(k)} className={`px-3 py-1.5 text-sm -mb-px border-b-2 ${tab === k ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>{l}</button>)}
      </div>
      {tab === 'incentive' ? <IncentiveCommissionTab /> : <>
      <AdmissionHandoverSettings />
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
      </>}
    </div>
  )
}
