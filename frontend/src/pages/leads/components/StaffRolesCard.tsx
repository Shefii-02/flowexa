// Lead Details → Staff & roles: original owner, follow-up staff, admission closer and payment receiver — a card each, several people per role.
// Every action sits on the person it acts on: make primary (★), reassign (⇄) and remove (✕) open their small form inside that role's card.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadRolesApi, type LeadRoleSet, type RoleHolder } from '@/api'
import { Button } from '@/components/ui'
import { fmt, getError } from '@/utils'

const ROLES: { key: keyof LeadRoleSet['roles']; label: string; hint: string; icon: string }[] = [
  { key: 'owner', label: 'Original owner', hint: 'Developed the lead. Never changes by itself.', icon: '🏁' },
  { key: 'follow_up', label: 'Follow-up staff', hint: 'Contact the lead; can change, and cover leave.', icon: '📞' },
  { key: 'closer', label: 'Admission closer', hint: 'Completed the admission.', icon: '🎓' },
  { key: 'receiver', label: 'Payment receiver', hint: 'Recorded or received the payment.', icon: '💰' },
]
type Staff = { id: number | string; name: string }
type Editing = { kind: 'add'; role: string; user: string } | { kind: 'move' | 'remove'; h: RoleHolder; user: string; reason: string }

const initials = (n?: string | null) => (n ?? '?').split(' ').map((w) => w[0]).slice(0, 2).join('').toUpperCase()

