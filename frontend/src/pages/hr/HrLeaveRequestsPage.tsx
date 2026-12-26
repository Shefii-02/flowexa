// HR Administration → Leave Requests — review and approve/reject the whole team's leave.
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { PageHeader, Modal, err, inp } from './hrShared'
import { fmt, todayLocal } from '@/utils'

/** Comp-off claims and leave-encashment requests waiting for a decision (the same review step as leave). */
function Approvals() {
  const [comp, setComp] = useState<any[]>([])
  const [enc, setEnc] = useState<any[]>([])
  const load = useCallback(() => {
    api.get('/hr/comp-off', { params: { scope: 'team', status: 'pending' } }).then(r => setComp(r.data?.data ?? [])).catch(() => {})
    api.get('/hr/leave/encashments', { params: { scope: 'team', status: 'pending' } }).then(r => setEnc(r.data?.data ?? [])).catch(() => {})
  }, [])
  useEffect(() => { load() }, [load])
  const decide = async (url: string, decision: 'approved' | 'rejected') => {
    const note = decision === 'rejected' ? (prompt('Reason?') ?? '') : ''
    try { await api.post(url, { decision, note }); load() } catch (e) { toast.error(err(e)) }
  }
  if (comp.length === 0 && enc.length === 0) return null
  const Row = ({ title, sub, url }: { title: string; sub: string; url: string }) => (
    <div className="bg-white border border-amber-200 rounded-xl p-3 flex items-center justify-between gap-3">
      <div><div className="text-sm font-medium">{title}</div><div className="text-xs text-gray-400">{sub}</div></div>
      <div className="flex gap-1.5"><button onClick={() => decide(url, 'approved')} className="text-xs px-2.5 py-1 bg-green-600 text-white rounded">Approve</button>
        <button onClick={() => decide(url, 'rejected')} className="text-xs px-2.5 py-1 bg-red-50 text-red-600 rounded">Reject</button></div>
    </div>
  )
  return (
    <div className="space-y-2">
      <p className="text-xs font-semibold text-amber-700 uppercase tracking-wide">Waiting for you</p>
      {comp.map(c => <Row key={`c${c.id}`} url={`/hr/comp-off/${c.id}/review`} title={`${c.user?.name} · comp-off ${c.days === 0.5 ? '(half day)' : '(1 day)'}`} sub={`Worked on ${fmt.date(String(c.worked_on).slice(0, 10))}${c.reason ? ` · ${c.reason}` : ''}`} />)}
      {enc.map(c => <Row key={`e${c.id}`} url={`/hr/leave/encashments/${c.id}/review`} title={`${c.user?.name} · encash ${c.days} day(s) of ${c.leave_type?.name}`} sub="Paid with the next payroll at the day rate" />)}
    </div>
  )
}

