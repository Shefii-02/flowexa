// Lead Details → Staff & roles: original owner, follow-up staff, admission closer and payment receiver — several people per role; take, add, reassign or remove with a reason.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadRolesApi, type LeadRoleSet, type RoleHolder } from '@/api'
import { Button } from '@/components/ui'
import { fmt, getError } from '@/utils'

const ROLES: { key: keyof LeadRoleSet['roles']; label: string; hint: string }[] = [
  { key: 'owner', label: 'Original owner', hint: 'Developed the lead. Never changes by itself.' },
  { key: 'follow_up', label: 'Follow-up staff', hint: 'Contact the lead; can change, and cover leave.' },
  { key: 'closer', label: 'Admission closer', hint: 'Completed the admission.' },
  { key: 'receiver', label: 'Payment receiver', hint: 'Recorded or received the payment.' },
]
type Staff = { id: number | string; name: string }

export default function StaffRolesCard({ leadId, canManage, staff, onChanged }: { leadId: number; canManage: boolean; staff: Staff[]; onChanged?: () => void }) {
  const [data, setData] = useState<LeadRoleSet | null>(null)
  const [busy, setBusy] = useState(false)
  const [adding, setAdding] = useState<{ role: string; user: string } | null>(null)
  const [moving, setMoving] = useState<{ h: RoleHolder; user: string; reason: string; remove: boolean } | null>(null)

  const load = useCallback(() => leadRolesApi.get(leadId).then((r) => setData(r.data)).catch(() => undefined), [leadId])
  useEffect(() => { void load() }, [load])

  const run = async (fn: () => Promise<unknown>) => {
    setBusy(true)
    try { await fn(); await load(); onChanged?.(); setAdding(null); setMoving(null) } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  if (!data) return null
  return (
    <div className="card divide-y divide-gray-100">
      <p className="px-4 py-3 text-sm font-semibold text-gray-800">Staff &amp; roles</p>
      {ROLES.map((r) => (
        <div key={r.key} className="px-4 py-3">
          <div className="flex items-center justify-between">
            <span><span className="text-sm font-medium text-gray-800">{r.label}</span> <span className="text-xs text-gray-400">{r.hint}</span></span>
            {canManage && <button type="button" className="text-xs text-brand-600 hover:underline" onClick={() => setAdding({ role: r.key, user: '' })}>+ Add</button>}
          </div>
          <div className="mt-1 flex flex-wrap gap-2">
            {data.roles[r.key].length === 0 && <span className="text-xs text-gray-300">Nobody yet</span>}
            {data.roles[r.key].map((h) => (
              <span key={h.id} className="inline-flex items-center gap-1 rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-700">
                {h.name ?? `#${h.user_id}`}{h.is_primary && data.roles[r.key].length > 1 ? ' ★' : ''}
                {canManage && <><button type="button" title="Reassign" className="text-gray-400 hover:text-brand-600" onClick={() => setMoving({ h, user: '', reason: '', remove: false })}>⇄</button>
                  <button type="button" title="Remove" className="text-gray-400 hover:text-red-600" onClick={() => setMoving({ h, user: '', reason: '', remove: true })}>✕</button></>}
              </span>
            ))}
          </div>
        </div>
      ))}
      {adding && (
        <div className="flex gap-2 px-4 py-3">
          <select className="select flex-1" value={adding.user} onChange={(e) => setAdding({ ...adding, user: e.target.value })}>
            <option value="">Pick staff…</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
          <Button disabled={!adding.user || busy} onClick={() => void run(() => leadRolesApi.add(leadId, { role: adding.role, user_id: Number(adding.user) }))}>Add</Button>
          <Button variant="secondary" onClick={() => setAdding(null)}>Cancel</Button>
        </div>
      )}
      {moving && (
        <div className="flex flex-wrap gap-2 px-4 py-3">
          {!moving.remove && <select className="select" value={moving.user} onChange={(e) => setMoving({ ...moving, user: e.target.value })}>
            <option value="">Reassign to…</option>{staff.filter((s) => Number(s.id) !== moving.h.user_id).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>}
          <input className="input flex-1 min-w-[160px]" placeholder="Reason (required)" value={moving.reason} onChange={(e) => setMoving({ ...moving, reason: e.target.value })} />
          <Button disabled={busy || !moving.reason.trim() || (!moving.remove && !moving.user)}
            onClick={() => void run(() => moving.remove ? leadRolesApi.remove(moving.h.id, moving.reason) : leadRolesApi.reassign(moving.h.id, { user_id: Number(moving.user), reason: moving.reason }))}>
            {moving.remove ? 'Remove' : 'Reassign'}
          </Button>
          <Button variant="secondary" onClick={() => setMoving(null)}>Cancel</Button>
        </div>
      )}
      {data.past.length > 0 && (
        <details className="px-4 py-3 text-xs text-gray-500">
          <summary className="cursor-pointer">Role history ({data.past.length})</summary>
          <ul className="mt-1 space-y-0.5">{data.past.map((h) => <li key={h.id}>{h.name} — {h.role.replace('_', ' ')} until {h.ended_at ? fmt.date(h.ended_at as any) : '—'}{h.reason ? ` · ${h.reason}` : ''}</li>)}</ul>
        </details>
      )}
    </div>
  )
}