export default function StaffRolesCard({ leadId, canManage, staff, onChanged }: { leadId: number; canManage: boolean; staff: Staff[]; onChanged?: () => void }) {
  const [data, setData] = useState<LeadRoleSet | null>(null)
  const [busy, setBusy] = useState(false)
  const [edit, setEdit] = useState<Editing | null>(null)

  const load = useCallback(() => leadRolesApi.get(leadId).then((r) => setData(r.data)).catch(() => undefined), [leadId])
  useEffect(() => { void load() }, [load])

  const run = async (fn: () => Promise<unknown>, done?: string) => {
    setBusy(true)
    try { await fn(); await load(); onChanged?.(); setEdit(null); if (done) toast.success(done) } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  if (!data) return null

  const editorFor = (roleKey: string, h?: RoleHolder) => {
    if (!edit) return null
    if (edit.kind === 'add' ? edit.role !== roleKey || h : !h || edit.h.id !== h.id) return null
    if (edit.kind === 'add') {
      const have = new Set(data.roles[roleKey as keyof LeadRoleSet['roles']].map((x) => x.user_id))
      return (
        <div className="mt-2 flex flex-wrap gap-2 rounded-lg border border-brand-100 bg-brand-50/40 p-2">
          <select className="select flex-1 min-w-[140px]" value={edit.user} autoFocus onChange={(e) => setEdit({ ...edit, user: e.target.value })}>
            <option value="">Pick staff…</option>{staff.filter((s) => !have.has(Number(s.id))).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
          <Button size="sm" disabled={!edit.user || busy} onClick={() => void run(() => leadRolesApi.add(leadId, { role: edit.role, user_id: Number(edit.user) }), 'Added.')}>Add</Button>
          <Button size="sm" variant="secondary" onClick={() => setEdit(null)}>Cancel</Button>
        </div>
      )
    }
    const remove = edit.kind === 'remove'
    const ok = !!edit.reason.trim() && (remove || !!edit.user)
    const submit = () => ok && !busy && void run(() => remove ? leadRolesApi.remove(edit.h.id, edit.reason) : leadRolesApi.reassign(edit.h.id, { user_id: Number(edit.user), reason: edit.reason }), remove ? 'Removed.' : 'Reassigned.')
    return (
      <div className={`mt-2 space-y-2 rounded-lg border p-2 ${remove ? 'border-red-100 bg-red-50/40' : 'border-brand-100 bg-brand-50/40'}`}>
        <p className="text-xs font-medium text-gray-700">{remove ? `Remove ${edit.h.name} from this role` : `Reassign ${edit.h.name} to…`}</p>
        {!remove && <select className="select w-full" value={edit.user} autoFocus onChange={(e) => setEdit({ ...edit, user: e.target.value })}>
          <option value="">Pick staff…</option>{staff.filter((s) => Number(s.id) !== edit.h.user_id).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </select>}
        <input className="input w-full" placeholder="Reason (required) — then press Enter" value={edit.reason} autoFocus={remove}
          onChange={(e) => setEdit({ ...edit, reason: e.target.value })} onKeyDown={(e) => { if (e.key === 'Enter') submit() }} />
        <div className="flex justify-end gap-2">
          <Button size="sm" variant="secondary" onClick={() => setEdit(null)}>Cancel</Button>
          <Button size="sm" variant={remove ? 'danger' : undefined} disabled={!ok || busy} loading={busy} onClick={submit}>{remove ? 'Remove' : 'Reassign'}</Button>
        </div>
        {!ok && <p className="text-[11px] text-gray-400">{!remove && !edit.user ? 'Pick who it goes to, and ' : ''}give a reason to continue.</p>}
      </div>
    )
  }

  return (
    <div className="card p-4 space-y-3">
      <p className="text-sm font-semibold text-gray-800">Staff &amp; roles</p>
      <div className="grid grid-cols-1 gap-3">   {/* one per row: this card sits in a half-width column */}
        {ROLES.map((r) => {
          const holders = data.roles[r.key]
          return (
            <div key={r.key} className="rounded-xl border border-gray-100 bg-white p-3">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="text-sm font-medium text-gray-800"><span className="mr-1">{r.icon}</span>{r.label}</p>
                  <p className="text-[11px] text-gray-400">{r.hint}</p>
                </div>
                {canManage && <button type="button" className="shrink-0 rounded-md border border-gray-200 px-2 py-0.5 text-xs text-brand-600 hover:bg-brand-50" onClick={() => setEdit({ kind: 'add', role: r.key, user: '' })}>+ Add</button>}
              </div>
              <div className="mt-2 space-y-1.5">
                {holders.length === 0 && <p className="text-xs text-gray-300">Nobody yet</p>}
                {holders.map((h) => (
                  <div key={h.id}>
                    <div className="flex items-center gap-2 rounded-lg bg-gray-50 px-2 py-1.5">
                      <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-brand-100 text-[11px] font-semibold text-brand-700">{initials(h.name)}</span>
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm text-gray-800">{h.name ?? `#${h.user_id}`}{h.is_primary && holders.length > 1 && <span className="ml-1 rounded bg-amber-100 px-1 text-[10px] text-amber-700">★ Primary</span>}</span>
                        {h.since && <span className="block text-[11px] text-gray-400">since {fmt.date(h.since as any)}</span>}
                      </span>
                      {canManage && (
                        <span className="flex shrink-0 gap-0.5">
                          {holders.length > 1 && !h.is_primary && <button type="button" title="Make primary" aria-label="Make primary" disabled={busy} className="rounded p-1 text-gray-400 hover:bg-amber-50 hover:text-amber-600" onClick={() => void run(() => leadRolesApi.primary(h.id), 'Primary changed.')}>★</button>}
                          <button type="button" title="Reassign" aria-label="Reassign" className="rounded p-1 text-gray-400 hover:bg-brand-50 hover:text-brand-600" onClick={() => setEdit({ kind: 'move', h, user: '', reason: '' })}>⇄</button>
                          <button type="button" title="Remove" aria-label="Remove" className="rounded p-1 text-gray-400 hover:bg-red-50 hover:text-red-600" onClick={() => setEdit({ kind: 'remove', h, user: '', reason: '' })}>✕</button>
                        </span>
                      )}
                    </div>
                    {editorFor(r.key, h)}
                  </div>
                ))}
                {editorFor(r.key)}
              </div>
            </div>
          )
        })}
      </div>
      {data.past.length > 0 && (
        <details className="text-xs text-gray-500">
          <summary className="cursor-pointer">Role history ({data.past.length})</summary>
          <ul className="mt-1 space-y-0.5">{data.past.map((h) => <li key={h.id}>{h.name} — {h.role.replace('_', ' ')} until {h.ended_at ? fmt.date(h.ended_at as any) : '—'}{h.reason ? ` · ${h.reason}` : ''}</li>)}</ul>
        </details>
      )}
    </div>
  )
}
