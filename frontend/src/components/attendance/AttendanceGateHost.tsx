// Full-screen Clock in / End break — shown instead of every page while the server says so (lib/attendanceGate). The controls are the same card used on the
// dashboard, so the selfie, location and late-reason rules HR set apply exactly as they do anywhere else.
import { useEffect } from 'react'
import { useLocation } from 'react-router-dom'
import StartYourDay from '@/components/dashboard/StartYourDay'
import { useAppDispatch, useAppSelector, useIsSuperAdmin, useModule } from '@/store'
import { logoutThunk } from '@/store/slices'
import { clearAttendanceGate, dismissAfterClockOut, gateIsStale, refreshAttendanceGate, useAttendanceGate } from '@/lib/attendanceGate'

const COPY = {
  clock_in: { icon: '🕘', title: 'Clock in to start your day', sub: 'Pages open as soon as you clock in.' },
  end_break: { icon: '☕', title: 'You are on a break', sub: 'End your break to get back to your pages.' },
  after_clock_out: { icon: '👋', title: 'You have clocked out', sub: 'Clocking in again? Do it here. Otherwise carry on — this will not show again until your next clock-out.' },
} as const

export default function AttendanceGateHost() {
  const user = useAppSelector((s) => s.auth.user) as any
  const superAdmin = useIsSuperAdmin()
  const hasHr = useModule('hr')
  const dispatch = useAppDispatch()
  const { pathname } = useLocation()
  const { state } = useAttendanceGate()
  const active = !!user && !superAdmin && hasHr

  useEffect(() => { if (active) void refreshAttendanceGate(); else clearAttendanceGate(); return () => clearAttendanceGate() }, [active, user?.id])   // never carry one person's gate over to the next
  useEffect(() => { if (active && gateIsStale()) void refreshAttendanceGate() }, [active, pathname])   // the tab stayed open past midnight

  if (!active || !state) return null
  const c = COPY[state]
  return (
    <div className="fixed inset-0 z-[55] overflow-y-auto bg-gradient-to-br from-indigo-700 via-violet-700 to-fuchsia-700" role="dialog" aria-modal="true" aria-label={c.title} data-testid="attendance-gate">
      <div className="mx-auto flex min-h-full max-w-xl flex-col justify-center px-4 py-10">
        <div className="mb-6 text-center text-white">
          <div className="mx-auto mb-3 flex h-16 w-16 items-center justify-center rounded-2xl bg-white/15 text-3xl backdrop-blur">{c.icon}</div>
          <h1 className="text-2xl font-bold sm:text-3xl">{c.title}</h1>
          <p className="mt-1 text-sm text-white/80">{c.sub}</p>
        </div>
        <div className="rounded-2xl bg-white shadow-2xl"><StartYourDay name={user?.name} /></div>
        <div className="mt-5 flex items-center justify-center gap-4 text-sm">
          {state === 'after_clock_out' && <button onClick={() => void dismissAfterClockOut()} className="rounded-xl bg-white/15 px-5 py-2.5 font-semibold text-white backdrop-blur transition hover:bg-white/25">Not now</button>}
          {state !== 'after_clock_out' && <button onClick={() => dispatch(logoutThunk())} className="text-white/70 underline-offset-2 hover:text-white hover:underline">Sign out</button>}
        </div>
      </div>
    </div>
  )
}
