// My leave: balances (yearly or monthly accrual, carried forward, encashed), request leave / a half day, claim comp-off, ask to encash.
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { fmt, getError, todayLocal } from '@/utils'

type Bal = {
  id: number; name: string; is_paid: boolean; color: string; is_comp_off?: boolean; encashable?: boolean; accrual?: string; carry_forward_days?: number
  unlimited: boolean; entitled: number; carried: number; used: number; pending: number; encashed: number; available: number | null; max_days_per_year?: number | null
}
type Req = { id: number; start_date: string; end_date: string; days: number; half_day?: boolean; half_day_session?: string | null; status: string; reason: string | null; review_note: string | null; leave_type?: { name: string } | null }

const inp = 'w-full border border-gray-300 rounded-lg px-3 py-2 text-sm'
const pill = (s: string) => s === 'approved' || s === 'paid' ? 'bg-green-100 text-green-700' : s === 'rejected' ? 'bg-red-100 text-red-700' : s === 'cancelled' ? 'bg-gray-100 text-gray-400' : 'bg-amber-100 text-amber-700'
const n = (v: number) => String(Math.round(v * 10) / 10)

export default function LeaveTab() {
  const [types, setTypes] = useState<Bal[]>([])
  const [requests, setRequests] = useState<Req[]>([])
  const [comp, setComp] = useState<any[]>([])
  const [enc, setEnc] = useState<any[]>([])
  const [panel, setPanel] = useState<'leave' | 'comp' | 'enc' | null>(null)
  const [form, setForm] = useState({ leave_type_id: '', start_date: '', end_date: '', half_day: false, half_day_session: 'first_half', reason: '' })
  const [cf, setCf] = useState({ worked_on: '', days: '1', reason: '' })
  const [ef, setEf] = useState({ leave_type_id: '', days: '' })

  const load = useCallback(() => {
    api.get('/hr/leave/types').then(r => setTypes(r.data?.data ?? [])).catch(() => {})
    api.get('/hr/leave', { params: { scope: 'mine' } }).then(r => setRequests(r.data?.data ?? [])).catch(() => {})
    api.get('/hr/comp-off').then(r => setComp(r.data?.data ?? [])).catch(() => {})
    api.get('/hr/leave/encashments').then(r => setEnc(r.data?.data ?? [])).catch(() => {})
  }, [])
  useEffect(() => { load() }, [load])

  const run = async (fn: () => Promise<any>, ok: string, after?: () => void) => {
    try { await fn(); toast.success(ok); after?.(); load() } catch (e) { toast.error(getError(e)) }
  }
  const submit = () => {
    if (!form.leave_type_id || !form.start_date || !form.end_date) { toast.error('Fill all fields'); return }
    run(() => api.post('/hr/leave', { leave_type_id: Number(form.leave_type_id), start_date: form.start_date, end_date: form.end_date,
      half_day: form.half_day, half_day_session: form.half_day ? form.half_day_session : undefined, reason: form.reason || undefined }),
      'Leave requested.', () => { setPanel(null); setForm({ leave_type_id: '', start_date: '', end_date: '', half_day: false, half_day_session: 'first_half', reason: '' }) })
  }
  const cancel = (id: number) => run(() => api.post(`/hr/leave/${id}/cancel`), 'Cancelled.')
  const encashable = types.filter(t => t.encashable && !t.unlimited && (t.available ?? 0) > 0)

  return (
    <div className="space-y-4">
      {/* balances */}
      <div className="grid grid-cols-2 md:grid-cols-3 gap-3">
        {types.map(t => (
          <div key={t.id} className="bg-white border border-gray-200 rounded-xl p-3">
            <div className="flex items-center justify-between"><span className="text-sm font-medium">{t.name}</span><span className="text-[10px] text-gray-400">{t.is_paid ? 'paid' : 'unpaid'}</span></div>
            <div className="mt-1 text-2xl font-semibold text-gray-900">{t.unlimited ? '∞' : n(t.available ?? 0)}<span className="text-xs font-normal text-gray-400 ml-1">{' '}{t.unlimited ? (t.is_paid ? 'no cap' : 'unpaid') : (t.is_comp_off ? 'days earned' : 'days left')}</span></div>
            <p className="mt-1 text-[11px] leading-snug text-gray-500">
              {t.unlimited ? `${n(t.used)} taken${t.pending ? ` · ${n(t.pending)} waiting` : ''}` : <>
                {t.is_comp_off ? `${n(t.entitled)} earned` : `${n(t.entitled)} ${t.accrual === 'monthly' ? 'accrued so far' : 'this year'}`}
                {t.carried > 0 && ` · ${n(t.carried)} carried over`} · {n(t.used)} taken{t.pending > 0 && ` · ${n(t.pending)} waiting`}{t.encashed > 0 && ` · ${n(t.encashed)} encashed`}</>}
            </p>
          </div>
        ))}
        {types.length === 0 && <p className="col-span-full text-sm text-gray-400">No leave types set up yet.</p>}
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <button onClick={() => setPanel(panel === 'leave' ? null : 'leave')} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium">+ Request leave</button>
        <button onClick={() => setPanel(panel === 'comp' ? null : 'comp')} className="px-4 py-2 border border-indigo-200 text-indigo-700 rounded-lg text-sm font-medium">Claim comp-off</button>
        {encashable.length > 0 && <button onClick={() => setPanel(panel === 'enc' ? null : 'enc')} className="px-4 py-2 border border-indigo-200 text-indigo-700 rounded-lg text-sm font-medium">Encash leave</button>}
        <Link to="/hr/leave-calendar" className="ml-auto text-sm text-indigo-600 hover:underline">🗓️ Team leave calendar</Link>
      </div>

      {panel === 'leave' && (
        <div className="bg-white border border-gray-200 rounded-xl p-4 space-y-3">
          <select value={form.leave_type_id} onChange={e => setForm(p => ({ ...p, leave_type_id: e.target.value }))} className={inp}>
            <option value="">Leave type</option>
            {types.map(t => <option key={t.id} value={t.id} disabled={!t.unlimited && (t.available ?? 0) <= 0}>{t.name}{t.is_paid ? ' (paid)' : ' (unpaid)'}{!t.unlimited ? ` — ${n(t.available ?? 0)} left` : ''}</option>)}
          </select>
          <div className="grid grid-cols-2 gap-3">
            <input type="date" value={form.start_date} onChange={e => setForm(p => ({ ...p, start_date: e.target.value, end_date: p.half_day ? e.target.value : p.end_date }))} className={inp} />
            <input type="date" value={form.end_date} disabled={form.half_day} onChange={e => setForm(p => ({ ...p, end_date: e.target.value }))} className={`${inp} disabled:bg-gray-50`} />
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <label className="text-xs text-gray-600 flex items-center gap-1.5"><input type="checkbox" checked={form.half_day} onChange={e => setForm(p => ({ ...p, half_day: e.target.checked, end_date: e.target.checked ? p.start_date : p.end_date }))} /> Half day</label>
            {form.half_day && (
              <select value={form.half_day_session} onChange={e => setForm(p => ({ ...p, half_day_session: e.target.value }))} className="border border-gray-300 rounded-lg px-2 py-1 text-xs">
                <option value="first_half">First half (morning)</option><option value="second_half">Second half (afternoon)</option>
              </select>
            )}
          </div>
          <textarea value={form.reason} onChange={e => setForm(p => ({ ...p, reason: e.target.value }))} rows={2} placeholder="Reason" className={`${inp} resize-none`} />
          <button onClick={submit} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium">Submit</button>
        </div>
      )}

      {panel === 'comp' && (
        <div className="bg-white border border-gray-200 rounded-xl p-4 space-y-3">
          <p className="text-xs text-gray-500">Worked on a weekly off or a holiday? Claim a day off in return — within 60 days, and you must have clocked in that day. Once approved it appears as “Comp Off” days you can take as leave.</p>
          <div className="grid grid-cols-2 gap-3">
            <input type="date" value={cf.worked_on} max={todayLocal()} onChange={e => setCf(p => ({ ...p, worked_on: e.target.value }))} className={inp} />
            <select value={cf.days} onChange={e => setCf(p => ({ ...p, days: e.target.value }))} className={inp}><option value="1">Full day</option><option value="0.5">Half day</option></select>
          </div>
          <input value={cf.reason} onChange={e => setCf(p => ({ ...p, reason: e.target.value }))} placeholder="What did you work on? (optional)" className={inp} />
          <button onClick={() => run(() => api.post('/hr/comp-off', { ...cf, days: Number(cf.days) }), 'Comp-off requested.', () => { setPanel(null); setCf({ worked_on: '', days: '1', reason: '' }) })} disabled={!cf.worked_on}
            className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium disabled:opacity-40">Submit</button>
        </div>
      )}

      {panel === 'enc' && (
        <div className="bg-white border border-gray-200 rounded-xl p-4 space-y-3">
          <p className="text-xs text-gray-500">Get paid for unused days. Once approved, the amount (days × your day rate) is added to your next payroll and the days leave your balance.</p>
          <div className="grid grid-cols-2 gap-3">
            <select value={ef.leave_type_id} onChange={e => setEf(p => ({ ...p, leave_type_id: e.target.value }))} className={inp}>
              <option value="">Leave type</option>{encashable.map(t => <option key={t.id} value={t.id}>{t.name} — {n(t.available ?? 0)} available</option>)}
            </select>
            <input type="number" min={0.5} step={0.5} value={ef.days} onChange={e => setEf(p => ({ ...p, days: e.target.value }))} placeholder="Days to encash" className={inp} />
          </div>
          <button onClick={() => run(() => api.post('/hr/leave/encashments', { leave_type_id: Number(ef.leave_type_id), days: Number(ef.days) }), 'Encashment requested.', () => { setPanel(null); setEf({ leave_type_id: '', days: '' }) })}
            disabled={!ef.leave_type_id || !ef.days} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium disabled:opacity-40">Request</button>
        </div>
      )}

      {/* requests */}
      <div className="space-y-2">
        {requests.map(r => (
          <div key={r.id} className="bg-white border border-gray-200 rounded-xl p-3 flex items-center justify-between">
            <div>
              <div className="text-sm font-medium">{r.leave_type?.name} · {r.half_day ? `half day (${r.half_day_session === 'second_half' ? 'afternoon' : 'morning'})` : `${r.days} day${r.days === 1 ? '' : 's'}`}</div>
              <div className="text-xs text-gray-400">{fmt.date(String(r.start_date).slice(0, 10))} → {fmt.date(String(r.end_date).slice(0, 10))}{r.reason ? ` · ${r.reason}` : ''}</div>
              {r.review_note && <div className="text-xs text-gray-400 italic">“{r.review_note}”</div>}
            </div>
            <div className="flex items-center gap-2">
              <span className={`text-xs px-2 py-0.5 rounded-full ${pill(r.status)}`}>{r.status}</span>
              {['pending', 'approved'].includes(r.status) && new Date(r.end_date) >= new Date(new Date().toDateString()) && (
                <button onClick={() => cancel(r.id)} className="text-xs text-gray-400 hover:text-red-500">Cancel</button>)}
            </div>
          </div>
        ))}
        {requests.length === 0 && <p className="text-sm text-gray-400 text-center py-6">No leave requests.</p>}
      </div>

      {(comp.length > 0 || enc.length > 0) && (
        <div className="grid md:grid-cols-2 gap-3">
          {comp.length > 0 && (
            <div className="bg-white border border-gray-200 rounded-xl p-3 space-y-1.5">
              <p className="text-xs font-medium text-gray-500">My comp-off claims</p>
              {comp.map(c => <div key={c.id} className="flex items-center justify-between text-xs"><span>{fmt.date(String(c.worked_on).slice(0, 10))} · {c.days === 0.5 ? 'half day' : '1 day'}{c.status === 'approved' && c.expires_on ? ` · use by ${fmt.date(String(c.expires_on).slice(0, 10))}` : ''}</span><span className={`px-2 py-0.5 rounded-full ${pill(c.status)}`}>{c.status}</span></div>)}
            </div>)}
          {enc.length > 0 && (
            <div className="bg-white border border-gray-200 rounded-xl p-3 space-y-1.5">
              <p className="text-xs font-medium text-gray-500">My encashments</p>
              {enc.map(c => <div key={c.id} className="flex items-center justify-between text-xs"><span>{c.leave_type?.name} · {n(c.days)} day(s){c.amount ? ` · ₹${Number(c.amount).toLocaleString('en-IN')}` : ''}</span><span className={`px-2 py-0.5 rounded-full ${pill(c.status)}`}>{c.status}</span></div>)}
            </div>)}
        </div>
      )}
    </div>
  )
}
