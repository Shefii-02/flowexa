// Assignment Rules → Not attended leads: what happens to a lead its staff member does not pick up. New leads, transferred leads and missed leads are
// managed separately — each has its own switch, waiting time and action. Saved on its own (not with the page's Save Rules button).
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadAssignmentApi } from '@/api'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'

type R = { enabled: boolean; minutes: number; action: 'reassign' | 'unassign'; max_moves: number; working_hours_only: boolean; avoid_previous: boolean; idle_days?: number }
type Rules = Record<'new_leads' | 'transferred_leads' | 'missed_leads', R>

const UNITS = [['m', 'minutes', 1], ['h', 'hours', 60], ['d', 'days', 1440]] as const
/** 90 → "1.5 hours"; the field keeps the whole number in the biggest unit that divides evenly. */
const split = (min: number): [number, 'm' | 'h' | 'd'] => min % 1440 === 0 ? [min / 1440, 'd'] : min % 60 === 0 ? [min / 60, 'h'] : [min, 'm']

const KINDS = [
  { key: 'new_leads', icon: '🆕', title: 'New leads', when: 'A newly assigned lead that nobody has called or messaged', after: 'after it was assigned' },
  { key: 'transferred_leads', icon: '🔀', title: 'Transferred leads', when: 'A lead moved to someone (by hand or by a rule) that the new owner has not contacted', after: 'after it was transferred' },
  { key: 'missed_leads', icon: '⚠️', title: 'Missed leads', when: 'A follow-up whose time has passed without a call', after: 'past the follow-up time' },
] as const

function TimeField({ minutes, onChange }: { minutes: number; onChange: (m: number) => void }) {
  const [n, u] = split(minutes)
  const mult = UNITS.find((x) => x[0] === u)![2]
  return (
    <span className="inline-flex gap-1">
      <input type="number" min={1} className="input !py-1 w-20" value={n} onChange={(e) => onChange(Math.max(1, Number(e.target.value) || 1) * mult)} />
      <select className="input !py-1" value={u} onChange={(e) => onChange(n * UNITS.find((x) => x[0] === e.target.value)![2])}>{UNITS.map((x) => <option key={x[0]} value={x[0]}>{x[1]}</option>)}</select>
    </span>
  )
}

export default function NotAttendedPanel() {
  const [rules, setRules] = useState<Rules | null>(null)
  const [moves, setMoves] = useState<any[]>([])
  const [saving, setSaving] = useState(false)
  const loadMoves = () => leadAssignmentApi.attendMoves().then((r) => setMoves(r.data.data ?? [])).catch(() => {})
  useEffect(() => { leadAssignmentApi.attend().then((r) => setRules(r.data.data)).catch((e) => toast.error(getError(e))); loadMoves() }, [])
  if (!rules) return <div className="flex justify-center py-10"><Spinner /></div>

  const set = (k: keyof Rules, patch: Partial<R>) => setRules((x) => x && ({ ...x, [k]: { ...x[k], ...patch } }))
  const save = async () => {
    setSaving(true)
    try { const r = await leadAssignmentApi.saveAttend(rules); setRules(r.data.data); toast.success('Not-attended rules saved.') }
    catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }

  return (
    <section className="bg-white rounded-xl border border-gray-200 p-6 space-y-5">
      <div><h2 className="font-semibold text-gray-800">Not attended leads</h2>
        <p className="text-sm text-gray-500">When staff do not pick a lead up in time, take it back and hand it to someone available. Each kind has its own switch, time and action; everything is off until you turn it on. Checked every minute.</p></div>

      {KINDS.map((k) => { const r = rules[k.key]; return (
        <div key={k.key} className={`rounded-lg border p-4 space-y-3 ${r.enabled ? 'border-indigo-200 bg-indigo-50/30' : 'border-gray-200'}`}>
          <label className="flex items-start gap-3 cursor-pointer">
            <input type="checkbox" className="mt-1" checked={r.enabled} onChange={(e) => set(k.key, { enabled: e.target.checked })} />
            <span><span className="font-medium text-gray-800">{k.icon} {k.title}</span><span className="block text-xs text-gray-500">{k.when}.</span></span>
          </label>
          {r.enabled && (
            <div className="grid gap-3 sm:grid-cols-2 pl-7 text-sm">
              <div><div className="text-xs text-gray-500 mb-1">Not attended for</div><TimeField minutes={r.minutes} onChange={(m) => set(k.key, { minutes: m })} /> <span className="text-xs text-gray-400">{k.after}</span></div>
              {k.key === 'missed_leads' && (
                <div><div className="text-xs text-gray-500 mb-1">Also when no contact for (days, 0 = off)</div>
                  <input type="number" min={0} max={365} className="input !py-1 w-24" value={r.idle_days ?? 0} onChange={(e) => set(k.key, { idle_days: Math.max(0, Number(e.target.value) || 0) })} /></div>
              )}
              <div><div className="text-xs text-gray-500 mb-1">Then</div>
                <select className="input !py-1 w-full" value={r.action} onChange={(e) => set(k.key, { action: e.target.value as R['action'] })}>
                  <option value="reassign">Reassign to an available staff member</option>
                  <option value="unassign">Unassign (auto-assign routes it again)</option>
                </select></div>
              <div><div className="text-xs text-gray-500 mb-1">Move a lead at most</div>
                <span className="inline-flex items-center gap-2"><input type="number" min={1} max={10} className="input !py-1 w-20" value={r.max_moves} onChange={(e) => set(k.key, { max_moves: Math.max(1, Math.min(10, Number(e.target.value) || 1)) })} /><span className="text-xs text-gray-400">times, then leave it</span></span></div>
              <label className="flex items-center gap-2 text-gray-700"><input type="checkbox" checked={r.working_hours_only} onChange={(e) => set(k.key, { working_hours_only: e.target.checked })} />Only count / act in working hours</label>
              <label className="flex items-center gap-2 text-gray-700"><input type="checkbox" checked={r.avoid_previous} onChange={(e) => set(k.key, { avoid_previous: e.target.checked })} />Never hand it back to someone who already had it</label>
            </div>
          )}
        </div>) })}

      <div className="flex justify-end"><button onClick={save} disabled={saving} className="px-6 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium disabled:opacity-50">{saving ? 'Saving…' : 'Save not-attended rules'}</button></div>

      <div>
        <h3 className="text-sm font-semibold text-gray-700 mb-2">Latest automatic moves</h3>
        {moves.length === 0 ? <p className="text-sm text-gray-400">Nothing moved yet.</p> : (
          <div className="divide-y divide-gray-100 border border-gray-200 rounded-lg text-sm">
            {moves.map((m) => (
              <div key={m.id} className="p-2.5 flex flex-wrap justify-between gap-2">
                <span><b className="text-gray-800">{m.lead}</b> <span className="text-gray-500">{m.from ?? '—'} → {m.to ?? 'unassigned'}</span></span>
                <span className="text-xs text-gray-400">{KINDS.find((x) => x.key === m.rule)?.title ?? m.rule} · {m.at ? new Date(m.at).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''}</span>
              </div>))}
          </div>)}
      </div>
    </section>
  )
}