/** HR enters leave for a staff member (sick leave called in by phone, a backdated day …) — approved straight away, taken from that person's balance. */
function ApplyForStaff({ staff, onClose, onDone }: { staff: any[]; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState({ user_id: '', leave_type_id: '', start_date: todayLocal(), end_date: todayLocal(), half_day: false, half_day_session: 'first_half', reason: '' })
  const [types, setTypes] = useState<any[]>([])
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    if (!f.user_id) { setTypes([]); return }
    api.get('/hr/leave/types', { params: { user_id: f.user_id } }).then(r => setTypes(r.data?.data ?? [])).catch(() => setTypes([]))
  }, [f.user_id])
  const type = types.find(t => String(t.id) === f.leave_type_id)
  const submit = async () => {
    if (!f.user_id || !f.leave_type_id) { toast.error('Pick the staff member and the leave type.'); return }
    setBusy(true)
    try {
      await api.post('/hr/leave', { user_id: Number(f.user_id), leave_type_id: Number(f.leave_type_id), start_date: f.start_date, end_date: f.half_day ? f.start_date : f.end_date,
        half_day: f.half_day, half_day_session: f.half_day ? f.half_day_session : undefined, reason: f.reason || undefined })
      toast.success('Leave recorded for ' + (staff.find(s => String(s.id) === f.user_id)?.name ?? 'staff')); onDone()
    } catch (e) { toast.error(err(e)) } finally { setBusy(false) }
  }
  return (
    <Modal title="Apply leave for a staff member" onClose={onClose}>
      <select value={f.user_id} onChange={e => setF(p => ({ ...p, user_id: e.target.value, leave_type_id: '' }))} className={`w-full ${inp}`}>
        <option value="">Select staff *</option>{staff.map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}
      </select>
      <select value={f.leave_type_id} disabled={!f.user_id} onChange={e => setF(p => ({ ...p, leave_type_id: e.target.value }))} className={`w-full ${inp}`}>
        <option value="">{f.user_id ? 'Leave type *' : 'Pick the staff member first'}</option>
        {types.map(t => <option key={t.id} value={t.id}>{t.name}{t.available != null && !t.unlimited ? ` — ${t.available} left` : ''}</option>)}
      </select>
      {type && !type.unlimited && <p className="text-xs text-gray-500">{type.available} day(s) of {type.name} available for this person.</p>}
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.half_day} onChange={e => setF(p => ({ ...p, half_day: e.target.checked }))} /> Half day</label>
      <div className="grid grid-cols-2 gap-3">
        <label className="text-xs text-gray-500">{f.half_day ? 'Date' : 'From'}<input type="date" value={f.start_date} onChange={e => setF(p => ({ ...p, start_date: e.target.value, end_date: p.end_date < e.target.value ? e.target.value : p.end_date }))} className={`block mt-1 w-full ${inp}`} /></label>
        {!f.half_day
          ? <label className="text-xs text-gray-500">To<input type="date" min={f.start_date} value={f.end_date} onChange={e => setF(p => ({ ...p, end_date: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
          : <label className="text-xs text-gray-500">Which half<select value={f.half_day_session} onChange={e => setF(p => ({ ...p, half_day_session: e.target.value }))} className={`block mt-1 w-full ${inp}`}><option value="first_half">Morning</option><option value="second_half">Afternoon</option></select></label>}
      </div>
      <input value={f.reason} onChange={e => setF(p => ({ ...p, reason: e.target.value }))} placeholder="Reason (optional)" className={`w-full ${inp}`} />
      <p className="text-[11px] text-gray-400">It is approved immediately, shown in their attendance as on leave and taken from their balance. Weekly offs and holidays are not counted.</p>
      <button onClick={submit} disabled={busy} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm disabled:opacity-50">Record leave</button>
    </Modal>
  )
}

export default function HrLeaveRequestsPage() {
  const [applying, setApplying] = useState(false)
  const [rows, setRows] = useState<any[]>([])
  const [staff, setStaff] = useState<any[]>([])
  const [f, setF] = useState({ status: new URLSearchParams(window.location.search).get('status') ?? '', user_id: '', date: '' })   // HR Home opens it on ?status=pending
  const load = useCallback(() => {
    api.get('/hr/leave', { params: {
      scope: 'team',
      status: f.status || undefined,
      user_id: f.user_id || undefined,
      date: f.date || undefined,
    } }).then(r => setRows(r.data?.data ?? [])).catch(() => {})
  }, [f])
  useEffect(() => { load() }, [load])
  useEffect(() => { api.get('/staff').then(r => setStaff(r.data?.data ?? r.data ?? [])).catch(() => {}) }, [])
  const review = async (id: number, decision: 'approved' | 'rejected') => {
    const note = decision === 'rejected' ? (prompt('Reason?') ?? '') : ''
    try { await api.post(`/hr/leave/${id}/review`, { decision, note }); load() } catch (e) { toast.error(err(e)) }
  }
  return (
    <div className="p-6 mx-auto space-y-3">
      <div className="flex items-start justify-between gap-3 flex-wrap">
        <PageHeader icon="🌴" title="Leave Requests" sub="Review and approve or reject the team's leave, day by day or staff by staff" />
        <button onClick={() => setApplying(true)} className="px-3 py-2 bg-indigo-600 text-white rounded-lg text-sm">+ Apply leave for staff</button>
      </div>
      {applying && <ApplyForStaff staff={staff} onClose={() => setApplying(false)} onDone={() => { setApplying(false); load() }} />}

      <Approvals />

      <div className="bg-white border border-gray-200 rounded-xl p-3 flex flex-wrap items-center gap-2">
        <input type="date" value={f.date} onChange={e => setF(p => ({ ...p, date: e.target.value }))} className={`${inp} text-xs`} />
        <select value={f.user_id} onChange={e => setF(p => ({ ...p, user_id: e.target.value }))} className={`${inp} text-xs`}>
          <option value="">All staff</option>
          {staff.map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}
        </select>
        <select value={f.status} onChange={e => setF(p => ({ ...p, status: e.target.value }))} className={`${inp} text-xs`}>
          <option value="">Any status</option>
          {['pending', 'approved', 'rejected', 'cancelled'].map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        {(f.date || f.user_id || f.status) && (
          <button onClick={() => setF({ status: '', user_id: '', date: '' })} className="text-xs text-gray-500 hover:underline">Clear</button>
        )}
      </div>
      <div className="space-y-2">
        {rows.map(r => (
          <div key={r.id} className="bg-white border border-gray-200 rounded-xl p-3 flex items-center justify-between gap-3">
            <div>
              <div className="text-sm font-medium">{r.user?.name} · {r.leave_type?.name} · {r.half_day ? `half day (${r.half_day_session === 'second_half' ? 'afternoon' : 'morning'})` : `${r.days}d`}</div>
              <div className="text-xs text-gray-400">{fmt.date(String(r.start_date).slice(0, 10))} → {fmt.date(String(r.end_date).slice(0, 10))}{r.reason ? ` · ${r.reason}` : ''}</div>
            </div>
            {r.status === 'pending'
              ? <div className="flex gap-1.5"><button onClick={() => review(r.id, 'approved')} className="text-xs px-2.5 py-1 bg-green-600 text-white rounded">Approve</button><button onClick={() => review(r.id, 'rejected')} className="text-xs px-2.5 py-1 border border-red-200 text-red-600 rounded">Reject</button></div>
              : <span className="flex items-center gap-2">
                  {r.status === 'approved' && String(r.end_date).slice(0, 10) >= new Date().toISOString().slice(0, 10) && (
                    <a href={`/crm/leads/follow-up-cover?date=${[String(r.start_date).slice(0, 10), new Date().toISOString().slice(0, 10)].sort().pop()}&until=${String(r.end_date).slice(0, 10)}`} className="text-xs px-2.5 py-1 border border-indigo-200 text-indigo-700 rounded hover:bg-indigo-50" title="Hand this person's leads and follow-ups to someone for the days of the leave">Cover leads</a>
                  )}
                  <span className={`text-xs px-2 py-0.5 rounded-full ${r.status === 'approved' ? 'bg-green-100 text-green-700' : r.status === 'rejected' ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-400'}`}>{r.status}</span>
                </span>}
          </div>
        ))}
        {rows.length === 0 && <p className="text-sm text-gray-400 text-center py-6">No team leave requests.</p>}
      </div>
    </div>
  )
}
