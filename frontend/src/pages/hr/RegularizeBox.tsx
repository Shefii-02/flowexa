// "Fix a missed punch": ask a manager to correct a day's clock-in / clock-out, and see how those requests went.
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { getError, todayLocal, fmt } from '@/utils'

type Reg = { id: number; work_date: string; clock_in_time: string | null; clock_out_time: string | null; reason: string; status: string; review_note: string | null }
const pill = (s: string) => s === 'approved' ? 'bg-green-100 text-green-700' : s === 'rejected' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'
const inp = 'w-full border border-gray-300 rounded-lg px-3 py-2 text-sm'

export default function RegularizeBox({ date, onClose }: { date?: string | null; onClose?: () => void }) {
  const [rows, setRows] = useState<Reg[]>([])
  const [open, setOpen] = useState(!!date)
  const [f, setF] = useState({ work_date: date ?? '', clock_in_time: '', clock_out_time: '', reason: '' })
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => { api.get('/hr/attendance/regularizations', { _quiet403: true } as any).then(r => setRows(r.data?.data ?? [])).catch(() => {}) }, [])
  useEffect(() => { load() }, [load])
  useEffect(() => { if (date) { setF(p => ({ ...p, work_date: date })); setOpen(true) } }, [date])

  const send = async () => {
    setBusy(true)
    try {
      await api.post('/hr/attendance/regularize', { ...f, clock_in_time: f.clock_in_time || undefined, clock_out_time: f.clock_out_time || undefined })
      toast.success('Correction requested — a manager will review it.')
      setOpen(false); setF({ work_date: '', clock_in_time: '', clock_out_time: '', reason: '' }); load(); onClose?.()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between">
        <p className="text-xs font-medium text-gray-500">Forgot to clock in or out?</p>
        <button onClick={() => setOpen(v => !v)} className="text-xs text-indigo-600 hover:underline">{open ? 'Close' : 'Fix a missed punch'}</button>
      </div>
      {open && (
        <div className="bg-white border border-gray-200 rounded-xl p-4 space-y-3">
          <div className="grid sm:grid-cols-3 gap-3">
            <label className="text-xs text-gray-500">Day<input type="date" value={f.work_date} max={todayLocal(-1)} onChange={e => setF(p => ({ ...p, work_date: e.target.value }))} className={`${inp} mt-1`} /></label>
            <label className="text-xs text-gray-500">Correct clock-in<input type="time" value={f.clock_in_time} onChange={e => setF(p => ({ ...p, clock_in_time: e.target.value }))} className={`${inp} mt-1`} /></label>
            <label className="text-xs text-gray-500">Correct clock-out<input type="time" value={f.clock_out_time} onChange={e => setF(p => ({ ...p, clock_out_time: e.target.value }))} className={`${inp} mt-1`} /></label>
          </div>
          <textarea value={f.reason} onChange={e => setF(p => ({ ...p, reason: e.target.value }))} rows={2} placeholder="What happened? (required)" className={`${inp} resize-none`} />
          <button onClick={send} disabled={busy || !f.work_date || !f.reason.trim() || (!f.clock_in_time && !f.clock_out_time)} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium disabled:opacity-40">Send for approval</button>
        </div>
      )}
      {rows.length > 0 && (
        <div className="space-y-1.5">
          {rows.slice(0, 6).map(r => (
            <div key={r.id} className="flex items-center justify-between text-xs bg-white border border-gray-100 rounded-lg px-3 py-2">
              <span>{fmt.date(String(r.work_date).slice(0, 10))} · {[r.clock_in_time && `in ${r.clock_in_time.slice(0, 5)}`, r.clock_out_time && `out ${r.clock_out_time.slice(0, 5)}`].filter(Boolean).join(' · ')}{r.review_note ? ` · “${r.review_note}”` : ''}</span>
              <span className={`px-2 py-0.5 rounded-full ${pill(r.status)}`}>{r.status}</span>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}
