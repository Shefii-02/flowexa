// The attendance gate: what the server (GET /hr/attendance/me → gate.state) says stands between a person and the page they opened —
// 'clock_in' (not clocked in today), 'end_break' (an open break) or 'after_clock_out' (shown once after a clock-out). null = nothing.
// One store, so the attendance page, the dashboard card and the full-screen host always agree.
import { useSyncExternalStore } from 'react'
import { api } from '@/api/client'
import { todayLocal } from '@/utils'

export type GateState = 'clock_in' | 'end_break' | 'after_clock_out' | null
type Snapshot = { state: GateState; date: string | null; punches: number }

let snap: Snapshot = { state: null, date: null, punches: 0 }
let inFlight = false
let again = false
const subs = new Set<() => void>()
const set = (s: Snapshot) => { snap = s; subs.forEach((f) => f()) }

/** Ask the server again (on load, after every punch, and when the date has changed). A failure or a company without HR attendance means no gate. */
export async function refreshAttendanceGate(): Promise<void> {
  if (inFlight) { again = true; return }   // a punch that lands while a refresh is running is not dropped: it runs once more
  inFlight = true
  try {
    const r = await api.get('/hr/attendance/me')
    const s = r.data?.gate?.state
    set({ ...snap, state: s === 'clock_in' || s === 'end_break' || s === 'after_clock_out' ? s : null, date: todayLocal() })
  } catch {
    set({ ...snap, state: null, date: todayLocal() })   // HR not in the plan, attendance off, offline: never lock anybody out of the app
  } finally {
    inFlight = false
    if (again) { again = false; void refreshAttendanceGate() }
  }
}

/**
 * Call after ANY clock-in / break / clock-out. Every place that shows attendance (the dashboard card, the top clock bar, the Attendance page, the
 * full-screen gate) listens to `punches` and re-reads the server, so a punch made in one place shows everywhere at once — without a page refresh.
 */
export function afterPunch(): Promise<void> {
  set({ ...snap, punches: snap.punches + 1 })
  return refreshAttendanceGate()
}

/** "Not now" after a clock-out: the server remembers it until the next clock-out. */
export async function dismissAfterClockOut(): Promise<void> {
  set({ ...snap, state: null })
  try { await api.post('/hr/attendance/gate/dismiss') } catch { /* it simply shows once more next time */ }
}

export const clearAttendanceGate = () => set({ ...snap, state: null, date: null })
/** True when the fetched answer is for an earlier day (the page stayed open past midnight). */
export const gateIsStale = () => snap.date !== null && snap.date !== todayLocal()
export const useAttendanceGate = (): Snapshot => useSyncExternalStore((f) => { subs.add(f); return () => { subs.delete(f) } }, () => snap, () => snap)
