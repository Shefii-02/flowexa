// src/components/dashboard/ClockBar.tsx
// One-line attendance status ("Clocked in · 6h 10m worked" + Clock out) shown above the Me / Team dashboard tabs, so it stays visible on both.
import { useAttendanceGate } from '@/lib/attendanceGate'
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '@/api/client'

const hm = (m: number) => `${Math.floor(m / 60)}h ${m % 60}m`
const at = (s?: string | null) => (s ? new Date(s).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '')

export default function ClockBar() {
  const [me, setMe] = useState<any>(null)
  const [loadedAt, setLoadedAt] = useState(() => Date.now())
  const [, setTick] = useState(0)
  const { punches } = useAttendanceGate()   // re-read after any punch, wherever it was made
  useEffect(() => { api.get('/hr/attendance/me').then((r) => { setMe(r.data); setLoadedAt(Date.now()) }).catch(() => {}) }, [punches])
  useEffect(() => { const t = setInterval(() => setTick((n) => n + 1), 30_000); return () => clearInterval(t) }, [])
  if (!me) return null

  const t = me.today
  const working = !!t?.clock_in_at && !t?.clock_out_at
  const onBreak = !!me.open_break
  // server figure at load + minutes since, only while actually working (not on a break)
  const worked = (t?.worked_minutes ?? 0) + (working && !onBreak ? Math.floor((Date.now() - loadedAt) / 60000) : 0)
  const label = onBreak ? `On a break · ${hm(worked)} worked`
    : working ? `Clocked in${t.clock_in_at ? ` ${at(t.clock_in_at)}` : ''} · ${hm(worked)} worked`
    : t?.clock_out_at ? `Day done · ${hm(worked)} worked`
    : 'Not clocked in yet'
  const tone = onBreak ? 'bg-amber-50 border-amber-200 text-amber-800' : working ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-gray-50 border-gray-200 text-gray-700'

  return (
    <div className={`flex items-center justify-between gap-3 rounded-xl border px-4 py-2 text-sm ${tone}`} data-testid="clock-bar">
      <span>🕒 {label}</span>
      <Link to="/hr/attendance" className={`px-3 py-1 rounded-lg text-xs font-semibold ${working || onBreak ? 'bg-red-600 text-white' : 'bg-green-600 text-white'}`}>
        {working || onBreak ? 'Clock out' : t?.clock_out_at ? 'Clock in again' : 'Clock in'}
      </Link>
    </div>
  )
}
