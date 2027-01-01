// The "Day start" screen: the server says when to open it (clock-in answers and break-end answers carry `day_start.show`); this is the switch that
// opens it. One host (DayStartHost) listens, so the attendance page and the dashboard's Start-your-day card behave identically.
import { useSyncExternalStore } from 'react'

export type DayStartConfig = { enabled: boolean; sections: string[]; message: string | null }
export type DayStartEvent = { event: 'clock_in' | 'break_end'; config: DayStartConfig }

let current: DayStartEvent | null = null
const subs = new Set<() => void>()
const emit = () => subs.forEach((f) => f())

/** Call with the body of a clock-in / break-end answer. Does nothing unless the server asked for the screen. */
export const announceDayStart = (answer: any, config?: DayStartConfig | null) => {
  const d = answer?.day_start
  if (!d?.show || !config || (d.event !== 'clock_in' && d.event !== 'break_end')) return
  current = { event: d.event, config }
  emit()
}
export const closeDayStart = () => { current = null; emit() }
export const useDayStart = (): DayStartEvent | null => useSyncExternalStore((f) => { subs.add(f); return () => { subs.delete(f) } }, () => current, () => null)
