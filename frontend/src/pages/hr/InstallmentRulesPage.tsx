// HR → Administration → Installment Rules: how installments count toward sales targets and incentives, the late fee, and who follows up and collects.
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { installmentApi } from '@/api'
import { api } from '@/api/client'
import { Button, Spinner } from '@/components/ui'
import { getError } from '@/utils'

function Rules() {
  const [s, setS] = useState<any>(null)
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    installmentApi.settings().then((r) => setS(r.data.data)).catch((e) => toast.error(getError(e)))
    api.get('/hr/staff-options').then((r) => setStaff((r.data.data ?? []).map((x: any) => ({ id: x.id, name: x.name })))).catch(() => {})
  }, [])
  if (!s) return <div className="card p-6 flex justify-center"><Spinner /></div>
  const set = (k: string, v: any) => setS({ ...s, [k]: v })
  const save = async () => { setBusy(true); try { const r = await installmentApi.saveSettings(s); setS(r.data.data); toast.success('Rules saved.') } catch (e) { toast.error(getError(e)) } finally { setBusy(false) } }
  return (
    <div className="card p-5 space-y-5 max-w-3xl" data-testid="installment-rules">
      <div>
        <p className="font-semibold text-gray-800">What counts toward sales targets</p>
        <div className="mt-2 space-y-2 text-sm">
          {[['collected', 'Cash collected', 'Each payment counts in the month it is paid. A 2999 course paid in 3 parts adds to three months. Incentive follows real money.'],
            ['full', 'Full value at enrolment', 'The whole amount counts when the student enrolls, even if most is still unpaid.'],
            ['first', 'First installment only', 'Only payments on the first installment count; later ones add nothing.']].map(([v, t, h]) => (
            <label key={v} className="flex gap-2 items-start"><input type="radio" className="mt-1" checked={s.target_basis === v} onChange={() => set('target_basis', v)} /><span><b>{t}</b><br /><span className="text-xs text-gray-500">{h}</span></span></label>
          ))}
        </div>
        <div className="mt-4">
          <p className="font-semibold text-gray-800 text-sm">What counts toward incentives</p>
          <p className="text-xs text-gray-500 mb-1">Can differ from the target — e.g. count the full value toward the target but pay incentive only on cash collected.</p>
          <select className="input w-72" value={s.incentive_basis} onChange={(e) => set('incentive_basis', e.target.value)}>
            <option value="same">Same as the target above</option><option value="collected">Cash collected</option><option value="full">Full value at enrolment</option><option value="first">First installment only</option>
          </select>
        </div>
        <label className="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" checked={s.category_follow_basis} onChange={(e) => set('category_follow_basis', e.target.checked)} /> Lead-category targets follow the same rule <span className="text-xs text-gray-400">(off = they keep counting the full lead value)</span></label>
      </div>

      <div>
        <p className="font-semibold text-gray-800">What do you call the paying person?</p>
        <select className="input w-48 mt-2" value={s.party_term ?? 'Customer'} onChange={(e) => set('party_term', e.target.value)}>
          {['Customer', 'Client', 'Student', 'Patient', 'Member', 'Parent'].map((t) => <option key={t}>{t}</option>)}
        </select>
        <p className="text-xs text-gray-400 mt-1">Used as the column heading on the Installments page.</p>
      </div>

      <div>
        <p className="font-semibold text-gray-800">Late fee for a missed installment</p>
        <div className="mt-2 flex flex-wrap items-end gap-3 text-sm">
          <div><label className="block text-xs text-gray-500 mb-1">Fee</label>
            <select className="input w-40" value={s.late_fee_mode} onChange={(e) => set('late_fee_mode', e.target.value)}><option value="none">No late fee</option><option value="fixed">Fixed amount</option><option value="percent">% of installment</option></select></div>
          {s.late_fee_mode !== 'none' && <>
            <div><label className="block text-xs text-gray-500 mb-1">{s.late_fee_mode === 'percent' ? 'Percent' : 'Amount (₹)'}</label><input type="number" min={0} className="input w-28" value={s.late_fee_value} onChange={(e) => set('late_fee_value', e.target.value)} /></div>
            <div><label className="block text-xs text-gray-500 mb-1">After how many days late</label><input type="number" min={0} className="input w-28" value={s.late_fee_grace_days} onChange={(e) => set('late_fee_grace_days', e.target.value)} /></div>
            <label className="flex items-center gap-2 pb-2"><input type="checkbox" checked={s.late_fee_counts_for_target} onChange={(e) => set('late_fee_counts_for_target', e.target.checked)} /> A collected late fee also counts toward the target</label>
          </>}
        </div>
      </div>

      <div>
        <p className="font-semibold text-gray-800">Who follows up and collects</p>
        <div className="mt-2 space-y-2 text-sm">
          {[['owner_hr', 'Lead owner — HR can step in', 'The staff member who owns the lead; HR (and anyone it is assigned to) can too.'],
            ['owner', 'Lead owner only', 'Only the owner (or the person an installment is assigned to) follows up.'],
            ['collector', 'A collections person', 'One chosen person handles all installments; the owner only sees the status.']].map(([v, t, h]) => (
            <label key={v} className="flex gap-2 items-start"><input type="radio" className="mt-1" checked={s.followup_mode === v} onChange={() => set('followup_mode', v)} /><span><b>{t}</b><br /><span className="text-xs text-gray-500">{h}</span></span></label>
          ))}
          {s.followup_mode === 'collector' && (
            <select className="input w-64" value={s.collector_user_id ?? ''} onChange={(e) => set('collector_user_id', e.target.value ? +e.target.value : null)}><option value="">Choose the person…</option>{staff.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select>
          )}
          <p className="text-xs text-gray-400">Any installment can also be assigned to a specific person from the lead page. Only HR can edit, waive or reverse payments.</p>
        </div>
      </div>
      <div className="flex gap-2"><Button onClick={save} loading={busy}>Save rules</Button></div>
    </div>
  )
}

export default function InstallmentRulesPage() {
  return (
    <div className="space-y-5">
      <div>
        <h1 className="page-title">Installment rules</h1>
        <p className="page-sub">How installment payments count toward targets and incentives, late fees, and who chases and collects. Only the company owner or an HR manager can change these.</p>
      </div>
      <Rules />
    </div>
  )
}
