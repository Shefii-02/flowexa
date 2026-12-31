// Follow-up tasks on one lead: a date, a priority and a note. A lead has ONE live follow-up — adding a new one cancels the earlier open one
// (it stays in the list, struck through, with the reason) and a warning says so before and after saving.
import { confirmDialog } from '@/lib/confirmDialog'
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Button } from '@/components/ui'
import { fmt, getError, priorityConfig } from '@/utils'
import { useLeadPriorities } from '@/hooks/useLeadPriorities'
import LeadTimeline, { ViewToggle, useTimelineMode, dateTimeLabel, Legend, type Tone, type TimelineItem } from './LeadTimeline'
import { ListSkeleton } from '@/components/ui'

type Task = { id: number; title: string; description: string | null; priority: string; status: 'open' | 'done' | 'cancelled'; due_at: string | null; cancel_reason: string | null; assignee?: { name: string } | null; creator?: { name: string } | null }

const toLocal = (d: Date) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16)
const tomorrow9 = () => { const d = new Date(); d.setDate(d.getDate() + 1); d.setHours(9, 0, 0, 0); return toLocal(d) }

export default function LeadFollowUps({ leadId, assignedTo, reloadKey = 0, onChanged, closed = false }: { leadId: number; assignedTo?: number | null; reloadKey?: number; onChanged?: () => void; closed?: boolean }) {
  const { keys: PRIORITIES } = useLeadPriorities()
  const [rows, setRows] = useState<Task[] | null>(null)
  const [f, setF] = useState({ due: tomorrow9(), priority: 'medium', note: '' })
  const [busy, setBusy] = useState(false)
  const [mode, setMode] = useTimelineMode('followups')

  const load = useCallback(() => {
    api.get('/crm/tasks', { params: { tab: 'followup', lead_id: leadId } }).then((r) => setRows(r.data.data ?? [])).catch((e) => toast.error(getError(e)))
  }, [leadId])
  useEffect(() => { load() }, [load, reloadKey])

  const toneOf = (t: Task): Tone => {
    if (t.status === 'done') return 'done'
    if (t.status === 'cancelled') return 'cancelled'
    if (!t.due_at) return 'upcoming'
    const d = new Date(t.due_at), now = new Date()
    if (d.toDateString() === now.toDateString()) return d < now ? 'missed' : 'today'   // today but the time has passed = missed
    return d < now ? 'missed' : 'upcoming'
  }
  const BADGE: Record<Tone, string> = { missed: 'Missed', today: 'Today', upcoming: 'Upcoming', done: 'Done', cancelled: 'Cancelled' }

  const open = (rows ?? []).filter((t) => t.status === 'open')

  const add = async () => {
    if (!f.due) return toast.error('Pick the follow-up date.')
    setBusy(true)
    try {
      const { data } = await api.post('/crm/tasks', {
        type: 'followup', lead_id: leadId, title: f.note.trim().slice(0, 60) || 'Follow up', description: f.note.trim() || undefined,
        priority: f.priority, due_at: f.due,   // the wall-clock time as picked (the company's own time) — converting to UTC here stored it 5½ h early ...(assignedTo ? { assigned_to: assignedTo } : {}),
      })
      const gone: { due_at: string | null; note: string | null }[] = data.cancelled ?? []
      toast.success('Follow-up added.')
      if (gone.length) toast(`⚠️ The earlier follow-up${gone.length > 1 ? 's were' : ' was'} cancelled: ${gone.map((g) => `${g.due_at ? fmt.date(g.due_at) : 'no date'}${g.note ? ` — “${g.note}”` : ''}`).join('; ')}`, { duration: 7000 })
      setF({ due: tomorrow9(), priority: f.priority, note: '' })
      load(); onChanged?.()   // booking a follow-up can move the lead to Follow-up — reload the lead so the pipeline shows it
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const act = async (t: Task, status: 'done' | 'cancelled') => {
    try { await api.patch(`/crm/tasks/${t.id}`, { status }); load() } catch (e) { toast.error(getError(e)) }
  }

  return (
    <div className="space-y-4">
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">

        {/* a closed lead (enrolled / lost) has nothing left to follow up: no new follow-up can be added (the list below stays for the history) */}
        {!closed && <div className="card p-5 space-y-3">
          <p className="text-sm font-semibold text-gray-800">Add a follow-up</p>
          {open.length > 0 && (
            <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" data-testid="followup-warning">
              ⚠️ This lead already has a follow-up{open[0].due_at ? ` on ${fmt.date(open[0].due_at)}` : ''}{open[0].description ? ` (“${open[0].description}”)` : ''}.
              Adding a new one will <b>cancel</b> it — a lead keeps one live follow-up.
            </div>
          )}
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <label className="text-xs text-gray-600">Follow-up date &amp; time
              <input type="datetime-local" className="input mt-1" value={f.due} onChange={(e) => setF({ ...f, due: e.target.value })} /></label>
            <label className="text-xs text-gray-600">Priority
              <select className="input mt-1" value={f.priority} onChange={(e) => setF({ ...f, priority: e.target.value })}>
                {PRIORITIES.map((k) => <option key={k} value={k}>{priorityConfig[k].label}</option>)}
              </select></label>
            <div className="flex items-end"><Button loading={busy} onClick={add} className="w-full justify-center">{open.length ? 'Replace follow-up' : 'Add follow-up'}</Button></div>
          </div>
          <label className="text-xs text-gray-600 block">Note
            <textarea className="input mt-1" rows={2} placeholder="e.g. call tomorrow about the fee — they asked for a discount" value={f.note} onChange={(e) => setF({ ...f, note: e.target.value })} /></label>
        </div>}

        <div className="card p-5">
          <div className="flex items-center justify-between mb-3">
            <p className="text-sm font-semibold text-gray-800">Follow-ups</p>
            <ViewToggle mode={mode} onChange={setMode} />
          </div>
          {mode === 'timeline' && <div className="mb-3"><Legend /></div>}
          {!rows ? <ListSkeleton rows={4} /> : (
            <LeadTimeline mode={mode} variant="followup" empty="No follow-ups on this lead yet." items={rows.map((t): TimelineItem => ({
              id: t.id,
              at: t.due_at,
              who: t.assignee?.name ?? t.creator?.name,
              tone: toneOf(t),
              badge: BADGE[toneOf(t)],
              muted: t.status === 'cancelled',
              title: <span className={t.status === 'cancelled' ? 'line-through text-gray-400' : ''}>{t.description || 'Follow up'}</span>,
              rows: [
                ['Scheduled Date', t.due_at ? dateTimeLabel(t.due_at) : 'No date'],
                ['Remark', t.description || '—'],
                ['Priority', <span key="p" className={`badge ${priorityConfig[t.priority].badge}`}>{priorityConfig[t.priority].label}</span>],
                ['Status', t.status === 'cancelled' ? `Cancelled — ${t.cancel_reason ?? 'no reason given'}` : t.status === 'done' ? 'Done' : <span key="s" className="text-red-600">Pending</span>],
              ],
              actions: t.status === 'open' ? (
                <div className="flex gap-1.5">
                  <button className="text-xs text-green-700 hover:underline" onClick={() => act(t, 'done')}>Done</button>
                  <button className="text-xs text-red-600 hover:underline" onClick={async () => (await confirmDialog('Cancel this follow-up?')) && act(t, 'cancelled')}>Cancel</button>
                </div>) : undefined,
            }))} />
          )}
        </div>
      </div>
    </div>
  )
}
