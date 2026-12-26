// Incentive & Commission Settings: every change is published as a NEW policy version — earlier ledger entries keep the version they were made under.
import { useEffect, useMemo, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { payoutApi, type PayoutPolicy } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import { usePermission } from '@/store'

type Cfg = Record<string, any>
type Course = { id: number; title: string }
const ROLE_LABEL: Record<string, string> = { owner: 'Original lead owner', follow_up: 'Follow-up staff', closer: 'Admission closer', receiver: 'Payment receiver' }
const MODE: Record<string, string> = { points: 'A — Incentive points only', commission: 'B — Commission only', both: 'C — Points + commission', off: 'Off (the old per-sale incentive keeps working)' }

const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v))
const Row = ({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) => (
  <div className="flex items-start gap-3 px-4 py-3"><span className="flex-1"><span className="block text-sm font-medium text-gray-800">{label}</span>{hint && <span className="block text-xs text-gray-400">{hint}</span>}</span>{children}</div>
)
const Section = ({ title, children }: { title: string; children: React.ReactNode }) => <div className="card divide-y divide-gray-100"><p className="px-4 py-3 text-sm font-semibold text-gray-800">{title}</p>{children}</div>

export default function PolicySettings() {
  const canManage = usePermission('leads.manage')
  const [data, setData] = useState<{ current: PayoutPolicy | null; history: PayoutPolicy[]; defaults: Cfg } | null>(null)
  const [c, setC] = useState<Cfg | null>(null)
  const [courses, setCourses] = useState<Course[]>([])
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')

  const load = () => payoutApi.policy().then((r) => { setData(r.data); setC(clone({ ...r.data.defaults, ...(r.data.current ?? {}) })) }).catch((e) => setErr(getError(e)))
  useEffect(() => { void load() }, [])
  useEffect(() => { api.get('/listings', { params: { per_page: 200 } }).then((r) => setCourses((r.data.data ?? r.data.listings ?? []).map((l: any) => ({ id: l.id, title: l.title })))).catch(() => undefined) }, [])

  const set = (path: string, v: unknown) => setC((p) => { const n = clone(p!); const k = path.split('.'); let o: any = n; k.slice(0, -1).forEach((x) => { o[x] ??= {}; o = o[x] }); o[k[k.length - 1]] = v; return n })
  const total = useMemo(() => c ? ['owner', 'follow_up', 'closer', 'receiver'].reduce((a, r) => a + Number(c.shares?.[r] ?? 0), 0) : 0, [c])
  if (!c || !data) return <div className="card p-6">{err ? <span className="text-sm text-red-600">{err}</span> : <Spinner />}</div>

  const mode = c.points_enabled && c.commission_enabled ? 'both' : c.points_enabled ? 'points' : c.commission_enabled ? 'commission' : 'off'
  const save = async () => {
    if (Math.abs(total - 100) > 0.0005) { toast.error(`The shares add up to ${total}% — they must be exactly 100%.`); return }
    setBusy(true)
    try { await payoutApi.publish({ ...c, effective_from: c.effective_from }); toast.success('Saved as a new policy version'); await load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const num = (path: string, w = 'w-24') => <input type="number" min={0} step="any" className={`input ${w}`} disabled={!canManage} value={c[path.split('.')[0]]?.[path.split('.')[1]] ?? ''} onChange={(e) => set(path, e.target.value === '' ? 0 : Number(e.target.value))} />
  const check = (path: string) => { const k = path.split('.'); const v = k.reduce((o: any, x) => o?.[x], c); return <input type="checkbox" className="h-4 w-4 mt-1" disabled={!canManage} checked={!!v} onChange={(e) => set(path, e.target.checked)} /> }
  const ruleEditor = (kind: 'course_rules' | 'staff_rules') => {
    const rules = c.commission[kind] ?? {}
    return (
      <div className="px-4 py-3 space-y-2">
        {Object.entries<any>(rules).map(([id, r]) => (
          <div key={id} className="flex items-center gap-2 text-sm">
            <span className="flex-1">{kind === 'course_rules' ? courses.find((x) => String(x.id) === id)?.title ?? `Course #${id}` : `Staff #${id}`}</span>
            <input type="number" min={0} max={100} className="input w-20" placeholder="%" value={r.percent ?? ''} disabled={!canManage} onChange={(e) => set(`commission.${kind}.${id}`, { ...r, percent: e.target.value === '' ? undefined : Number(e.target.value) })} />
            {kind === 'course_rules' && <input type="number" min={0} className="input w-24" placeholder="fixed ₹" value={r.fixed ?? ''} disabled={!canManage} onChange={(e) => set(`commission.${kind}.${id}`, { ...r, fixed: e.target.value === '' ? undefined : Number(e.target.value) })} />}
            {canManage && <button type="button" className="text-gray-400 hover:text-red-600" onClick={() => { const n = { ...rules }; delete n[id]; set(`commission.${kind}`, n) }}>✕</button>}
          </div>
        ))}
        {canManage && kind === 'course_rules' && <select className="select" value="" onChange={(e) => e.target.value && set(`commission.${kind}.${e.target.value}`, { percent: c.commission.percent })}><option value="">+ Add a course rule…</option>{courses.filter((x) => !(String(x.id) in rules)).map((x) => <option key={x.id} value={x.id}>{x.title}</option>)}</select>}
        {canManage && kind === 'staff_rules' && <StaffPick onPick={(id) => set(`commission.${kind}.${id}`, { percent: c.commission.percent })} exclude={Object.keys(rules)} />}
      </div>
    )
  }

  return (
    <div className="space-y-4">
      <p className="text-xs text-gray-500">Active: {data.current ? <>policy <b>v{data.current.version}</b> since {fmt.date(data.current.effective_from as any)} — {MODE[data.current.mode]}</> : 'nothing published yet — nothing is calculated'}. Saving creates a new version; earlier points and commission never change.</p>

      <Section title="General">
        <Row label="Incentive points" hint="Award points for successful admissions."><span>{check('points_enabled')}</span></Row>
        <Row label="Commission" hint="Pay money on eligible revenue."><span>{check('commission_enabled')}</span></Row>
        <Row label="Calculation mode" hint="Follows the two switches. Switching only affects transactions from the effective date on."><span className="text-sm font-medium text-brand-700">{MODE[mode]}</span></Row>
        <Row label="Effective from" hint="Payments and admissions before this day are not calculated by this version."><input type="date" className="input w-40" disabled={!canManage} value={c.effective_from ?? ''} onChange={(e) => set('effective_from', e.target.value)} /></Row>
        <Row label="Target period"><select className="select w-40" disabled={!canManage} value={c.period} onChange={(e) => set('period', e.target.value)}><option value="monthly">Monthly</option><option value="quarterly">Quarterly</option><option value="yearly">Yearly</option></select></Row>
      </Section>

      <Section title="Ownership & assignments">
        <Row label="Original owner is permanent" hint="Off lets an admin transfer ownership (with a reason). Automatic reassignment never changes it."><span>{check('ownership.owner_permanent')}</span></Row>
        <Row label="Several follow-up staff on one lead"><span>{check('ownership.follow_up_multiple')}</span></Row>
        <Row label="Admission closer" hint="Automatic: whoever moves the lead to Enrolled."><select className="select w-40" disabled={!canManage} value={c.ownership.closer_mode} onChange={(e) => set('ownership.closer_mode', e.target.value)}><option value="auto">Automatic</option><option value="manual">Manual selection</option></select></Row>
        <Row label="Payment receiver" hint="Tracked on its own, or the same person as the closer."><select className="select w-40" disabled={!canManage} value={c.ownership.receiver_mode} onChange={(e) => set('ownership.receiver_mode', e.target.value)}><option value="separate">Track separately</option><option value="same">Same as closer</option></select></Row>
        <p className="px-4 py-3 text-xs text-gray-400">Leave reassignment (manual / automatic) and “when the person returns” are in the General tab, under Temporary cover.</p>
      </Section>

      <Section title="Contribution">
        {['owner', 'follow_up', 'closer', 'receiver'].map((r) => (
          <Row key={r} label={ROLE_LABEL[r]} hint={r === 'receiver' ? 'Usually 0% — it is recorded for audit.' : r === 'follow_up' ? 'Shared by everyone who followed the lead up.' : undefined}>
            <span className="flex items-center gap-2">{check(`roles_enabled.${r}`)}<input type="number" min={0} max={100} step="any" className="input w-20" disabled={!canManage || !c.roles_enabled?.[r]} value={c.shares?.[r] ?? 0} onChange={(e) => set(`shares.${r}`, Number(e.target.value))} /><span className="text-sm text-gray-500">%</span></span>
          </Row>
        ))}
        <Row label="Total"><span className={`text-sm font-semibold ${Math.abs(total - 100) > 0.0005 ? 'text-red-600' : 'text-emerald-600'}`}>{Math.round(total * 1000) / 1000}% {Math.abs(total - 100) > 0.0005 ? '— must be exactly 100%' : '✓'}</span></Row>
        <Row label="Splitting the follow-up share" hint="A disabled role’s share goes to the original owner."><select className="select w-52" disabled={!canManage} value={c.follow_up_rule} onChange={(e) => set('follow_up_rule', e.target.value)}><option value="by_followups_done">By follow-ups done</option><option value="by_days_held">By days they held the lead</option><option value="equal">Equally</option></select></Row>
        <Row label="Company admin approves the split" hint="When an admission has several contributors, target credit, points and commission wait for the admin to allocate them (each to 100%). Off: the allocation above is used automatically."><span>{check('contribution.split_approval_required')}</span></Row>
        <Row label="Allow an admin to override an admission’s allocation" hint="Always needs a reason and a 100% total; the old version is kept."><span>{check('override_allowed')}</span></Row>
      </Section>

      {c.points_enabled && (
        <Section title="Incentive points">
          <Row label="Points per admission"><span>{num('points.per_admission')}</span></Row>
          <Row label="Points per successful follow-up" hint="Optional."><span>{num('points.per_follow_up')}</span></Row>
          <Row label="Targets (points)" hint="Used for achievement % on the leaderboard and staff dashboards."><span className="flex gap-2">{(['monthly', 'quarterly', 'yearly'] as const).map((k) => <label key={k} className="text-xs text-gray-500">{k}<input type="number" min={0} className="input w-24 block" disabled={!canManage} value={c.points.targets?.[k] ?? 0} onChange={(e) => set(`points.targets.${k}`, Number(e.target.value))} /></label>)}</span></Row>
          <Row label="Take points back on a refund or cancelled admission"><span>{check('points.reverse_on_refund')}</span></Row>
          <div className="px-4 py-3 space-y-2">
            <p className="text-xs text-gray-500">Course-wise points (overrides “per admission”)</p>
            {Object.entries<number>(c.points.per_course ?? {}).map(([id, v]) => <div key={id} className="flex items-center gap-2 text-sm"><span className="flex-1">{courses.find((x) => String(x.id) === id)?.title ?? `Course #${id}`}</span><input type="number" min={0} className="input w-24" disabled={!canManage} value={v} onChange={(e) => set(`points.per_course.${id}`, Number(e.target.value))} />{canManage && <button type="button" className="text-gray-400 hover:text-red-600" onClick={() => { const n = { ...c.points.per_course }; delete n[id]; set('points.per_course', n) }}>✕</button>}</div>)}
            {canManage && <select className="select" value="" onChange={(e) => e.target.value && set(`points.per_course.${e.target.value}`, c.points.per_admission)}><option value="">+ Add a course…</option>{courses.filter((x) => !(String(x.id) in (c.points.per_course ?? {}))).map((x) => <option key={x.id} value={x.id}>{x.title}</option>)}</select>}
          </div>
        </Section>
      )}

      {c.commission_enabled && (
        <Section title="Commission">
          <Row label="Calculated on" hint="Collected payments never pay on money not yet received."><select className="select w-60" disabled={!canManage} value={c.commission.basis} onChange={(e) => set('commission.basis', e.target.value)}><option value="collected">Percentage of payment actually collected</option><option value="course_fee">Percentage of the course fee</option><option value="fixed">Fixed amount per admission</option></select></Row>
          {c.commission.basis === 'fixed' ? <Row label="Fixed commission per admission (₹)"><span>{num('commission.fixed_amount', 'w-28')}</span></Row> : <Row label="Commission rate (%)"><span>{num('commission.percent')}</span></Row>}
          {c.commission.basis === 'collected' && <Row label="Installment-wise" hint="On: commission on every payment as it arrives. Off: one pool once the whole fee is collected."><span>{check('commission.installment_wise')}</span></Row>}
          <Row label="Minimum payment to earn commission (₹)"><span>{num('commission.min_payment_amount', 'w-28')}</span></Row>
          <Row label="Refunds and cancelled payments" hint="Reverse: matching commission is taken back by a reversal entry."><select className="select w-40" disabled={!canManage} value={c.commission.refund_rule} onChange={(e) => set('commission.refund_rule', e.target.value)}><option value="reverse">Reverse commission</option><option value="none">Leave as is</option></select></Row>
          <p className="px-4 pt-3 text-xs font-semibold text-gray-700">Course-wise rules</p>{ruleEditor('course_rules')}
          <p className="px-4 pt-3 text-xs font-semibold text-gray-700">Staff-wise rules (win over course rules)</p>{ruleEditor('staff_rules')}
        </Section>
      )}

      <Section title="Approval & settlement">
        <Row label="Commission needs approval before it can be paid"><span>{check('approval.commission_required')}</span></Row>
        <Row label="Manual adjustments need an administrator"><span>{check('approval.adjustment_requires_admin')}</span></Row>
        <Row label="Payouts must be authorized before they are marked paid"><span>{check('approval.payout_authorization')}</span></Row>
        <Row label="Settlement period"><select className="select w-40" disabled={!canManage} value={c.approval.settlement_period} onChange={(e) => set('approval.settlement_period', e.target.value)}><option value="monthly">Monthly</option><option value="weekly">Weekly</option></select></Row>
      </Section>

      <Section title="Advanced">
        <Row label="Staff can see their own commission"><span>{check('advanced.staff_sees_commission')}</span></Row>
        <Row label="Allow manual commission adjustments"><span>{check('advanced.manual_adjustment')}</span></Row>
        <Row label="Generate commission automatically from payments"><span>{check('advanced.auto_generate')}</span></Row>
        <Row label="Monthly settlement"><span>{check('advanced.monthly_settlement')}</span></Row>
        <Row label="Allow report exports (CSV / Excel)"><span>{check('advanced.exports')}</span></Row>
        <p className="px-4 py-3 text-xs text-gray-400">Past policy versions and ledger entries cannot be edited — to correct one, post a reversal or an adjustment in the Ledger tab.</p>
      </Section>

      {canManage && <div className="flex justify-end"><Button onClick={() => void save()} loading={busy}>Save as new version</Button></div>}

      {data.history.length > 0 && (
        <details className="card px-4 py-3 text-sm"><summary className="cursor-pointer font-semibold text-gray-800">Policy history ({data.history.length})</summary>
          <ul className="mt-2 space-y-1 text-xs text-gray-600">{data.history.map((h) => <li key={h.id}>v{h.version} — from {fmt.date(h.effective_from as any)} — {MODE[h.mode]}{h.commission_enabled ? ` · ${h.commission?.basis} ${h.commission?.basis === 'fixed' ? '₹' + h.commission?.fixed_amount : h.commission?.percent + '%'}` : ''}</li>)}</ul>
        </details>
      )}
    </div>
  )
}

function StaffPick({ onPick, exclude }: { onPick: (id: number) => void; exclude: string[] }) {
  const [list, setList] = useState<{ id: number; name: string }[]>([])
  useEffect(() => { api.get('/staff/performance').then((r) => setList(r.data.performance ?? [])).catch(() => undefined) }, [])
  return <select className="select" value="" onChange={(e) => e.target.value && onPick(Number(e.target.value))}><option value="">+ Add a staff member…</option>{list.filter((s) => !exclude.includes(String(s.id))).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
}
