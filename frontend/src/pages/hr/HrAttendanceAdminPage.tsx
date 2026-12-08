// HR Administration → Attendance — every staff member's daily clock in/out, editable, plus
// adding a missed entry. (Personal self-service attendance lives at /hr/attendance.)
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { PageHeader, Modal, hm, hmm, err, inp, hhmm, forInput } from './hrShared'
import { downloadBlob } from '@/utils'

export default function HrAttendanceAdminPage() {
  const [rows, setRows] = useState<any[]>([])
  const [staff, setStaff] = useState<any[]>([])
  const [reopenRequests, setReopenRequests] = useState<any[]>([])
  const [filter, setFilter] = useState({ date: new Date().toISOString().slice(0, 10), user_id: '', status: '' })
  const [editing, setEditing] = useState<any | null>(null)
  const [adding, setAdding] = useState(false)

  const load = useCallback(() => {
    const params: Record<string, string> = {}
    if (filter.date) params.date = filter.date
    if (filter.user_id) params.user_id = filter.user_id
    if (filter.status) params.status = filter.status
    api.get('/hr/attendance', { params }).then(r => setRows(r.data?.data ?? [])).catch(() => {})
  }, [filter])
  const loadReopenRequests = useCallback(() => {
    api.get('/hr/attendance/reopen-requests').then(r => setReopenRequests(r.data?.data ?? [])).catch(() => {})
  }, [])
  useEffect(() => { load() }, [load])
  useEffect(() => { loadReopenRequests() }, [loadReopenRequests])
  useEffect(() => { api.get('/hr/staff-profiles').then(r => setStaff((r.data?.data ?? []).map((x: any) => x.user))).catch(() => {}) }, [])

  const reviewReopen = async (id: number, decision: 'approved' | 'rejected') => {
    try {
      await api.post(`/hr/attendance/${id}/reopen`, { decision })
      loadReopenRequests(); load()
      toast.success(decision === 'approved' ? 'Reopened — they can clock in again.' : 'Rejected')
    } catch (e) { toast.error(err(e)) }
  }

  const saveEdit = async () => {
    try {
      await api.patch(`/hr/attendance/${editing.id}`, {
        clock_in_at: editing.clock_in_at || null,
        clock_out_at: editing.clock_out_at || null,
        status: editing.status,
        note_message: editing.note_message || null,
        overtime_status: editing.overtime_status,
      })
      setEditing(null); load(); toast.success('Updated')
    } catch (e) { toast.error(err(e)) }
  }

  const addEntry = async (f: any) => {
    try {
      await api.post('/hr/attendance', f)
      setAdding(false); load(); toast.success('Entry added')
    } catch (e) { toast.error(err(e)) }
  }

  return (
    <div className="p-6 mx-auto space-y-5">
      <PageHeader icon="🗓️" title="Attendance" sub="Every staff member's daily clock in/out — fix or backfill an entry" />
      <div className="flex justify-end -mt-3">
        <button onClick={async () => {
          const month = (filter.date || new Date().toISOString().slice(0, 10)).slice(0, 7)
          try { const r = await api.get('/hr/attendance/export', { params: { month, user_id: filter.user_id || undefined }, responseType: 'blob' }); downloadBlob(new Blob([r.data]), `attendance-${month}.xlsx`) }
          catch (e) { toast.error(err(e)) }
        }} className="text-sm border border-gray-200 rounded-lg px-3 py-1.5 hover:bg-gray-50">⬇ Export month to Excel</button>
      </div>

      <div className="space-y-3">
        {reopenRequests.length > 0 && (
          <div className="bg-amber-50 border border-amber-200 rounded-xl p-4 space-y-2">
            <h3 className="text-sm font-semibold text-amber-800">🔓 Reopen requests — "accidentally clocked out"</h3>
            {reopenRequests.map(r => (
              <div key={r.id} className="flex items-center justify-between gap-3 bg-white border border-amber-100 rounded-lg px-3 py-2">
                <div className="min-w-0">
                  <div className="text-sm font-medium text-gray-800">{r.user?.name}</div>
                  <div className="text-xs text-gray-500 truncate">{r.reopen_reason}</div>
                </div>
                <div className="flex gap-2 shrink-0">
                  <button onClick={() => reviewReopen(r.id, 'approved')} className="text-xs bg-green-600 text-white rounded-lg px-3 py-1.5">Approve</button>
                  <button onClick={() => reviewReopen(r.id, 'rejected')} className="text-xs bg-red-600 text-white rounded-lg px-3 py-1.5">Reject</button>
                </div>
              </div>
            ))}
          </div>
        )}

        <div className="flex flex-wrap items-end gap-2">
          <input type="date" value={filter.date} onChange={e => setFilter(f => ({ ...f, date: e.target.value }))} className={inp} />
          <select value={filter.user_id} onChange={e => setFilter(f => ({ ...f, user_id: e.target.value }))} className={inp}>
            <option value="">All staff</option>
            {staff.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
          <select value={filter.status} onChange={e => setFilter(f => ({ ...f, status: e.target.value }))} className={inp}>
            <option value="">Any status</option>
            {['present', 'absent', 'on_leave', 'half_day', 'weekly_off'].map(s => <option key={s}>{s}</option>)}
          </select>
          <button onClick={() => setAdding(true)} className="text-sm bg-indigo-600 text-white rounded-lg px-3 py-2">+ Add / fix entry</button>
        </div>

        <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
          <table className="w-full text-sm">
            <thead><tr className="text-left text-gray-400 border-b border-gray-100">
              <th className="p-2">Staff</th><th className="p-2">Date</th><th className="p-2">In</th><th className="p-2">Out</th><th className="p-2">Status</th><th className="p-2">Late</th><th className="p-2">OT</th><th className="p-2">Worked</th><th className="p-2">Note</th><th className="p-2"></th>
            </tr></thead>
            <tbody>
              {rows.map(r => (
                <tr key={r.id} className="border-b border-gray-50">
                  <td className="p-2">{r.user?.name}</td>
                  <td className="p-2 text-gray-500">{r.work_date?.slice(0, 10)}</td>
                  <td className="p-2">{hhmm(r.clock_in_at)}</td>
                  <td className="p-2">{hhmm(r.clock_out_at)}{r.missing_punch && <span className="ml-1 text-[10px] px-1 rounded bg-amber-100 text-amber-700">{r.clock_out_auto ? 'auto' : 'no out'}</span>}</td>
                  <td className="p-2"><span className={`text-xs px-1.5 py-0.5 rounded ${r.status === 'present' ? 'bg-green-100 text-green-700' : r.status === 'on_leave' ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-500'}`}>{r.status}</span></td>
                  <td className="p-2 text-amber-600">{r.late_minutes ? `${hmm(r.late_minutes)} min` : ''}</td>
                  <td className="p-2">{r.overtime_minutes ? `${hm(r.overtime_minutes)} (${r.overtime_status})` : ''}</td>
                  <td className="p-2">{r.worked_minutes ? hm(r.worked_minutes) : ''}</td>
                  <td className="p-2 text-xs text-gray-400 max-w-[180px] truncate">{r.note_message}</td>
                  <td className="p-2"><button onClick={() => setEditing({ ...r, clock_in_at: forInput(r.clock_in_at), clock_out_at: forInput(r.clock_out_at) })} className="text-xs text-indigo-600 hover:underline">Edit</button></td>
                </tr>
              ))}
              {rows.length === 0 && <tr><td colSpan={10} className="p-4 text-center text-gray-400">No records.</td></tr>}
            </tbody>
          </table>
        </div>

        {editing && (
          <Modal title={`Fix — ${editing.user?.name}`} onClose={() => setEditing(null)}>
            <label className="text-xs text-gray-500">Clock in<input type="datetime-local" value={editing.clock_in_at} onChange={e => setEditing((p: any) => ({ ...p, clock_in_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
            <label className="text-xs text-gray-500">Clock out<input type="datetime-local" value={editing.clock_out_at} onChange={e => setEditing((p: any) => ({ ...p, clock_out_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
            <label className="text-xs text-gray-500">Status
              <select value={editing.status} onChange={e => setEditing((p: any) => ({ ...p, status: e.target.value }))} className={`block mt-1 w-full ${inp}`}>
                {['present', 'absent', 'on_leave', 'half_day', 'weekly_off'].map(s => <option key={s}>{s}</option>)}
              </select>
            </label>
            <label className="text-xs text-gray-500">Overtime
              <select value={editing.overtime_status} onChange={e => setEditing((p: any) => ({ ...p, overtime_status: e.target.value }))} className={`block mt-1 w-full ${inp}`}>
                {['none', 'pending', 'approved', 'rejected'].map(s => <option key={s}>{s}</option>)}
              </select>
            </label>
            <input value={editing.note_message ?? ''} onChange={e => setEditing((p: any) => ({ ...p, note_message: e.target.value }))} placeholder="Note" className={`w-full ${inp}`} />
            <button onClick={saveEdit} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
          </Modal>
        )}
        {adding && <AddEntryModal staff={staff} onClose={() => setAdding(false)} onSave={addEntry} defaultDate={filter.date} />}
      </div>
    </div>
  )
}

function AddEntryModal({ staff, onClose, onSave, defaultDate }: { staff: any[]; onClose: () => void; onSave: (f: any) => void; defaultDate: string }) {
  const [f, setF] = useState({ user_id: '', work_date: defaultDate, clock_in_at: '', clock_out_at: '', status: 'present', note_message: '' })
  return (
    <Modal title="Add / fix attendance" onClose={onClose}>
      <select value={f.user_id} onChange={e => setF(p => ({ ...p, user_id: e.target.value }))} className={`w-full ${inp}`}>
        <option value="">Select staff *</option>
        {staff.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
      </select>
      <label className="text-xs text-gray-500">Date<input type="date" value={f.work_date} onChange={e => setF(p => ({ ...p, work_date: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
      <label className="text-xs text-gray-500">Clock in<input type="datetime-local" value={f.clock_in_at} onChange={e => setF(p => ({ ...p, clock_in_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
      <label className="text-xs text-gray-500">Clock out<input type="datetime-local" value={f.clock_out_at} onChange={e => setF(p => ({ ...p, clock_out_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
      <select value={f.status} onChange={e => setF(p => ({ ...p, status: e.target.value }))} className={`w-full ${inp}`}>
        {['present', 'absent', 'on_leave', 'half_day', 'weekly_off'].map(s => <option key={s}>{s}</option>)}
      </select>
      <input value={f.note_message} onChange={e => setF(p => ({ ...p, note_message: e.target.value }))} placeholder="Note" className={`w-full ${inp}`} />
      <button onClick={() => f.user_id ? onSave({ ...f, clock_in_at: f.clock_in_at || undefined, clock_out_at: f.clock_out_at || undefined }) : toast.error('Pick a staff member')} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
    </Modal>
  )
}
