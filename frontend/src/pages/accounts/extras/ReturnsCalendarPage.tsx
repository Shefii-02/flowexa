import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { useCanManage } from '../shared'

type Item = { id: number | null; return: string; period: string; label: string; due_date: string; standard_due_date: string; overridden: boolean; days_left: number; filed_on: string | null; arn: string | null; status: 'filed' | 'overdue' | 'due_soon' | 'upcoming' }
type Cal = { settings: { gst_filing: string; gstr1_due_day: number; gstr3b_due_day: number; gst_lock_on_filing: boolean; registered: boolean; locked_until: string | null }; items: Item[]; next: Item | null }
const STYLE = { filed: 'bg-green-50 text-green-700', overdue: 'bg-red-50 text-red-700', due_soon: 'bg-amber-50 text-amber-700', upcoming: 'bg-gray-100 text-gray-600' }
const fmt = (d: string) => new Date(d).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })

/** GST returns calendar: every GSTR-1 and GSTR-3B period with its due date (your own filing days, any government extension), mark one filed with its ARN, and — if you chose — close the books up to it. */
function CalendarView() {
  const canManage = useCanManage()
  const [c, setC] = useState<Cal | null>(null)
  const [filing, setFiling] = useState<Item | null>(null)
  const [f, setF] = useState({ filed_on: new Date().toISOString().slice(0, 10), arn: '' })
  const load = useCallback(() => { api.get('/accounts/gst-calendar').then(r => setC(r.data)).catch(() => toast.error('Could not load the calendar.')) }, [])
  useEffect(() => { load() }, [load])
  const file = async () => {
    if (!filing) return
    try { const r = await api.post('/accounts/gst-filings', { return: filing.return, period: filing.period, ...f, arn: f.arn || null }); toast.success(r.data.message, { duration: 6000 }); setFiling(null); load() }
    catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not save.') }
  }
  const unfile = async (i: Item) => { if (!i.id || !window.confirm(`Mark ${i.return} for ${i.label} as not filed?`)) return; await api.delete(`/accounts/gst-filings/${i.id}`); load() }
  const extend = async (i: Item) => {
    const v = window.prompt(`New due date for ${i.return} (${i.label}) as notified by the government — YYYY-MM-DD, or leave empty to go back to ${fmt(i.standard_due_date)}:`, i.overridden ? i.due_date : '')
    if (v === null) return
    try { await api.post('/accounts/gst-due-date', { return: i.return, period: i.period, due_date: v || null }); load() } catch { toast.error('Enter the date as YYYY-MM-DD.') }
  }
  if (!c) return <div className="flex justify-center py-16"><Spinner /></div>
  if (!c.settings.registered) return <p className="text-sm text-gray-500">GST returns apply to GST-registered businesses. Mark yours as registered (with its GSTIN) in <a className="text-indigo-600 underline" href="/accounts/settings">Accounting settings</a>.</p>
  return (
    <div className="space-y-4">
      <div className="bg-white border border-gray-200 rounded-xl p-4 text-sm flex flex-wrap gap-x-8 gap-y-1">
        <span>Filing: <b className="capitalize">{c.settings.gst_filing}</b></span><span>GSTR-1 due on the <b>{c.settings.gstr1_due_day}th</b></span><span>GSTR-3B due on the <b>{c.settings.gstr3b_due_day}th</b></span>
        <span>Close the books when GSTR-3B is filed: <b>{c.settings.gst_lock_on_filing ? 'yes' : 'no'}</b></span>{c.settings.locked_until && <span>Books closed up to <b>{fmt(c.settings.locked_until)}</b></span>}
        <a href="/accounts/settings" className="text-indigo-600 underline ml-auto">Change schedule</a>
      </div>
      {c.next && <div className={`rounded-xl border px-4 py-3 text-sm ${c.next.status === 'overdue' ? 'bg-red-50 border-red-200 text-red-700' : 'bg-amber-50 border-amber-200 text-amber-800'}`}>Next to file: <b>{c.next.return}</b> for {c.next.label} — {c.next.days_left < 0 ? `overdue by ${Math.abs(c.next.days_left)} days` : c.next.days_left === 0 ? 'due today' : `due in ${c.next.days_left} days`} ({fmt(c.next.due_date)})</div>}
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Return', 'Period', 'Due date', 'Status', 'Filed', ''].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{c.items.length === 0 && <tr><td colSpan={6} className="px-3 py-6 text-center text-gray-400">No sales or purchases booked yet — the calendar starts with your first transaction.</td></tr>}
            {c.items.map(i => (
              <tr key={i.return + i.period} className="border-b border-gray-50">
                <td className="px-3 py-2 font-medium">{i.return}</td><td className="px-3">{i.label}</td>
                <td className="px-3">{fmt(i.due_date)}{i.overridden && <span className="ml-1 text-[10px] px-1.5 py-0.5 rounded bg-blue-50 text-blue-700" title={`Standard day: ${fmt(i.standard_due_date)}`}>extended</span>}</td>
                <td className="px-3"><span className={`text-xs px-2 py-0.5 rounded-full ${STYLE[i.status]}`}>{i.status === 'filed' ? 'Filed' : i.status === 'overdue' ? `Overdue ${Math.abs(i.days_left)}d` : i.status === 'due_soon' ? `Due in ${i.days_left}d` : 'Upcoming'}</span></td>
                <td className="px-3 text-xs text-gray-500">{i.filed_on ? `${fmt(i.filed_on)}${i.arn ? ' · ' + i.arn : ''}` : '—'}</td>
                <td className="px-3 text-right whitespace-nowrap">{canManage && (i.status === 'filed'
                  ? <button onClick={() => unfile(i)} className="text-xs text-gray-400 hover:text-red-600">Not filed</button>
                  : <><button onClick={() => { setFiling(i); setF({ filed_on: new Date().toISOString().slice(0, 10), arn: '' }) }} className="text-xs text-indigo-600 hover:underline">Mark filed</button><button onClick={() => extend(i)} className="ml-3 text-xs text-gray-500 hover:underline">Extended?</button></>)}</td>
              </tr>))}</tbody></table>
      </div>
      {filing && (
        <div className="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4" onClick={e => e.target === e.currentTarget && setFiling(null)}>
          <div className="bg-white rounded-xl shadow-xl w-full max-w-sm p-5 space-y-3">
            <h3 className="text-sm font-semibold">{filing.return} for {filing.label} — mark as filed</h3>
            <label className="block text-xs text-gray-500">Filed on<input type="date" max={new Date().toISOString().slice(0, 10)} value={f.filed_on} onChange={e => setF({ ...f, filed_on: e.target.value })} className="block w-full mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm" /></label>
            <label className="block text-xs text-gray-500">ARN (optional)<input value={f.arn} onChange={e => setF({ ...f, arn: e.target.value })} placeholder="AA3212345678901" className="block w-full mt-1 border border-gray-200 rounded-lg px-2 py-1.5 text-sm" /></label>
            {filing.return === 'GSTR-3B' && c.settings.gst_lock_on_filing && <p className="text-xs text-amber-700 bg-amber-50 rounded p-2">Filing GSTR-3B will close the books up to the end of {filing.label}.</p>}
            <div className="flex justify-end gap-2"><button onClick={() => setFiling(null)} className="text-sm px-3 py-1.5 rounded-lg border border-gray-200">Cancel</button><button onClick={file} className="text-sm px-3 py-1.5 rounded-lg bg-indigo-600 text-white">Save</button></div>
          </div>
        </div>)}
    </div>
  )
}
export default function ReturnsCalendarPage() { return <AccountsPageFrame path="returns-calendar"><CalendarView /></AccountsPageFrame> }
