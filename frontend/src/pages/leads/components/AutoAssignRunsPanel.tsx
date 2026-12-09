// The skip-reason report: every auto-assign run (button, Run now, scheduled sweep) with how many leads were placed and why the rest were not.
import { useEffect, useState } from 'react'
import { leadAssignmentApi } from '@/api'
import { Spinner } from '@/components/ui'

const SRC: Record<string, string> = { button: 'Auto assign button', run_now: 'Run now', schedule: 'Scheduled sweep' }

export default function AutoAssignRunsPanel() {
  const [rows, setRows] = useState<any[] | null>(null)
  useEffect(() => { leadAssignmentApi.runs().then(r => setRows(r.data.data ?? [])).catch(() => setRows([])) }, [])
  return (
    <section className="bg-white rounded-xl border border-gray-200 p-6 space-y-3">
      <div><h2 className="font-semibold text-gray-800">Auto-assign report</h2>
        <p className="text-sm text-gray-500">Each run, how many leads it placed, and why the others (or some staff) got nothing. Runs that found nothing to do are not listed.</p></div>
      {!rows ? <div className="flex justify-center py-6"><Spinner /></div> : rows.length === 0 ? <p className="text-sm text-gray-400 py-4 text-center">No runs yet.</p> : (
        <div className="divide-y divide-gray-100 border border-gray-200 rounded-lg">
          {rows.map(r => (
            <div key={r.id} className="p-3 text-sm space-y-1">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-medium text-gray-800">{SRC[r.source] ?? r.source} <span className="text-gray-400 font-normal">· {r.by} · {new Date(r.created_at).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })}</span></span>
                <span><b className="text-green-700">{r.assigned}</b> placed{r.skipped > 0 && <> · <b className="text-amber-600">{r.skipped}</b> left</>}</span>
              </div>
              {(r.reasons ?? []).length > 0 && <ul className="text-xs text-gray-600 list-disc pl-5 space-y-0.5">{r.reasons.map((x: string, i: number) => <li key={i}>{x}</li>)}</ul>}
            </div>))}
        </div>)}
    </section>
  )
}
