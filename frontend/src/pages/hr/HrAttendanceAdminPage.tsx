// HR Administration → Attendance — every staff member's daily clock in/out, editable, plus
// adding a missed entry. (Personal self-service attendance lives at /hr/attendance.)
import { confirmDialog } from '@/lib/confirmDialog'
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import { usePermission } from '@/store'
import toast from 'react-hot-toast'
import { PageHeader, Modal, hm, err, inp, hhmm, forInput } from './hrShared'
import { downloadBlob, todayLocal, fmt } from '@/utils'
import DateRangePicker from '@/components/ui/DateRangePicker'

export default function HrAttendanceAdminPage() {
  const canDelete = usePermission('hr.delete')   // roles that cannot delete are not shown the button
  const [rows, setRows] = useState<any[]>([])
  const [staff, setStaff] = useState<any[]>([])
  const [reopenRequests, setReopenRequests] = useState<any[]>([])
  const [filter, setFilter] = useState({ from: todayLocal(), to: todayLocal(), user_id: '', status: '' })   // one calendar picks the range; a single day is from = to
  const [editing, setEditing] = useState<any | null>(null)
  const [adding, setAdding] = useState(false)
  const [leaveTypes, setLeaveTypes] = useState<any[]>([])
  useEffect(() => { api.get('/hr/leave/types').then(r => setLeaveTypes(r.data?.data ?? [])).catch(() => {}) }, [])

  const load = useCallback(() => {
    const params: Record<string, string> = {}
    if (filter.from) params.from = filter.from
    if (filter.to) params.to = filter.to
    params.per_page = '500'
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

  const remove = async (r: any) => {
    if (!(await confirmDialog(`Delete ${r.user?.name}'s attendance for ${fmt.date(String(r.work_date).slice(0, 10))}? Its clock times and breaks are removed. This cannot be undone.`))) return
    try { await api.delete(`/hr/attendance/${r.id}`); toast.success('Entry deleted'); load() } catch (e) { toast.error(err(e)) }
  }
  // quick checks before asking the server (which enforces the same rules and more: joining date, future dates, status vs times)
  const timesProblem = (inAt?: string, outAt?: string, status?: string): string | null => {
    if (outAt && !inAt) return 'Add the clock-in time as well.'
    if (inAt && outAt && new Date(outAt) <= new Date(inAt)) return 'Clock-out must be after clock-in.'
    if ((inAt && new Date(inAt) > new Date()) || (outAt && new Date(outAt) > new Date())) return 'A time is in the future.'
    if ((status === 'present' || status === 'half_day') && !inAt) return 'Present needs a clock-in time.'
    return null
  }

  const saveEdit = async () => {
    const bad = timesProblem(editing.clock_in_at, editing.clock_out_at, editing.status)
    if (bad) { toast.error(bad); return }
    try {
      await api.patch(`/hr/attendance/${editing.id}`, {
        clock_in_at: editing.clock_in_at || null,
        clock_out_at: editing.clock_out_at || null,
        status: editing.status,
        note_message: editing.note_message || null,
        overtime_status: editing.overtime_status,
        is_test: !!editing.is_test,
        leave_type_id: editing.status === 'on_leave' || editing.status === 'half_day' ? (editing.leave_type_id ? Number(editing.leave_type_id) : undefined) : undefined,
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
          const month = (filter.from || todayLocal()).slice(0, 7)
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
          <DateRangePicker label="Date" from={filter.from} to={filter.to} onChange={(from, to) => setFilter(f => ({ ...f, from, to }))} />
          <label className="block text-xs text-gray-500">Staff
            <select value={filter.user_id} onChange={e => setFilter(f => ({ ...f, user_id: e.target.value }))} className={`block mt-1 ${inp}`}>
              <option value="">All staff</option>
              {staff.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </label>
          <label className="block text-xs text-gray-500">Status
            <select value={filter.status} onChange={e => setFilter(f => ({ ...f, status: e.target.value }))} className={`block mt-1 ${inp}`}>
              <option value="">Any status</option>
              {['present', 'absent', 'on_leave', 'half_day', 'weekly_off'].map(s => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}
            </select>
          </label>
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
                  <td className="p-2 text-gray-500">{fmt.date(String(r.work_date).slice(0, 10))}</td>
                  <td className="p-2">{hhmm(r.clock_in_at)}</td>
                  <td className="p-2">{hhmm(r.clock_out_at)}{r.missing_punch && <span className="ml-1 text-[10px] px-1 rounded bg-amber-100 text-amber-700">{r.clock_out_auto ? 'auto' : 'no out'}</span>}</td>
                  <td className="p-2"><span className={`text-xs px-1.5 py-0.5 rounded ${r.status === 'present' ? 'bg-green-100 text-green-700' : r.status === 'on_leave' ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-500'}`}>{r.status === 'on_leave' || r.status === 'half_day' ? `${r.status}${r.leave_name ? ` · ${r.leave_name}` : r.status === 'on_leave' ? ' · no leave type — Edit to link' : ''}` : r.status}</span></td>
                  <td className="p-2 text-amber-600">{r.late_minutes ? `${hm(r.late_minutes)}` : ''}</td>
                  <td className="p-2">{r.overtime_minutes ? `${hm(r.overtime_minutes)} (${r.overtime_status})` : ''}</td>
                  <td className="p-2">{r.worked_minutes ? hm(r.worked_minutes) : ''}</td>
                  <td className="p-2 text-xs text-gray-400 max-w-[180px] truncate">{r.note_message}</td>
                  <td className="p-2 whitespace-nowrap"><button onClick={() => setEditing({ ...r, clock_in_at: forInput(r.clock_in_at), clock_out_at: forInput(r.clock_out_at) })} className="text-xs text-indigo-600 hover:underline">Edit</button> {canDelete && <button onClick={() => remove(r)} className="ml-2 text-xs text-red-600 hover:underline">Delete</button>}</td>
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
            {(editing.status === 'on_leave' || editing.status === 'half_day') && <LeaveTypePick types={leaveTypes} value={editing.leave_type_id ?? ''} onChange={v => setEditing((p: any) => ({ ...p, leave_type_id: v }))} required={editing.status === 'on_leave'} />}
            <label className="text-xs text-gray-500">Overtime
              <select value={editing.overtime_status} onChange={e => setEditing((p: any) => ({ ...p, overtime_status: e.target.value }))} className={`block mt-1 w-full ${inp}`}>
                {['none', 'pending', 'approved', 'rejected'].map(s => <option key={s}>{s}</option>)}
              </select>
            </label>
            <input value={editing.note_message ?? ''} onChange={e => setEditing((p: any) => ({ ...p, note_message: e.target.value }))} placeholder="Note" className={`w-full ${inp}`} />
            <label className="flex items-center gap-2 text-xs text-gray-600" title="A test entry is left out of every HR figure, chart and table"><input type="checkbox" checked={!!editing.is_test} onChange={e => setEditing((p: any) => ({ ...p, is_test: e.target.checked }))} />This is a test entry — leave it out of HR figures</label>
            <button onClick={saveEdit} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
          </Modal>
        )}
        {adding && <AddEntryModal leaveTypes={leaveTypes} staff={staff} onClose={() => setAdding(false)} onSave={addEntry} defaultDate={filter.from || todayLocal()} check={timesProblem} />}
      </div>
    </div>
  )
}

/** The leave type a day marked on leave is taken from (the balance goes down by it). */
function LeaveTypePick({ types, value, onChange, required }: { types: any[]; value: string; onChange: (v: string) => void; required: boolean }) {
  return (
    <label className="block text-xs text-gray-500">Leave type{required ? ' *' : ' (optional for a half day)'}
      <select value={value} onChange={e => onChange(e.target.value)} className={`block mt-1 w-full ${inp}`}>
        <option value="">{required ? 'Select leave type…' : 'No leave booked'}</option>
        {types.map(t => <option key={t.id} value={t.id}>{t.name}</option>)}
      </select>
      <span className="text-[11px] text-gray-400">Skipped if the day is already covered by approved leave. Booked as an approved leave request, so the balance reduces.</span>
    </label>
  )
}

function AddEntryModal({ leaveTypes, staff, onClose, onSave, defaultDate, check }: { leaveTypes: any[]; staff: any[]; onClose: () => void; onSave: (f: any) => void; defaultDate: string; check: (i?: string, o?: string, s?: string) => string | null }) {
  const [f, setF] = useState<any>({ user_id: '', work_date: defaultDate, clock_in_at: '', clock_out_at: '', status: 'present', note_message: '', leave_type_id: '' })
  return (
    <Modal title="Add / fix attendance" onClose={onClose}>
      <select value={f.user_id} onChange={e => setF((p: any) => ({ ...p, user_id: e.target.value }))} className={`w-full ${inp}`}>
        <option value="">Select staff *</option>
        {staff.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
      </select>
      <label className="text-xs text-gray-500">Date<input type="date" max={todayLocal()} value={f.work_date} onChange={e => setF((p: any) => ({ ...p, work_date: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
      <label className="text-xs text-gray-500">Clock in<input type="datetime-local" value={f.clock_in_at} onChange={e => setF((p: any) => ({ ...p, clock_in_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
      <label className="text-xs text-gray-500">Clock out<input type="datetime-local" value={f.clock_out_at} onChange={e => setF((p: any) => ({ ...p, clock_out_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
      <select value={f.status} onChange={e => setF((p: any) => ({ ...p, status: e.target.value }))} className={`w-full ${inp}`}>
        {['present', 'absent', 'on_leave', 'half_day', 'weekly_off'].map(s => <option key={s}>{s}</option>)}
      </select>
      {(f.status === 'on_leave' || f.status === 'half_day') && <LeaveTypePick types={leaveTypes} value={f.leave_type_id ?? ''} onChange={v => setF((p: any) => ({ ...p, leave_type_id: v }))} required={f.status === 'on_leave'} />}
      <input value={f.note_message} onChange={e => setF((p: any) => ({ ...p, note_message: e.target.value }))} placeholder="Note" className={`w-full ${inp}`} />
      <button onClick={() => { const bad = !f.user_id ? 'Pick a staff member' : !f.work_date ? 'Pick the date' : check(f.clock_in_at || undefined, f.clock_out_at || undefined, f.status); bad ? toast.error(bad) : onSave({ ...f, leave_type_id: (f.status === 'on_leave' || f.status === 'half_day') && f.leave_type_id ? Number(f.leave_type_id) : undefined, clock_in_at: f.clock_in_at || undefined, clock_out_at: f.clock_out_at || undefined }) }} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
    </Modal>
  )
}
