import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { usePermission } from '@/store'

type Rules = { verify_converted: boolean; verify_closed: boolean; verify_deleted: boolean; held_discard_approval: boolean; cover_mode: 'date' | 'datetime' }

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
  const row = (key: 'verify_converted' | 'verify_closed' | 'verify_deleted' | 'held_discard_approval', icon: string, label: string, hint: string) => (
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
        {row('held_discard_approval', '🛂', 'Approval for held-lead discards', 'On: when staff mark a held contact “not a lead” it is only a request until a manager approves it (Lead Review (Held)). Off: it is discarded straight away.')}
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

export default function LeadRulesPage() {
  return (
    <div className="space-y-5 max-w-2xl">
      <div>
        <h1 className="page-title">Verification &amp; follow-up cover</h1>
        <p className="page-sub">Whether converted, closed and deleted leads need verifying, and how Follow-up Cover works. Applies to everyone in the company.</p>
      </div>
      <LeadRulesSetup />
    </div>
  )
}
