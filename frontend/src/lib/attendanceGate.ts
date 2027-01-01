// The attendance gate: what the server (GET /hr/attendance/me → gate.state) says stands between a person and the page they opened —
// 'clock_in' (not clocked in today), 'end_break' (an open break) or 'after_clock_out' (shown once after a clock-out). null = nothing.
// One store, so the attendance page, the dashboard card and the full-screen host always agree.
import { useSyncExternalStore } from 'react'
import { api } from '@/api/client'
import { todayLocal } from '@/utils'

export type GateState = 'clock_in' | 'end_break' | 'after_clock_out' | null
type Snapshot = { state: GateState; date: string | null }

let snap: Snapshot = { state: null, date: null }
let inFlight = false
const subs = new Set<() => void>()
const set = (s: Snapshot) => { snap = s; subs.forEach((f) => f()) }

/** Ask the server again (on load, after every punch, and when the date has changed). A failure or a company without HR attendance means no gate. */
export async function refreshAttendanceGate(): Promise<void> {
  if (inFlight) return
  inFlight = true
  try {
    const r = await api.get('/hr/attendance/me')
    const s = r.data?.gate?.state
    set({ state: s === 'clock_in' || s === 'end_break' || s === 'after_clock_out' ? s : null, date: todayLocal() })
  } catch {
    set({ state: null, date: todayLocal() })   // HR not in the plan, attendance off, offline: never lock anybody out of the app
  } finally { inFlight = false }
}

/** "Not now" after a clock-out: the server remembers it until the next clock-out. */
export async function dismissAfterClockOut(): Promise<void> {
  set({ state: null, date: snap.date })
  try { await api.post('/hr/attendance/gate/dismiss') } catch { /* it simply shows once more next time */ }
}

export const clearAttendanceGate = () => set({ state: null, date: null })
/** True when the fetched answer is for an earlier day (the page stayed open past midnight). */
export const gateIsStale = () => snap.date !== null && snap.date !== todayLocal()
export const useAttendanceGate = (): Snapshot => useSyncExternalStore((f) => { subs.add(f); return () => { subs.delete(f) } }, () => snap, () => snap)
