import { useSearchParams } from 'react-router-dom'
import { fmt, thisMonth, todayLocal } from '@/utils'
import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import type { BreakType, BreakSession, Attendance } from './hrShared'
import LeaveTab from './LeaveTab'
import WfhTab from './WfhTab'
import RegularizeBox from './RegularizeBox'
import PermissionGuide from '@/components/attendance/PermissionGuide'
import { announceDayStart } from '@/lib/dayStart'
import { afterPunch, useAttendanceGate } from '@/lib/attendanceGate'
import { PageSkeleton, ListSkeleton } from '@/components/ui'

type MeResponse = {
  profile: { attendance_type: string; work_mode: string }
  settings: {
    office_start: string; office_end: string; geofence_radius_m: number
    selfie_required_clock_in?: boolean; selfie_required_clock_out?: boolean
    selfie_required_break_start?: boolean; selfie_required_break_end?: boolean
    geo_required?: boolean
    day_start?: { enabled: boolean; sections: string[]; message: string | null }
  }
  schedule: { start: string; end: string }
  today: Attendance | null
  open_break: BreakSession | null
  break_types: BreakType[]
  month: { present_days: number; worked_hours: number; late_days: number; overtime_hours: number; on_leave_days: number }
}
type LeaveType = { id: number; name: string; color: string; is_paid: boolean; max_days_per_year?: number | null; used?: number; left?: number | null }
type LeaveRequest = {
  id: number; status: string; start_date: string; end_date: string; days: number; half_day: boolean
  reason: string | null; leave_type?: { name: string; color: string } | null; review_note: string | null
}
type HistoryDay = Attendance & { work_date: string; status: string }

