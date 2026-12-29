// Leads Settings: the switches for approved admissions (targets + incentives) and for temporary cover (leave / absence). One place, company-wide.
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { leadHandoverApi, type ActiveHandover } from '@/api'
import { Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import { usePermission } from '@/store'
import { reloadLeadRules } from '@/lib/useLeadRules'

type Rules = { count_approved_only: boolean; count_approved_since: string | null; handover_recall: 'auto' | 'manual' | 'approval'; recall_time: string; leave_new_leads: 'rules' | 'cover'; leave_extend_allowed: boolean; reassign_permission: 'manage' | 'admin'; handover_notify_admin: boolean; cover_approval: 'none' | 'required'; switch_approval: 'none' | 'required'; show_lead_cost: boolean; show_deal_value: boolean; show_purchase_amount: boolean; lost_returns_to_same_staff: boolean; require_item_on_enroll: boolean; leave_distribution: 'manual' | 'even' | 'least_loaded'; leave_return: 'restore' | 'keep' | 'ask' }

export default function AdmissionHandoverSettings() {
  const canManage = usePermission('leads.manage')
  const [r, setR] = useState<Rules | null>(null)
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)

  const [waiting, setWaiting] = useState<ActiveHandover[]>([])
  const loadWaiting = useCallback(() => { leadHandoverApi.active({ status: 'to_decide' }).then((x) => setWaiting(x.data.handovers)).catch(() => undefined) }, [])
  useEffect(loadWaiting, [loadWaiting])
  const decide = async (id: number, choice: 'restore' | 'keep') => {
    try { await leadHandoverApi.decide(id, choice); toast.success(choice === 'restore' ? 'Handed back' : 'Kept with the cover'); loadWaiting() } catch (e) { toast.error(getError(e)) }
  }

  const load = useCallback(() => { setErr(''); api.get('/leads/rules').then((x) => setR(x.data.data)).catch((e) => setErr(getError(e))) }, [])
  useEffect(load, [load])

  const save = async (patch: Partial<Pick<Rules, 'count_approved_only' | 'handover_recall' | 'leave_distribution' | 'leave_return' | 'recall_time' | 'leave_new_leads' | 'leave_extend_allowed' | 'reassign_permission' | 'handover_notify_admin' | 'cover_approval' | 'switch_approval' | 'show_lead_cost' | 'show_deal_value' | 'show_purchase_amount' | 'lost_returns_to_same_staff' | 'require_item_on_enroll'>>) => {
    setBusy(true)
    try { const x = await api.put('/leads/rules', patch); setR(x.data.data); void reloadLeadRules(); toast.success('Saved') }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!r) return <div className="card p-6">{err ? <span className="text-sm text-red-600">Could not load: {err} <button type="button" className="ml-2 underline" onClick={load}>Retry</button></span> : <Spinner />}</div>
  return (
    <>
      <div className="card divide-y divide-gray-100">
        <p className="px-4 py-3 text-sm font-semibold text-gray-800">Admissions, targets &amp; incentives</p>
        <label className="flex items-start gap-3 px-4 py-3 cursor-pointer">
          <span className="text-lg w-6 text-center">✅</span>
          <span className="flex-1">
            <span className="block text-sm font-medium text-gray-800">Count only approved admissions</span>
            <span className="block text-xs text-gray-400">
              On: an admission counts toward targets, dashboards and reports once it is approved in <Link to="/crm/leads/verification" className="text-brand-600 hover:underline">Verify Leads</Link>,
              and its incentive is created at that moment. Rejecting or taking the approval back withdraws a pending incentive. Off (default): every conversion counts at once.
            </span>
            <span className="block text-xs text-gray-400 mt-1">
              Admissions converted before you switch it on keep counting as they did. Switching it off pays every incentive that was on hold. Incentives from instalment payments are not held back.
            </span>
            {r.count_approved_only && r.count_approved_since && <span className="mt-1 inline-block rounded bg-green-50 px-2 py-0.5 text-[11px] text-green-700">Counting approved admissions only since {fmt.date(r.count_approved_since as any)}</span>}
          </span>
          <input type="checkbox" className="h-4 w-4 mt-1" checked={r.count_approved_only} disabled={!canManage || busy} onChange={(e) => void save({ count_approved_only: e.target.checked })} />
        </label>
      </div>

      <div className="card divide-y divide-gray-100">
        <p className="px-4 py-3 text-sm font-semibold text-gray-800">Temporary cover — leave &amp; absence</p>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">↩️</span>
          <span className="flex-1">
            <span className="block text-sm font-medium text-gray-800">When a temporary cover ends</span>
            <span className="block text-xs text-gray-400">
              Automatically: the day after its last day, the open follow-ups go back to the person who held the lead. After admin approval: it waits in the list below for a decision. Manually: a manager presses “Hand back” in
              {' '}<Link to="/crm/leads/follow-up-cover" className="text-brand-600 hover:underline">Follow-up cover</Link> or on the lead. Covers are started from there, from a lead’s Handover card, or from an approved leave.
            </span>
          </span>
          <select className="input w-44" disabled={!canManage || busy} value={r.handover_recall} onChange={(e) => void save({ handover_recall: e.target.value as Rules['handover_recall'] })}>
            <option value="auto">Automatically</option><option value="manual">Manually</option><option value="approval">After admin approval</option>
          </select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🧑‍🤝‍🧑</span>
          <span className="flex-1">
            <span className="block text-sm font-medium text-gray-800">When someone goes on leave</span>
            <span className="block text-xs text-gray-400">Manually: a manager picks the cover. Evenly / least loaded: their open leads are covered temporarily by staff who are present, until the leave ends. The original owner never changes.</span>
          </span>
          <select className="input w-44" disabled={!canManage || busy} value={r.leave_distribution} onChange={(e) => void save({ leave_distribution: e.target.value as Rules['leave_distribution'] })}>
            <option value="manual">Manually</option><option value="even">Spread evenly</option><option value="least_loaded">To the least loaded</option>
          </select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🔁</span>
          <span className="flex-1">
            <span className="block text-sm font-medium text-gray-800">When the person returns</span>
            <span className="block text-xs text-gray-400">Restore: follow-ups go back. Keep: they stay with the cover (the owner and their credit are untouched). Ask: you decide per lead below. Applies when a cover ends automatically.</span>
          </span>
          <select className="input w-44" disabled={!canManage || busy} value={r.leave_return} onChange={(e) => void save({ leave_return: e.target.value as Rules['leave_return'] })}>
            <option value="restore">Restore</option><option value="keep">Keep with the cover</option><option value="ask">Ask me</option>
          </select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">📝</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Temporary assignments need approval</span><span className="block text-xs text-gray-400">Required: when anyone but the company owner assigns or reassigns a lead temporarily, nothing moves until the owner approves it in <Link to="/crm/leads/temporary-assignments" className="text-brand-600 hover:underline">Temporary assignments</Link>. Automatic leave cover is not held up.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.cover_approval} onChange={(e) => void save({ cover_approval: e.target.value as Rules['cover_approval'] })}><option value="none">Not needed</option><option value="required">Owner approves</option></select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🔁</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Switch leads need approval</span><span className="block text-xs text-gray-400">Manager approves: a staff member's switch request waits in <Link to="/crm/leads/switch-requests" className="text-brand-600 hover:underline">Switch Requests</Link> until a manager approves it. Not needed: the leads move to the colleague at once (still logged on the lead, with the reason).</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.switch_approval} onChange={(e) => void save({ switch_approval: e.target.value as Rules['switch_approval'] })}><option value="required">Manager approves</option><option value="none">Not needed (auto)</option></select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🎓</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Product / service required to convert</span><span className="block text-xs text-gray-400">On: a lead cannot be enrolled until its product / service is chosen (the deal value then starts from the listed price). Off: it can be enrolled without one.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.require_item_on_enroll ? 'on' : 'off'} onChange={(e) => void save({ require_item_on_enroll: e.target.value === 'on' })}><option value="on">Required</option><option value="off">Optional</option></select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">↩️</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Returning customer after a lost lead</span><span className="block text-xs text-gray-400">When a customer whose earlier lead was marked <b>Lost</b> (a doubt, a slip) comes back, the new lead goes straight to the <b>same staff member</b> — no routing rules, staff pool, working hours or lead limit are asked. Off: the normal assignment rules pick someone. If that person has left, the rules pick as usual.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.lost_returns_to_same_staff ? 'same' : 'rules'} onChange={(e) => void save({ lost_returns_to_same_staff: e.target.value === 'same' })}><option value="same">Same staff member</option><option value="rules">Follow the rules</option></select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🏷️</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Deal value field</span><span className="block text-xs text-gray-400">The product / service cost — it starts from the listed price at conversion. Show it on conversion, lead edit and the sales lists, or hide it (the listed price is then used as the deal value).</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.show_deal_value ? 'show' : 'hide'} onChange={(e) => void save({ show_deal_value: e.target.value === 'show' })}><option value="show">Show</option><option value="hide">Hide</option></select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🧾</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Purchase amount field</span><span className="block text-xs text-gray-400">What the customer pays: the whole price for a one-time purchase, the <b>first payment</b> for installments (it marks installment #1 as paid). Show it at conversion and on the lead and sales lists, or hide it.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.show_purchase_amount ? 'show' : 'hide'} onChange={(e) => void save({ show_purchase_amount: e.target.value === 'show' })}><option value="show">Show</option><option value="hide">Hide</option></select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">💸</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Lead cost field</span><span className="block text-xs text-gray-400">“Lead cost” is what a lead cost to get — ad spend, a purchased list, an agent fee. It feeds cost per converted lead. Show it on conversion, lead edit and verification, or hide it everywhere if you don’t track it.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.show_lead_cost ? 'show' : 'hide'} onChange={(e) => void save({ show_lead_cost: e.target.value === 'show' })}><option value="show">Show</option><option value="hide">Hide</option></select>
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">⏰</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Automatic recall time</span><span className="block text-xs text-gray-400">Due covers are recalled once this time of day has passed. Empty: at the next hourly check.</span></span>
          <input type="time" className="input w-32" disabled={!canManage || busy} value={r.recall_time} onChange={(e) => void save({ recall_time: e.target.value })} />
        </div>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🆕</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">New leads while someone is on leave</span><span className="block text-xs text-gray-400">Normal rules: the assignment rules decide. To the cover: a lead picked for a person on leave goes to whoever covers them.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.leave_new_leads} onChange={(e) => void save({ leave_new_leads: e.target.value as Rules['leave_new_leads'] })}><option value="rules">Normal rules</option><option value="cover">To the cover</option></select>
        </div>
        <label className="flex items-start gap-3 px-4 py-3 cursor-pointer">
          <span className="text-lg w-6 text-center">📅</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Extend a cover when the leave is extended</span><span className="block text-xs text-gray-400">An approved leave that carries on from a cover’s last day moves its end date. A cover is never shortened.</span></span>
          <input type="checkbox" className="h-4 w-4 mt-1" checked={r.leave_extend_allowed} disabled={!canManage || busy} onChange={(e) => void save({ leave_extend_allowed: e.target.checked })} />
        </label>
        <div className="flex items-start gap-3 px-4 py-3">
          <span className="text-lg w-6 text-center">🔐</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Who can reassign a cover</span><span className="block text-xs text-gray-400">Anyone who manages leads, or only the company owner. Recalling and extending stay with anyone who manages leads.</span></span>
          <select className="input w-44" disabled={!canManage || busy} value={r.reassign_permission} onChange={(e) => void save({ reassign_permission: e.target.value as Rules['reassign_permission'] })}><option value="manage">Lead managers</option><option value="admin">Company owner only</option></select>
        </div>
        <label className="flex items-start gap-3 px-4 py-3 cursor-pointer">
          <span className="text-lg w-6 text-center">🔔</span>
          <span className="flex-1"><span className="block text-sm font-medium text-gray-800">Tell the company owner</span><span className="block text-xs text-gray-400">When a cover starts, is handed on or is recalled. The original owner and the cover are always told.</span></span>
          <input type="checkbox" className="h-4 w-4 mt-1" checked={r.handover_notify_admin} disabled={!canManage || busy} onChange={(e) => void save({ handover_notify_admin: e.target.checked })} />
        </label>
        {waiting.length > 0 && (
          <div className="px-4 py-3">
            <p className="text-xs font-semibold text-gray-700 mb-1">Waiting for your decision ({waiting.length})</p>
            <ul className="space-y-1">{waiting.map((h) => (
              <li key={h.id} className="flex items-center gap-2 text-xs text-gray-600">
                <span className="flex-1">{h.lead_name} — {h.original_owner?.name ?? '—'} ⇄ {h.to?.name ?? '—'}</span>
                {canManage && <><button type="button" className="text-brand-600 hover:underline" onClick={() => void decide(h.id, 'restore')}>Restore</button><button type="button" className="text-gray-500 hover:underline" onClick={() => void decide(h.id, 'keep')}>Keep</button></>}
              </li>))}</ul>
          </div>
        )}
      </div>
    </>
  )
}
