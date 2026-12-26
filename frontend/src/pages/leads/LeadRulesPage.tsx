import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { leadSwitchApi } from '@/api'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { usePermission } from '@/store'

type Rules = { count_approved_only: boolean; verify_converted: boolean; verify_closed: boolean; verify_deleted: boolean; held_discard_approval: boolean; held_auto_assign: boolean; held_staff_ids: number[]; cover_mode: 'date' | 'datetime'; handover_recall: 'auto' | 'manual' }

/** Verification (converted · closed · deleted) needed or not, and how Follow-up Cover works. Switching a verification OFF approves what is waiting. */
function LeadRulesSetup() {
  const canManage = usePermission('leads.manage')
  const [r, setR] = useState<Rules | null>(null)
  const [busy, setBusy] = useState(false)
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])   // who can be given held contacts
  const [err, setErr] = useState('')   // a failed load shows a message + Retry instead of a spinner that never ends
  const load = () => { setErr(''); api.get('/leads/rules').then((x) => setR(x.data.data)).catch((e) => setErr(getError(e))) }
  useEffect(load, [])
  useEffect(() => { leadSwitchApi.targets().then((x) => setStaff(x.data.data ?? [])).catch(() => setStaff([])) }, [])
  const save = async (patch: Partial<Rules>) => {
    if (!r) return
    const prev = r; setR({ ...r, ...patch }); setBusy(true)
    try { const x = await api.put('/leads/rules', patch); setR(x.data.data) } catch (e) { setR(prev); toast.error(getError(e)) } finally { setBusy(false) }
  }
  const row = (key: 'verify_converted' | 'verify_closed' | 'verify_deleted' | 'held_discard_approval' | 'held_auto_assign' | 'count_approved_only', icon: string, label: string, hint: string) => (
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
        {row('count_approved_only', '✅', 'Count only approved admissions', 'On: an admission counts toward targets, dashboards and daily reports once it is approved in Verify Leads, and its incentive is created at that moment (rejecting or taking the approval back withdraws a pending incentive). Off (default): every conversion counts at once. Admissions converted before you switch this on keep counting as they did. Turning it off pays every incentive that was on hold. Incentives that come from instalment payments are not held back by this setting.')}
        {row('verify_deleted', '🗑️', 'Verify deleted leads', 'On: a deleted lead must be verified (Deleted Leads page) before it can be deleted permanently. Off: no verification.')}
        {row('held_auto_assign', '🤝', 'Auto-assign held contacts to staff', 'On: a new held contact goes to the staff member who ALREADY has that customer (same number in any spelling — 91, +91 or without — and any source), otherwise round robin. They check it: Move to lead, or close it as Solved / not a lead (no lead is made, so lead and lost counts are untouched). Off: a team head hands them out.')}
        {r.held_auto_assign && staff.length > 0 && (
          <div className="px-4 py-3 space-y-2">
            <p className="text-xs text-gray-500">Who can be given new held contacts <span className="text-gray-400">(none ticked = everyone who works leads)</span></p>
            <div className="flex flex-wrap gap-1.5">
              {staff.map((u) => { const on = r.held_staff_ids.includes(u.id); return (
                <button key={u.id} type="button" disabled={!canManage || busy} onClick={() => void save({ held_staff_ids: on ? r.held_staff_ids.filter((i) => i !== u.id) : [...r.held_staff_ids, u.id] })}
                  className={`rounded-full border px-2.5 py-1 text-xs ${on ? 'border-brand-600 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{u.name}</button>) })}
            </div>
          </div>
        )}
        {row('held_discard_approval', '🛂', 'Approval for held-lead discards', 'On: when staff mark a held contact “not a lead” it is only a request until a manager approves it (Lead Review (Held)). Off: it is discarded straight away.')}
        <div className="flex items-center gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🔄</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Follow-up cover works on</span><span className="block text-xs text-gray-400">Date only: the whole day. Date &amp; time: also pick a time of day, and each follow-up shows its time.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.cover_mode} onChange={(e) => void save({ cover_mode: e.target.value as Rules['cover_mode'] })}>
            <option value="datetime">Date &amp; time</option><option value="date">Date only</option>
          </select>
        </div>
        <div className="flex items-center gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">↩️</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Temporary cover ends</span><span className="block text-xs text-gray-400">Automatically: the day after its last day, open follow-ups go back to the original owner. Manually: a manager presses “Hand back”.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.handover_recall ?? 'auto'} onChange={(e) => void save({ handover_recall: e.target.value as Rules['handover_recall'] })}>
            <option value="auto">Automatically</option><option value="manual">Manually</option>
          </select>
        </div>
      </>}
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
