// Live "who can take the next lead right now" list, computed on the server from the saved assignment rules (same checks the engine runs).
import { useCallback, useEffect, useState } from 'react'
import { leadAssignmentApi } from '@/api'
import { Spinner } from '@/components/ui'

type Row = { id: number; name: string; role?: string; eligible: boolean; reason: string | null; status: string; open_leads: number; max_leads: number; weight: number; today: number; last_assigned_at: string | null; next: boolean }
type Report = { at: string; auto_assign: boolean; strategy: string; scope: string; notification_mode: string; attendance_gated: boolean; within_working_hours: boolean; assign_outside_hours: boolean; eligible_count: number; total: number; staff: Row[] }

const SCOPE: Record<string, string> = { all: 'All staff', online: 'Staff clocked in', selected: 'Selected staff', selected_online: 'Selected staff who are clocked in', selected_any: 'Selected staff (any time)' }
const REFRESH_MS = 8000

/** `refreshKey` changes when the rules are saved, so the list re-evaluates at once instead of waiting for the next tick. */
export default function EligibleStaffPanel({ refreshKey = 0 }: { refreshKey?: number }) {
  const [data, setData] = useState<Report | null>(null)
  const [err, setErr] = useState(false)
  const [live, setLive] = useState(true)

  const load = useCallback(() => {
    leadAssignmentApi.eligibility().then(r => { setData(r.data.data); setErr(false) }).catch(() => setErr(true))
  }, [])

  useEffect(() => { load() }, [load, refreshKey])
  useEffect(() => {
    if (!live) return
    const t = setInterval(() => { if (!document.hidden) load() }, REFRESH_MS)
    const vis = () => { if (!document.hidden) load() }
    document.addEventListener('visibilitychange', vis)
    return () => { clearInterval(t); document.removeEventListener('visibilitychange', vis) }
  }, [live, load])

  if (!data) return <div className="flex justify-center py-10">{err ? <p className="text-sm text-red-500">Could not load the list.</p> : <Spinner />}</div>

  const eligible = data.staff.filter(s => s.eligible)
  const not = data.staff.filter(s => !s.eligible)
  const warn: string[] = []
  if (!data.auto_assign) warn.push('Auto-assign is off — no lead is assigned automatically.')
  if (!data.within_working_hours && !data.assign_outside_hours) warn.push('It is outside working hours — new leads go to the AI agent, not to staff.')

  return (
    <section className="bg-white rounded-xl border border-gray-200 p-6 space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="font-semibold text-gray-800">Eligible staff · live</h2>
          <p className="text-sm text-gray-500">Who can receive the next lead right now under the saved rules ({SCOPE[data.scope] ?? data.scope}, {data.strategy === 'round_robin' ? 'round robin' : 'weighted algorithm'}), and why the others cannot.</p>
        </div>
        <label className="flex items-center gap-2 text-xs text-gray-500 cursor-pointer">
          <span className={`inline-block h-2 w-2 rounded-full ${live ? 'bg-green-500 animate-pulse' : 'bg-gray-300'}`} />
          <input type="checkbox" checked={live} onChange={e => setLive(e.target.checked)} /> Live · updated {new Date(data.at).toLocaleTimeString('en-IN')}
        </label>
      </div>

      {warn.map((w, i) => <p key={i} className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">{w}</p>)}

      <div>
        <h3 className="text-sm font-semibold text-green-700 mb-2">Eligible ({eligible.length})</h3>
        {eligible.length === 0 ? <p className="text-sm text-gray-400 border border-dashed border-gray-200 rounded-lg p-4 text-center">Nobody is eligible right now — new leads would go to the AI agent.</p> : (
          <div className="divide-y divide-gray-100 border border-gray-200 rounded-lg">
            {eligible.map(s => (
              <div key={s.id} className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                <span className="font-medium text-gray-800">{s.name}{s.role && <span className="text-gray-400 font-normal"> · {s.role}</span>}
                  {s.next && <span className="ml-2 rounded-full bg-indigo-100 px-2 py-0.5 text-[11px] font-semibold text-indigo-700">Next lead</span>}</span>
                <span className="text-xs text-gray-500">{s.status} · {s.open_leads}/{s.max_leads} open · {s.today} today{s.weight > 1 ? ` · weight ${s.weight}` : ''}{s.last_assigned_at ? ` · last lead ${new Date(s.last_assigned_at).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })}` : ''}</span>
              </div>))}
          </div>)}
      </div>

      <div>
        <h3 className="text-sm font-semibold text-red-600 mb-2">Not eligible ({not.length})</h3>
        {not.length === 0 ? <p className="text-sm text-gray-400">Everyone is eligible.</p> : (
          <div className="divide-y divide-gray-100 border border-gray-200 rounded-lg">
            {not.map(s => (
              <div key={s.id} className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                <span className="text-gray-700">{s.name}{s.role && <span className="text-gray-400"> · {s.role}</span>}</span>
                <span className="rounded-full bg-red-50 px-2.5 py-0.5 text-xs text-red-700">{s.reason}</span>
              </div>))}
          </div>)}
      </div>
    </section>
  )
}