const COLOR: Record<string, string> = {
  danger: 'bg-red-50 text-red-700 border-red-200',
  warning: 'bg-amber-50 text-amber-700 border-amber-200',
  success: 'bg-green-50 text-green-700 border-green-200',
  info: 'bg-blue-50 text-blue-700 border-blue-200',
  primary: 'bg-indigo-50 text-indigo-700 border-indigo-200',
}
const hm = (min: number) => `${Math.floor(min / 60)}h ${min % 60}m`
const time = (s: string | null) => (s ? new Date(s).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true }) : '—')
const hhmm12 = (t: string) => { const [h, m] = t.split(':').map(Number); return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}` }

export function getPosition(): Promise<{ lat: number; lng: number } | null> {
  return new Promise(resolve => {
    if (!navigator.geolocation) return resolve(null)
    navigator.geolocation.getCurrentPosition(
      p => resolve({ lat: p.coords.latitude, lng: p.coords.longitude }),
      () => resolve(null),
      { enableHighAccuracy: true, timeout: 8000 },
    )
  })
}

/** Webcam capture dialog — resolves with a JPEG blob, or null if cancelled / no camera (file picker is the fallback). */
export function SelfieCapture({ onDone }: { onDone: (f: File | null) => void }) {
  const videoRef = useRef<HTMLVideoElement>(null)
  const streamRef = useRef<MediaStream | null>(null)
  const [ready, setReady] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    navigator.mediaDevices?.getUserMedia({ video: { facingMode: 'user' }, audio: false })
      .then(stream => {
        streamRef.current = stream
        if (videoRef.current) { videoRef.current.srcObject = stream; setReady(true) }
      })
      .catch(() => setError('Camera unavailable — choose a photo instead.'))
    return () => streamRef.current?.getTracks().forEach(t => t.stop())
  }, [])

  const snap = () => {
    const v = videoRef.current
    if (!v) return
    const canvas = document.createElement('canvas')
    canvas.width = v.videoWidth; canvas.height = v.videoHeight
    canvas.getContext('2d')?.drawImage(v, 0, 0)
    canvas.toBlob(b => onDone(b ? new File([b], 'selfie.jpg', { type: 'image/jpeg' }) : null), 'image/jpeg', 0.85)
  }

  return (
    <div className="fixed inset-0 z-50 bg-black/60 flex items-center justify-center p-4">
      <div className="bg-white rounded-2xl p-4 w-full max-w-sm space-y-3">
        <h3 className="text-sm font-semibold text-gray-800">📷 Take a selfie</h3>
        {error ? <p className="text-xs text-red-600">{error}</p>
          : <video ref={videoRef} autoPlay playsInline muted className="w-full rounded-xl bg-black aspect-[4/3] object-cover -scale-x-100" />}
        <div className="flex gap-2 justify-end">
          <button onClick={() => onDone(null)} className="px-3 py-2 text-sm text-gray-500">Cancel</button>
          <label className="px-3 py-2 text-sm border border-gray-200 rounded-lg cursor-pointer">
            Choose photo
            <input type="file" accept="image/*" capture="user" className="hidden" onChange={e => onDone(e.target.files?.[0] ?? null)} />
          </label>
          {!error && <button onClick={snap} disabled={!ready} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-semibold disabled:opacity-50">Capture</button>}
        </div>
      </div>
    </div>
  )
}

export default function AttendancePage() {
  // the tab lives in the address (/hr/attendance · /hr/attendance?tab=leave): the sidebar links, back button, reload and shared links all land on the right tab
  const [urlParams, setUrlParams] = useSearchParams()
  const tab: 'attendance' | 'leave' | 'wfh' = urlParams.get('tab') === 'leave' ? 'leave' : urlParams.get('tab') === 'wfh' ? 'wfh' : 'attendance'
  const setTab = (t: 'attendance' | 'leave' | 'wfh') => setUrlParams(t === 'attendance' ? {} : { tab: t }, { replace: false })
  const [me, setMe] = useState<MeResponse | null>(null)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [breakTypeId, setBreakTypeId] = useState<string>('')
  const [note, setNote] = useState('')
  const [withSelfie, setWithSelfie] = useState(false)
  const [camera, setCamera] = useState<{ resolve: (f: File | null) => void } | null>(null)
  const askSelfie = () => new Promise<File | null>(resolve => setCamera({ resolve }))

  const [month, setMonth] = useState(thisMonth())
  const [history, setHistory] = useState<HistoryDay[]>([])
  const [historyLeave, setHistoryLeave] = useState<LeaveRequest[]>([])
  const [fixDate, setFixDate] = useState<string | null>(null)   // a history row's "Fix" opens the correction form on that day
  const [historyLoading, setHistoryLoading] = useState(true)
  const [calendarCounts, setCalendarCounts] = useState<{ present: number; absent: number; late: number; leave: number } | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    api.get('/hr/attendance/me').then(r => setMe(r.data)).finally(() => setLoading(false))
  }, [])
  useEffect(() => { load() }, [load])
  // a punch made somewhere else (the full-screen clock-in, the dashboard card) is shown here without a refresh, and without the loading flash
  const { punches } = useAttendanceGate()
  useEffect(() => { if (punches > 0) api.get('/hr/attendance/me').then(r => setMe(r.data)).catch(() => {}) }, [punches])

  const loadHistory = useCallback(() => {
    setHistoryLoading(true)
    api.get('/hr/attendance/me/history', { params: { month } })
      .then(r => { setHistory(r.data?.data ?? []); setHistoryLeave(r.data?.leave ?? []) })
      .finally(() => setHistoryLoading(false))
    api.get('/hr/attendance/me/calendar', { params: { month } })
      .then(r => setCalendarCounts(r.data?.counts ?? null)).catch(() => setCalendarCounts(null))
  }, [month])
  useEffect(() => { loadHistory() }, [loadHistory])

  const act = async (path: string, body: Record<string, unknown> = {}) => {
    setBusy(true)
    try {
      if (path.endsWith('/clock-in') && !!me?.today?.clock_in_at && !note.trim()) { toast.error('Please tell us why you are clocking in again.'); return }
      const action = path.split('/hr/attendance/')[1].replace('/', '_').replace('-', '_') // clock_in | clock_out | break_start | break_end
      const required = !!(me?.settings as any)?.[`selfie_required_${action}`]
      let selfie: File | null = null
      if (required || withSelfie) {
        selfie = await askSelfie()
        setCamera(null)
        if (!selfie && required) { toast.error('A selfie is required for this action.'); return }
      }

      const pos = await getPosition()
      const payload: Record<string, unknown> = { ...body, ...(pos ?? {}), source: 'web', note: note || undefined }
      let res
      if (selfie) {
        const fd = new FormData()
        Object.entries(payload).forEach(([k, v]) => { if (v !== undefined && v !== null) fd.append(k, String(v)) })
        fd.append('selfie', selfie)
        res = await api.post(path, fd)
      } else {
        res = await api.post(path, payload)
      }
      announceDayStart(res.data, me?.settings?.day_start)   // the server says whether this punch opens the day-start screen
      setNote(''); load(); loadHistory(); void afterPunch()
    } catch (e: any) {
      toast.error(e.response?.data?.message ?? (Object.values(e.response?.data?.errors ?? {})[0] as string[] | undefined)?.[0] ?? 'Failed')
    } finally { setBusy(false) }
  }

  if (loading || !me) return <PageSkeleton />

  const t = me.today
  const clockedIn = !!t?.clock_in_at && !t?.clock_out_at
  const onBreak = !!me.open_break
  const done = !!t?.clock_out_at

  return (
    <div className="p-6 mx-auto space-y-5">
      {camera && <SelfieCapture onDone={f => camera.resolve(f)} />}
      <div>
        <h1 className="page-title">🕒 My Attendance</h1>
        <p className="page-sub">Office {hhmm12(me.settings.office_start)}–{hhmm12(me.settings.office_end)} · {me.profile.attendance_type === 'gps' ? `GPS check-in (${me.settings.geofence_radius_m}m)` : 'Manual check-in'} · {me.profile.work_mode.toUpperCase()}</p>
      </div>

      <div className="flex gap-1 border-b border-gray-200">
        {(['attendance', 'leave', 'wfh'] as const).map(x => (
          <button key={x} onClick={() => setTab(x)}
            className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px ${tab === x ? 'border-indigo-500 text-indigo-600' : 'border-transparent text-gray-500'}`}>
            {x === 'attendance' ? 'Attendance' : x === 'leave' ? 'Leave' : 'Work from home'}
          </button>
        ))}
      </div>

      {tab === 'attendance' && (
        <>
          <PermissionGuide camera={['clock_in', 'clock_out', 'break_start', 'break_end'].some(k => !!(me.settings as any)[`selfie_required_${k}`])} location={!!me.settings.geo_required} />
          {/* Status card */}
          <div className="bg-white border border-gray-200 rounded-2xl p-5">
            {t?.note_message && (
              <div className={`text-xs border rounded-lg px-3 py-2 mb-3 ${COLOR[t.note_color ?? 'info']}`}>{t.note_message}</div>
            )}
            <div className="grid grid-cols-2 gap-3 text-center mb-4">
              <div><div className="text-lg font-bold text-gray-900">{time(t?.clock_in_at ?? null)}</div><div className="text-[11px] text-gray-400">Clock in</div></div>
              <div><div className="text-lg font-bold text-gray-900">{time(t?.clock_out_at ?? null)}</div><div className="text-[11px] text-gray-400">Clock out</div></div>
            </div>

            {(clockedIn || onBreak) && (
              <input value={note} onChange={e => setNote(e.target.value)} placeholder="Note (reason for late / early / overtime)…"
                className="w-full text-sm border border-gray-200 rounded-lg px-3 py-2 mb-3" />
            )}
            {/* a 2nd clock-in the same day: the reason for starting another session is required */}
            {done && !clockedIn && !onBreak && (
              <input data-testid="again-reason" value={note} onChange={e => setNote(e.target.value)} placeholder="Why are you clocking in again? (required)"
                className="w-full text-sm border border-amber-300 bg-amber-50 rounded-lg px-3 py-2 mb-3" />
            )}

            <label className="flex items-center gap-2 text-xs text-gray-500 mb-3">
              <input type="checkbox" checked={withSelfie} onChange={e => setWithSelfie(e.target.checked)} />
              📷 Attach a selfie to my next punch
            </label>

            <div className="flex flex-wrap gap-2">
              {!clockedIn && !onBreak && (
                <button onClick={() => act('/hr/attendance/clock-in')} disabled={busy}
                  className="px-5 py-2.5 bg-green-600 text-white rounded-lg text-sm font-semibold disabled:opacity-50">📍 {done ? 'Clock In Again (new session)' : 'Clock In'}</button>
              )}
              {clockedIn && !onBreak && (
                <>
                  <div className="flex gap-1.5">
                    <select value={breakTypeId} onChange={e => setBreakTypeId(e.target.value)} className="text-sm border border-gray-200 rounded-lg px-2">
                      <option value="">Break</option>
                      {me.break_types.map(b => <option key={b.id} value={b.id}>{b.name}{b.max_minutes ? ` (${b.max_minutes}m)` : ''}</option>)}
                    </select>
                    <button onClick={() => act('/hr/attendance/break/start', { break_type_id: breakTypeId ? Number(breakTypeId) : undefined })} disabled={busy}
                      className="px-3 py-2 bg-amber-500 text-white rounded-lg text-sm font-semibold disabled:opacity-50">☕ Start Break</button>
                  </div>
                  <button onClick={() => act('/hr/attendance/clock-out')} disabled={busy}
                    className="px-5 py-2.5 bg-red-600 text-white rounded-lg text-sm font-semibold disabled:opacity-50">Clock Out</button>
                </>
              )}
              {onBreak && (
                <button onClick={() => act('/hr/attendance/break/end')} disabled={busy}
                  className="px-5 py-2.5 bg-amber-600 text-white rounded-lg text-sm font-semibold disabled:opacity-50">▶️ End Break</button>
              )}
              {done && <span className="text-sm text-gray-400 py-2">Worked {hm(t!.worked_minutes)} so far today</span>}
            </div>

            {t && (t.late_minutes > 0 || t.overtime_minutes > 0 || t.early_leave_minutes > 0 || t.break_minutes > 0) && (
              <div className="flex gap-4 text-xs text-gray-500 mt-4 flex-wrap">
                {t.late_minutes > 0 && <span>⚠️ Late {hm(t.late_minutes)}</span>}
                {t.early_leave_minutes > 0 && <span>Early out {hm(t.early_leave_minutes)}</span>}
                {t.overtime_minutes > 0 && <span>OT {hm(t.overtime_minutes)} ({t.overtime_status})</span>}
                {t.break_minutes > 0 && <span>Breaks {t.break_minutes}m</span>}
              </div>
            )}
          </div>

          {/* Sessions list */}
          {((t as any)?.sessions?.length ?? 0) > 1 && (
            <div className="bg-white border border-gray-200 rounded-xl p-4">
              <h3 className="text-sm font-semibold text-gray-700 mb-2">Today's sessions</h3>
              {(t as any).sessions.map((x: any, i: number) => (
                <div key={x.id} className="flex justify-between text-xs border-b border-gray-50 py-1.5">
                  <span>Session {i + 1}</span>
                  <span className="text-gray-500">{time(x.clock_in_at)} – {x.clock_out_at ? time(x.clock_out_at) : 'now'}</span>
                </div>
              ))}
            </div>
          )}

          {/* Breaks list */}
          {(t?.breaks?.length ?? 0) > 0 && (
            <div className="bg-white border border-gray-200 rounded-xl p-4">
              <h3 className="text-sm font-semibold text-gray-700 mb-2">Today's breaks</h3>
              {t!.breaks.map(b => (
                <div key={b.id} className="flex justify-between text-xs border-b border-gray-50 py-1.5">
                  <span>{b.break_type?.name ?? 'Break'} · {time(b.start_at)}–{time(b.end_at)}</span>
                  <span className={b.over_limit ? 'text-red-500 font-medium' : 'text-gray-400'}>{b.minutes ?? '…'}m{b.over_limit ? ' (over)' : ''}</span>
                </div>
              ))}
            </div>
          )}

          {/* Month summary */}
          <div className="grid grid-cols-3 sm:grid-cols-6 gap-2">
            {[
              ['Present', me.month.present_days], ['Hours', me.month.worked_hours], ['Late', me.month.late_days],
              ['OT hrs', me.month.overtime_hours], ['Leave', me.month.on_leave_days],
              ['Absent', calendarCounts?.absent ?? '—'],
            ].map(([k, v]) => (
              <div key={k} className="bg-white border border-gray-200 rounded-xl px-3 py-2 text-center">
                <div className="text-lg font-bold text-gray-900">{v}</div><div className="text-[11px] text-gray-400">{k}</div>
              </div>
            ))}
          </div>

          {/* Day-by-day history — clock in/out, every break in/out, and leave days */}
          <div className="bg-white border border-gray-200 rounded-xl p-4">
            <div className="flex items-center justify-between mb-3">
              <h3 className="text-sm font-semibold text-gray-700">Attendance history</h3>
              <input type="month" value={month} onChange={e => setMonth(e.target.value)}
                className="text-sm border border-gray-200 rounded-lg px-2 py-1" />
            </div>
            {historyLoading ? (
              <ListSkeleton rows={4} />
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead><tr className="text-left text-gray-400 border-b border-gray-100">
                    <th className="p-2">Date</th><th className="p-2">Clock in</th><th className="p-2">Clock out</th>
                    <th className="p-2">Breaks</th><th className="p-2">Worked</th><th className="p-2">Status</th>
                  </tr></thead>
                  <tbody>
                    {history.map(d => (
                      <tr key={d.id} className="border-b border-gray-50 align-top">
                        <td className="p-2 text-gray-500 whitespace-nowrap">{fmt.date(d.work_date.slice(0, 10))}</td>
                        <td className="p-2">{time(d.clock_in_at)}</td>
                        <td className="p-2">{(d as any).missing_punch && !d.clock_out_at ? <span className="text-xs text-red-600">No clock-out</span> : time(d.clock_out_at)}
                          {(d as any).clock_out_auto && <div className="text-[10px] text-amber-600">auto clock-out</div>}
                          {(d as any).missing_punch && d.work_date.slice(0, 10) !== todayLocal() && <button onClick={() => setFixDate(d.work_date.slice(0, 10))} className="block text-[11px] text-indigo-600 hover:underline">Fix</button>}</td>
                        <td className="p-2">
                          {d.breaks?.length ? d.breaks.map(b => (
                            <div key={b.id} className="text-xs text-gray-500 whitespace-nowrap">
                              {b.break_type?.name ?? 'Break'}: {time(b.start_at)}–{time(b.end_at)}
                            </div>
                          )) : <span className="text-gray-300">—</span>}
                        </td>
                        <td className="p-2">{d.worked_minutes ? hm(d.worked_minutes) : '—'}
                          {d.late_minutes > 0 && <div className="text-[11px] text-amber-600">Late {hm(d.late_minutes)}</div>}
                          {d.overtime_minutes > 0 && <div className="text-[11px] text-indigo-500">OT {hm(d.overtime_minutes)}</div>}
                        </td>
                        <td className="p-2">
                          <span className={`text-xs px-1.5 py-0.5 rounded ${d.status === 'present' ? 'bg-green-100 text-green-700' : d.status === 'on_leave' ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-500'}`}>{d.status}</span>
                        </td>
                      </tr>
                    ))}
                    {history.length === 0 && historyLeave.length === 0 && (
                      <tr><td colSpan={6} className="p-4 text-center text-gray-400">No records this month.</td></tr>
                    )}
                  </tbody>
                </table>
              </div>
            )}
            {historyLeave.length > 0 && (
              <div className="mt-3 pt-3 border-t border-gray-100 space-y-1.5">
                <p className="text-xs font-medium text-gray-500">Leave this month</p>
                {historyLeave.map(l => (
                  <div key={l.id} className="flex items-center justify-between text-xs">
                    <span>{l.leave_type?.name} · {fmt.date(String(l.start_date).slice(0, 10))} → {fmt.date(String(l.end_date).slice(0, 10))} ({l.days}d){l.reason ? ` · ${l.reason}` : ''}</span>
                    <span className={`px-2 py-0.5 rounded-full ${l.status === 'approved' ? 'bg-green-100 text-green-700' : l.status === 'rejected' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'}`}>{l.status}</span>
                  </div>
                ))}
              </div>
            )}
          </div>
        </>
      )}

      {tab === 'attendance' && <div className="mt-4"><RegularizeBox date={fixDate} onClose={() => setFixDate(null)} /></div>}
      {tab === 'leave' && <LeaveTab />}
      {tab === 'wfh' && <WfhTab />}
    </div>
  )
}
