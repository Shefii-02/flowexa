// Lead Details → Journey: ownership, the current handler, every transfer, who did which follow-up, everyone who contributed, and the admission split. One place for the whole lifecycle.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadJourneyApi, type LeadJourney } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—')
const day = (iso: string | null) => (iso ? fmt.date(iso as any) : '—')
const TYPE = { original: 'Original', temporary: 'Temporary', permanent: 'Permanent' } as const
const ADM: Record<string, { label: string; tone: string }> = { not_admitted: { label: 'Not admitted', tone: 'bg-gray-100 text-gray-600' }, awaiting: { label: 'Awaiting approval', tone: 'bg-amber-50 text-amber-700' }, approved: { label: 'Approved', tone: 'bg-emerald-50 text-emerald-700' }, rejected: { label: 'Rejected', tone: 'bg-red-50 text-red-700' } }
const ROLE: Record<string, string> = { owner: 'Original owner', temporary: 'Temporary assignee', follow_up: 'Follow-up', closer: 'Admission closer', receiver: 'Payment receiver' }
const Item = ({ label, children }: { label: string; children: React.ReactNode }) => <div className="rounded-xl bg-gray-50 p-3"><p className="text-[11px] text-gray-500">{label}</p><div className="text-sm font-semibold text-gray-900">{children}</div></div>

