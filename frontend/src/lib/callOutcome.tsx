// "How did it go?" — the call-outcome popup. Used when a follow-up is marked done and after a click-to-call, so every call is logged
// (the numbers behind Sales Activity and the staff reports) without opening the lead. <CallOutcomeHost /> is mounted once in DashboardLayout.
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Button, Modal } from '@/components/ui'
import { getError } from '@/utils'

export type CallTarget = { leadId: number; name: string; taskId?: number | null; phone?: string | null; kind?: 'call' | 'whatsapp' }
type Pending = { t: CallTarget; resolve: (done: boolean) => void }

let push: ((p: Pending) => void) | null = null
const waiting: Pending[] = []

/** Opens the outcome popup; resolves true once the call was logged (and the follow-up task, if any, completed). */
export function askCallOutcome(t: CallTarget): Promise<boolean> {
  return new Promise((resolve) => { const p = { t, resolve }; if (push) push(p); else waiting.push(p) })
}

/** Dials with the phone / default calling app, then asks how it went as soon as the person comes back to this tab. */
export function startCall(t: CallTarget & { phone: string }) {
  window.location.href = `tel:${t.phone}`
  const onBack = () => { if (document.visibilityState === 'visible') { cleanup(); setTimeout(() => void askCallOutcome(t), 400) } }
  const cleanup = () => { document.removeEventListener('visibilitychange', onBack); window.removeEventListener('focus', onBack); clearTimeout(timer) }
  const timer = setTimeout(cleanup, 10 * 60 * 1000)   // no answer to the prompt after 10 minutes: stop waiting
  setTimeout(() => { document.addEventListener('visibilitychange', onBack); window.addEventListener('focus', onBack) }, 1500)   // not for the focus change of opening the dialer itself
}

const OUTCOMES: [string, string][] = [['connected', 'Spoke to them'], ['interested', 'Interested'], ['callback', 'Asked to call back'], ['not_interested', 'Not interested'], ['not_reachable', 'No answer / not reachable'], ['wrong_number', 'Wrong number']]
const tomorrow10 = () => { const d = new Date(); d.setDate(d.getDate() + 1); d.setHours(10, 0, 0, 0); const p = (n: number) => String(n).padStart(2, '0'); return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}` }

export function CallOutcomeHost() {
  const [queue, setQueue] = useState<Pending[]>([])
  const [f, setF] = useState({ outcome: 'connected', minutes: '', notes: '', next: '' })
  const [busy, setBusy] = useState(false)
  useEffect(() => { push = (p) => setQueue((q) => [...q, p]); if (waiting.length) setQueue((q) => [...q, ...waiting.splice(0)]); return () => { push = null } }, [])
  const cur = queue[0]
  useEffect(() => { if (cur) setF({ outcome: 'connected', minutes: '', notes: '', next: '' }) }, [cur?.t.leadId, cur?.t.taskId])   // eslint-disable-line react-hooks/exhaustive-deps
  const needsNext = f.outcome === 'callback' || f.outcome === 'interested'
  const finish = (ok: boolean) => { cur?.resolve(ok); setQueue((q) => q.slice(1)) }

  const save = async () => {
    if (!cur) return
    if (needsNext && !f.next) { toast.error('Pick when to follow up next.'); return }
    setBusy(true)
    try {
      await api.post(`/leads/${cur.t.leadId}/activities`, {
        kind: cur.t.kind ?? 'call', outcome: f.outcome, notes: f.notes.trim() || undefined,
        duration_seconds: f.minutes ? Math.round(Number(f.minutes) * 60) : undefined,
        next_follow_up_at: f.next ? new Date(f.next).toISOString().slice(0, 19).replace('T', ' ') : undefined,
      })
      // the logged call books the next follow-up itself (which replaces this one); with none booked, this follow-up is simply finished
      if (cur.t.taskId && !f.next) { try { await api.post(`/tasks/${cur.t.taskId}/toggle`) } catch { /* already done */ } }
      toast.success(f.next ? 'Logged — next follow-up booked.' : 'Call logged.')
      finish(true)
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const skip = async () => {   // finish the follow-up with no call logged
    if (cur?.t.taskId) { try { await api.post(`/tasks/${cur.t.taskId}/toggle`) } catch { /* ignore */ } finish(true) } else finish(false)
  }

  return (
    <Modal open={!!cur} onClose={() => finish(false)} title={cur ? `How did it go with ${cur.t.name}?` : ''} size="sm"
      footer={<div className="flex items-center justify-between w-full">
        <button type="button" onClick={skip} className="text-xs text-gray-400 hover:text-gray-600">{cur?.t.taskId ? 'Just mark done' : 'Not now'}</button>
        <div className="flex gap-2"><Button variant="secondary" onClick={() => finish(false)}>Cancel</Button><Button onClick={save} loading={busy}>Save</Button></div></div>}>
      <div className="space-y-3 text-sm">
        <div className="grid grid-cols-2 gap-1.5">
          {OUTCOMES.map(([k, l]) => <button key={k} type="button" onClick={() => setF({ ...f, outcome: k })}
            className={`px-2 py-2 rounded-lg border text-xs text-left ${f.outcome === k ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white border-gray-200 text-gray-700 hover:bg-gray-50'}`}>{l}</button>)}
        </div>
        <div className="grid grid-cols-3 gap-2">
          <label className="text-xs text-gray-500">Minutes<input type="number" min={0} className="input w-full mt-1" value={f.minutes} onChange={(e) => setF({ ...f, minutes: e.target.value })} /></label>
          <label className="text-xs text-gray-500 col-span-2">Next follow-up{needsNext ? ' *' : ''}
            <input type="datetime-local" className="input w-full mt-1" value={f.next} min={new Date().toISOString().slice(0, 16)} onChange={(e) => setF({ ...f, next: e.target.value })} /></label>
        </div>
        <div className="flex gap-1.5 text-[11px]">
          <button type="button" className="text-indigo-600 hover:underline" onClick={() => setF({ ...f, next: tomorrow10() })}>Tomorrow 10:00</button>
        </div>
        <textarea className="textarea w-full" rows={2} maxLength={500} placeholder="Note (optional)" value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} />
      </div>
    </Modal>
  )
}
