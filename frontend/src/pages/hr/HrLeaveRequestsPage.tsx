// HR Administration → Leave Requests — review and approve/reject the whole team's leave.
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { PageHeader, err, inp } from './hrShared'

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
      {comp.map(c => <Row key={`c${c.id}`} url={`/hr/comp-off/${c.id}/review`} title={`${c.user?.name} · comp-off ${c.days === 0.5 ? '(half day)' : '(1 day)'}`} sub={`Worked on ${String(c.worked_on).slice(0, 10)}${c.reason ? ` · ${c.reason}` : ''}`} />)}
      {enc.map(c => <Row key={`e${c.id}`} url={`/hr/leave/encashments/${c.id}/review`} title={`${c.user?.name} · encash ${c.days} day(s) of ${c.leave_type?.name}`} sub="Paid with the next payroll at the day rate" />)}
    </div>
  )
}

export default function HrLeaveRequestsPage() {
  const [rows, setRows] = useState<any[]>([])
  const [staff, setStaff] = useState<any[]>([])
  const [f, setF] = useState({ status: '', user_id: '', date: '' })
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
      <PageHeader icon="🌴" title="Leave Requests" sub="Review and approve or reject the team's leave, day by day or staff by staff" />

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
              <div className="text-xs text-gray-400">{r.start_date} → {r.end_date}{r.reason ? ` · ${r.reason}` : ''}</div>
            </div>
            {r.status === 'pending'
              ? <div className="flex gap-1.5"><button onClick={() => review(r.id, 'approved')} className="text-xs px-2.5 py-1 bg-green-600 text-white rounded">Approve</button><button onClick={() => review(r.id, 'rejected')} className="text-xs px-2.5 py-1 border border-red-200 text-red-600 rounded">Reject</button></div>
              : <span className={`text-xs px-2 py-0.5 rounded-full ${r.status === 'approved' ? 'bg-green-100 text-green-700' : r.status === 'rejected' ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-400'}`}>{r.status}</span>}
          </div>
        ))}
        {rows.length === 0 && <p className="text-sm text-gray-400 text-center py-6">No team leave requests.</p>}
      </div>
    </div>
  )
}