export default function LeadJourneyCard({ leadId, canManage, refreshKey, onChanged }: { leadId: number; canManage: boolean; refreshKey?: unknown; onChanged?: () => void }) {
  const [j, setJ] = useState<LeadJourney | null>(null)
  const [err, setErr] = useState('')
  const [tab, setTab] = useState<'timeline' | 'followups' | 'people'>('timeline')
  const [edit, setEdit] = useState<{ note: string; rows: { user_id: number; role: string; name: string | null; target: number; points: number; commission: number }[] } | null>(null)
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => { leadJourneyApi.get(leadId).then((r) => { setJ(r.data); setErr('') }).catch((e) => setErr(getError(e))) }, [leadId])
  useEffect(load, [load, refreshKey])

  if (!j) return <div className="card p-4">{err ? <span className="text-sm text-red-600">Could not load the journey: {err}</span> : <Spinner />}</div>
  const o = j.overview, s = j.split
  const tot = (k: 'target' | 'points' | 'commission') => Math.round((edit?.rows ?? []).reduce((a, r) => a + Number(r[k] || 0), 0) * 1000) / 1000
  const ok = edit ? (['target', 'points', 'commission'] as const).every((k) => Math.abs(tot(k) - 100) <= 0.0005) : false
  const act = async (fn: () => Promise<unknown>, done: string) => { setBusy(true); try { await fn(); toast.success(done); setEdit(null); load(); onChanged?.() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) } }
  const holder = (id: number | null) => (id ? j.timeline.find((t) => t.id === id) : null)

  return (
    <div className="card divide-y divide-gray-100">
      <p className="px-4 py-3 text-sm font-semibold text-gray-800">Lead journey</p>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-2 p-4">
        <Item label="Original owner">{o.original_owner?.name ?? '—'}</Item>
        <Item label="Current handler">{o.current_handler?.name ?? 'Unassigned'}</Item>
        <Item label="Assignment type"><span className={o.assignment_type === 'temporary' ? 'text-amber-700' : ''}>{TYPE[o.assignment_type]}</span></Item>
        <Item label="Since">{day(o.since)}</Item>
        <Item label="Expected end">{o.assignment_type === 'temporary' ? day(o.expected_end) : '—'}</Item>
        <Item label="Transfers">{o.transfers}</Item>
        <Item label="Next follow-up">{when(o.next_follow_up_at)}</Item>
        <Item label="Admission"><span className={`rounded px-1.5 py-0.5 text-xs ${ADM[o.admission_status].tone}`}>{ADM[o.admission_status].label}</span></Item>
      </div>

      {s && (
        <div className="px-4 py-3 space-y-2">
          <div className="flex items-center gap-2"><p className="text-sm font-medium text-gray-800">Admission split</p>
            <span className={`rounded px-1.5 py-0.5 text-xs ${s.status === 'approved' ? 'bg-emerald-50 text-emerald-700' : s.status === 'rejected' ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-700'}`}>{s.status === 'pending' ? 'Waiting for the admin' : s.status}</span>
            {s.decided_by && <span className="text-xs text-gray-400">by {s.decided_by} · {day(s.decided_at)}</span>}</div>
          {s.note && <p className="text-xs text-gray-500">Note: {s.note}</p>}
          {!edit && (
            <table className="w-full text-xs"><thead><tr className="text-left text-gray-500"><th className="py-1">Staff</th><th>Role</th><th className="text-right">Target credit</th><th className="text-right">Points</th><th className="text-right">Commission</th></tr></thead>
              <tbody>{s.rows.map((r, i) => <tr key={i} className="border-t border-gray-100"><td className="py-1">{r.name ?? `#${r.user_id}`}</td><td>{ROLE[r.role] ?? r.role}</td><td className="text-right">{r.target}%</td><td className="text-right">{r.points}%</td><td className="text-right">{r.commission}%</td></tr>)}</tbody></table>)}
          {s.status === 'pending' && canManage && !edit && <div className="flex gap-2"><Button onClick={() => setEdit({ note: '', rows: s.rows.map((r) => ({ ...r })) })}>Review &amp; allocate</Button>
            <Button variant="secondary" onClick={() => { const n = window.prompt('Why is this split rejected? (required)'); if (n?.trim()) void act(() => leadJourneyApi.reject(leadId, n), 'Rejected') }}>Reject</Button></div>}
          {s.status === 'pending' && !canManage && <p className="text-xs text-gray-400">Points, commission and target credit are posted once the company admin approves the split.</p>}
          {s.status === 'rejected' && canManage && <Button variant="secondary" loading={busy} onClick={() => void act(() => leadJourneyApi.again(leadId), 'Asked for a new decision')}>Ask for a new decision</Button>}
          {edit && (
            <div className="space-y-2">
              <p className="text-xs text-gray-500">Review the journey below, then set each person’s share of the three. Each column must add up to 100%.</p>
              <table className="w-full text-xs"><thead><tr className="text-left text-gray-500"><th className="py-1">Staff</th><th>Role</th><th>Target credit %</th><th>Points %</th><th>Commission %</th></tr></thead>
                <tbody>{edit.rows.map((r, i) => <tr key={i} className="border-t border-gray-100"><td className="py-1">{r.name}</td><td>{ROLE[r.role] ?? r.role}</td>
                  {(['target', 'points', 'commission'] as const).map((k) => <td key={k}><input type="number" min={0} step="any" className="input w-20" value={r[k]} onChange={(e) => setEdit({ ...edit, rows: edit.rows.map((x, j) => (j === i ? { ...x, [k]: Number(e.target.value) } : x)) })} /></td>)}</tr>)}
                  <tr className="border-t font-semibold"><td className="py-1" colSpan={2}>Total</td>{(['target', 'points', 'commission'] as const).map((k) => <td key={k} className={Math.abs(tot(k) - 100) > 0.0005 ? 'text-red-600' : 'text-emerald-600'}>{tot(k)}%</td>)}</tr></tbody></table>
              <input className="input w-full" placeholder="Approval note (optional)" value={edit.note} onChange={(e) => setEdit({ ...edit, note: e.target.value })} />
              <div className="flex gap-2"><Button disabled={!ok} loading={busy} onClick={() => void act(() => leadJourneyApi.approve(leadId, edit.rows.map((r) => ({ user_id: r.user_id, role: r.role, target: Number(r.target), points: Number(r.points), commission: Number(r.commission) })), edit.note || undefined), 'Approved — credits posted')}>Approve split</Button><Button variant="secondary" onClick={() => setEdit(null)}>Cancel</Button></div>
            </div>)}
          {s.events.length > 0 && <details className="text-xs text-gray-500"><summary className="cursor-pointer">Decision history ({s.events.length})</summary><ul className="mt-1 space-y-0.5">{s.events.map((e, i) => <li key={i}>{e.event} · {e.by ?? 'system'} · {when(e.at)}{e.note ? ` · ${e.note}` : ''}</li>)}</ul></details>}
        </div>
      )}

      <div className="px-4 pt-3 flex gap-1 border-b border-gray-100">{([['timeline', `Transfers (${j.timeline.length})`], ['followups', `Follow-ups (${j.followups.length})`], ['people', `Contributors (${j.contributors.length})`]] as const).map(([k, l]) => <button key={k} type="button" onClick={() => setTab(k)} className={`px-3 py-1.5 text-sm -mb-px border-b-2 ${tab === k ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>{l}</button>)}</div>

      {tab === 'timeline' && (
        <div className="p-4">{j.timeline.length === 0 ? <p className="text-sm text-gray-400">Never transferred — {o.original_owner?.name ?? 'the owner'} has had this lead throughout.</p> : (
          <ol className="space-y-3 border-l-2 border-gray-200 pl-4">{j.timeline.map((t) => (
            <li key={t.id} className="text-sm"><p className="font-medium text-gray-800">{t.from?.name ?? '—'} → {t.to?.name ?? '—'} <span className="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-normal">{t.type}</span> <span className="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-normal">{t.status.replace('_', ' ')}</span></p>
              <p className="text-xs text-gray-500">{when(t.at)} · from {day(t.starts_at)}{t.type === 'temporary' ? ` to ${day(t.ended_at ?? t.ends_at)}` : ''} · by {t.by?.name ?? 'system'}{t.tasks ? ` · ${t.tasks} follow-up(s) moved` : ''}</p>
              {(t.reason || t.notes) && <p className="text-xs text-gray-600">{t.reason ? t.reason.replace(/_/g, ' ') : ''}{t.reason && t.notes ? ' — ' : ''}{t.notes}</p>}</li>))}</ol>)}</div>
      )}

      {tab === 'followups' && (
        <div className="p-4 overflow-x-auto">{j.followups.length === 0 ? <p className="text-sm text-gray-400">No follow-ups logged yet.</p> : (
          <table className="w-full text-xs"><thead><tr className="text-left text-gray-500"><th className="py-1">When</th><th>Staff</th><th>Method</th><th>Outcome</th><th>Notes</th><th>Next</th><th>Under</th></tr></thead>
            <tbody>{j.followups.map((f, i) => { const h = holder(f.handover_id); return <tr key={i} className="border-t border-gray-100"><td className="py-1 whitespace-nowrap">{when(f.at)}</td><td>{f.staff?.name ?? '—'}</td><td>{f.method ?? '—'}</td><td>{f.outcome?.replace(/_/g, ' ') ?? '—'}</td><td className="max-w-[260px] truncate" title={f.notes ?? ''}>{f.notes ?? ''}</td><td className="whitespace-nowrap">{f.next_follow_up_at ? when(f.next_follow_up_at) : '—'}</td><td className="whitespace-nowrap text-gray-400">{h ? `cover #${h.id}` : 'original'}</td></tr> })}</tbody></table>)}</div>
      )}

      {tab === 'people' && (
        <div className="p-4 space-y-2">{j.contributors.map((c) => (
          <div key={c.user_id} className="flex flex-wrap items-center gap-2 text-sm"><span className="font-medium text-gray-800 w-40">{c.name}</span>
            {c.roles.map((r) => <span key={r} className="rounded bg-indigo-50 px-1.5 py-0.5 text-[11px] text-indigo-700">{ROLE[r] ?? r}</span>)}
            <span className="text-xs text-gray-500">{c.follow_ups} follow-up(s){c.periods ? ` · ${c.periods} cover period(s)` : ''}{c.last_activity ? ` · last ${when(c.last_activity)}` : ''}</span></div>))}</div>
      )}
    </div>
  )
}
