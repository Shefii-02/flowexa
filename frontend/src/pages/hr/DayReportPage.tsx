// End-of-day report: today's numbers worked out for me, a note of my own, and one button to send it to the people I report to.
// The team view (HR Admin → Day Reports) lists everyone's report for a day.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Button, Spinner } from '@/components/ui'
import { fmt, getError, todayLocal } from '@/utils'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
const hm = (m: number) => `${Math.floor(m / 60)}h ${m % 60}m`
const TILES = (s: any): [string, string | number, string][] => [
  ['Calls made', s.calls, 'from-sky-500 to-blue-600'], ['Connected', s.connected, 'from-emerald-500 to-teal-600'], ['Follow-ups done', s.followups_done, 'from-indigo-500 to-violet-600'],
  ['Still pending', s.followups_pending, 'from-amber-400 to-orange-500'], ['New leads', s.new_leads, 'from-fuchsia-500 to-purple-600'], ['Converted', s.conversions, 'from-green-500 to-emerald-600'],
  ['Sales', inr(s.sales_amount), 'from-rose-500 to-red-600'], ['Worked', hm(s.worked_minutes), 'from-gray-600 to-gray-800'],
]

export default function DayReportPage() {
  const [date, setDate] = useState(todayLocal())
  const [d, setD] = useState<any>(null)
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => { setD(null); api.get('/hr/day-report', { params: { date } }).then(r => { setD(r.data); setNote(r.data.note ?? '') }).catch(e => toast.error(getError(e))) }, [date])
  useEffect(() => { load() }, [load])
  const send = async () => {
    setBusy(true)
    try { const r = await api.post('/hr/day-report', { date, note: note.trim() || null }); toast.success(r.data.message); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  if (!d) return <div className="flex justify-center py-16"><Spinner size="lg" /></div>
  return (
    <div className="max-w-3xl mx-auto space-y-5 pb-10">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h1 className="page-title">📝 My Day Report</h1><p className="page-sub">{fmt.date(d.date)} — your numbers and a note, sent to {d.goes_to?.length ? d.goes_to.join(', ') : 'your manager'}</p></div>
        <input type="date" className="input" max={todayLocal()} value={date} onChange={e => setDate(e.target.value)} />
      </div>
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">{TILES(d.stats).map(([l, v, c]) => <div key={l} className={`rounded-2xl text-white p-3.5 bg-gradient-to-br ${c}`}><div className="text-[11px] text-white/80">{l}</div><div className="text-2xl font-bold">{v}</div></div>)}</div>
      <div className="bg-white border border-gray-100 rounded-2xl shadow-sm p-4 space-y-3">
        <label className="text-sm font-medium text-gray-700">Your note <span className="font-normal text-gray-400">— what went well, what is stuck, what you need</span>
          <textarea className="textarea w-full mt-1" rows={4} maxLength={2000} value={note} onChange={e => setNote(e.target.value)} placeholder="e.g. 3 site visits done; Mr. Rao wants a revised quote tomorrow…" /></label>
        <div className="flex items-center justify-between">
          <span className="text-xs text-gray-500">{d.sent_at ? `✅ ${d.auto ? 'Sent automatically' : 'Sent'} ${new Date(d.sent_at).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })} — you can send it again after adding to it` : 'Not sent yet — if you forget, it is sent for you at 8:30 pm on days you worked.'}</span>
          <Button onClick={send} loading={busy}>{d.sent_at ? 'Send again' : 'Send report'}</Button>
        </div>
      </div>
    </div>
  )
}
