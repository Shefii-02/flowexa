// Lead Details → Handover: who owns this lead, who has it now, and every hand-off (temporary cover, permanent transfer, recall).
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadHandoverApi, type HandoverHistory, type HandoverItem } from '@/api'
import { Badge, Button, Modal } from '@/components/ui'
import { fmt, getError } from '@/utils'

export const HANDOVER_REASONS: Record<string, string> = {
  staff_on_leave: 'Staff on leave', staff_absent: 'Staff absent', staff_unavailable: 'Staff unavailable', workload: 'Workload',
  admin_decision: 'Admin decision', left_company: 'Left the company', other: 'Other',
}
const STATUS: Record<HandoverItem['status'], { label: string; variant: 'green' | 'gray' | 'blue' | 'yellow' | 'red' }> = {
  active: { label: 'Active', variant: 'green' }, recalled: { label: 'Handed back', variant: 'gray' }, handed_on: { label: 'Handed on', variant: 'blue' },
  completed: { label: 'Lead closed', variant: 'gray' }, superseded: { label: 'Replaced', variant: 'yellow' }, permanent: { label: 'Permanent', variant: 'blue' },
}
const day = (iso: string | null) => (iso ? fmt.date(iso as any) : '—')
/** Date AND time, with the year — a hand-over is a point in time, not just a day. */
const at = (iso: string | null) => (iso ? new Date(iso).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—')
const who = (p?: { id: number; name: string } | null) => (p ? `${p.name} (staff #${p.id})` : '—')
const inDays = (n: number, from?: string | null) => { const d = from ? new Date(from) : new Date(); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }

type Staff = { id: number | string; name: string }
type Form = { type: 'temporary' | 'permanent'; to: string; ends_on: string; reason: string; notes: string; move_lead: boolean }

export default function LeadHandoverCard({ leadId, closed, canManage, staff, onChanged }: { leadId: number; closed: boolean; canManage: boolean; staff: Staff[]; onChanged: () => void }) {
  const [data, setData] = useState<HandoverHistory | null>(null)
  const [form, setForm] = useState<Form | null>(null)
  const [extend, setExtend] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => leadHandoverApi.history(leadId).then(r => setData(r.data)).catch(() => undefined), [leadId])
  useEffect(() => { void load() }, [load])

  const changed = () => { void load(); onChanged() }
  const start = (type: Form['type']) => setForm({ type, to: '', ends_on: inDays(2), reason: type === 'temporary' ? 'staff_on_leave' : 'admin_decision', notes: '', move_lead: true })

  const save = async () => {
    if (!form) return
    if (!form.to) { toast.error('Choose who takes over'); return }
    if (form.type === 'temporary' && !form.ends_on) { toast.error('Choose the last day of the cover'); return }
    setBusy(true)
    try {
      const r = await leadHandoverApi.create(leadId, { type: form.type, to_user_id: Number(form.to), ends_on: form.type === 'temporary' ? form.ends_on : undefined, reason: form.reason, notes: form.notes || undefined, move_lead: form.move_lead })
      toast.success(r.data.message); setForm(null); changed()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const recall = async () => {
    if (!data?.active) return
    setBusy(true)
    try { const r = await leadHandoverApi.recall(data.active.id); toast.success(r.data.message); changed() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const saveExtend = async () => {
    if (!data?.active || !extend) return
    setBusy(true)
    try { const r = await leadHandoverApi.extend(data.active.id, extend); toast.success(r.data.message); setExtend(null); changed() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!data) return null
  const a = data.active
  const handedOut = data.history.length > 0

  return (
    <div className="card p-5 space-y-3" data-testid="handover-card">
      <p className="text-sm font-semibold text-gray-800">Handover</p>
      <div className="grid grid-cols-2 gap-3 text-sm">
        <div><p className="text-[11px] uppercase tracking-wide text-gray-400">Original owner</p><p className="text-gray-800">{data.original_owner?.name ?? '—'}</p></div>
        <div><p className="text-[11px] uppercase tracking-wide text-gray-400">Handling now</p><p className="text-gray-800">{data.current_handler?.name ?? '—'}</p></div>
      </div>

      {a && (
        <div className="rounded-lg border border-green-200 bg-green-50 p-3 text-sm space-y-2">
          <p className="text-green-800"><b>{a.to?.name}</b> (staff #{a.to?.id}) is covering from <b>{at(a.starts_at)}</b> until <b>{at(a.ends_at)}</b>{a.moved_lead ? '' : ' (follow-ups only — the lead stays with its owner)'}</p>
          {canManage && (
            <div className="flex gap-2 flex-wrap">
              <Button size="sm" variant="secondary" loading={busy} onClick={recall}>Hand back now</Button>
              <Button size="sm" variant="secondary" onClick={() => setExtend(inDays(1, a.ends_at))}>Extend</Button>
            </div>
          )}
        </div>
      )}

      {canManage && !closed && (
        <div className="flex gap-2 flex-wrap">
          <Button size="sm" variant="secondary" onClick={() => start('temporary')}>{a ? '↪ Hand on to someone else' : '🕒 Cover temporarily'}</Button>
          <Button size="sm" variant="secondary" onClick={() => start('permanent')}>🔁 Transfer for good</Button>
        </div>
      )}

      {handedOut && (
        <ol className="space-y-2 border-l-2 border-gray-100 pl-3">
          {[...data.history].reverse().map(h => (
            <li key={h.id} className="text-xs text-gray-600">
              <div className="flex items-center gap-2 flex-wrap">
                <span className="font-medium text-gray-800">{h.from?.name ?? '—'} → {h.to?.name}</span>
                <Badge variant={STATUS[h.status].variant}>{STATUS[h.status].label}</Badge>
              </div>
              <p>{h.type === 'temporary' ? `Temporary, ${at(h.starts_at)} → ${at(h.ends_at)}` : `Permanent, ${at(h.starts_at)}`}{h.reason ? ` · ${HANDOVER_REASONS[h.reason] ?? h.reason}` : ''}{h.tasks ? ` · ${h.tasks} follow-up${h.tasks === 1 ? '' : 's'}` : ''}</p>
              <p className="text-gray-500">Staff changed: {who(h.from)} → {who(h.to)}{h.by ? ` · set by ${h.by.name}` : ''}</p>
              {h.notes && <p className="italic text-gray-500">“{h.notes}”</p>}
              {h.ended_at && h.status !== 'permanent' && <p className="text-gray-400">ended {at(h.ended_at)}</p>}
            </li>
          ))}
        </ol>
      )}

      <Modal open={!!form} onClose={() => setForm(null)} title={form?.type === 'temporary' ? 'Cover this lead temporarily' : 'Transfer this lead for good'} size="md"
        footer={<><Button variant="secondary" onClick={() => setForm(null)}>Cancel</Button><Button onClick={save} loading={busy}>{form?.type === 'temporary' ? 'Start cover' : 'Transfer'}</Button></>}>
        {form && (
          <div className="space-y-4">
            <p className="text-xs text-gray-500">
              {form.type === 'temporary'
                ? 'The lead\'s open follow-ups move to them until the last day, then come back to the original owner. Finished work stays with whoever did it.'
                : 'The lead and its open follow-ups move to them. The original owner stays on record.'}
            </p>
            <div>
              <label className="label">Who takes over *</label>
              <select className="select" value={form.to} onChange={e => setForm({ ...form, to: e.target.value })}>
                <option value="">Choose staff…</option>
                {staff.filter(s => String(s.id) !== String(data.current_handler?.id)).map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select>
            </div>
            {form.type === 'temporary' && (
              <div>
                <label className="label">Cover until (last day) *</label>
                <input type="date" className="input" min={inDays(0)} value={form.ends_on} onChange={e => setForm({ ...form, ends_on: e.target.value })} />
              </div>
            )}
            <div>
              <label className="label">Why *</label>
              <select className="select" value={form.reason} onChange={e => setForm({ ...form, reason: e.target.value })}>
                {Object.entries(HANDOVER_REASONS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
              </select>
            </div>
            {form.type === 'temporary' && (
              <label className="flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" className="mt-0.5" checked={form.move_lead} onChange={e => setForm({ ...form, move_lead: e.target.checked })} />
                <span>Move the lead to them too<span className="block text-xs text-gray-400">Off = only the follow-ups move; the lead stays in the owner's list.</span></span></label>
            )}
            <div>
              <label className="label">Note for them</label>
              <textarea className="input" rows={3} maxLength={1000} placeholder="Where things stand, what to say next…" value={form.notes} onChange={e => setForm({ ...form, notes: e.target.value })} />
            </div>
          </div>
        )}
      </Modal>

      <Modal open={extend !== null} onClose={() => setExtend(null)} title="Extend the cover" size="sm"
        footer={<><Button variant="secondary" onClick={() => setExtend(null)}>Cancel</Button><Button onClick={saveExtend} loading={busy}>Extend</Button></>}>
        <label className="label">New last day</label>
        <input type="date" className="input" min={inDays(0)} value={extend ?? ''} onChange={e => setExtend(e.target.value)} />
        <p className="text-xs text-gray-400 mt-1">Currently until {day(a?.ends_at ?? null)}.</p>
      </Modal>
    </div>
  )
}
