// Admin → Monthly Sales Target: which template a month uses, and each staff member's target for it.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { salesTrackerApi, type TrackerSheet, type TrackerTemplate } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { monthKey, monthLabel } from './trackerFormat'

export default function MonthlyTargetsTab({ canManage }: { canManage: boolean }) {
  const [month, setMonth] = useState(monthKey())
  const [sheet, setSheet] = useState<TrackerSheet | null>(null)
  const [templates, setTemplates] = useState<TrackerTemplate[]>([])
  const [targets, setTargets] = useState<Record<string, number>>({})
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [draft, setDraft] = useState<Record<number, string>>({})
  const [busy, setBusy] = useState(false)
  const [resyncUrl, setResyncUrl] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      const [m, t] = await Promise.all([salesTrackerApi.month(month), salesTrackerApi.templates()])
      setSheet(m.data.sheet); setTargets(m.data.targets); setStaff(m.data.staff); setTemplates(t.data.templates)
      setDraft(Object.fromEntries(m.data.staff.map((s) => [s.id, m.data.targets[String(s.id)] ? String(m.data.targets[String(s.id)]) : ''])))
    } catch (e) { toast.error(getError(e)) }
  }, [month])
  useEffect(() => { setSheet(null); void load() }, [load])

  const run = async (fn: () => Promise<unknown>, ok: string) => {
    setBusy(true)
    try { await fn(); toast.success(ok); await load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!sheet) return <div className="flex justify-center py-10"><Spinner /></div>
  const total = Object.values(draft).reduce((t, v) => t + (+v || 0), 0)
  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-end gap-3">
        <label className="text-xs font-medium text-gray-600">Month
          <input type="month" className="input mt-1 block" value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} /></label>
        <p className="pb-2 text-sm text-gray-500">{monthLabel(month)}</p>
      </div>

      <div className="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
        <p className="text-sm font-semibold text-gray-800">Template for {monthLabel(month)}</p>
        <p className="mb-3 text-xs text-gray-500">This is the column layout every staff member sees for the month in the Sales Tracker. It is locked once the month has entries.</p>
        <div className="flex flex-wrap items-center gap-2">
          <select className="select !w-auto" value={sheet.template_id ?? ''} disabled={busy} onChange={(e) => void run(() => salesTrackerApi.chooseTemplate(month, +e.target.value), 'Template chosen for this month')}>
            {templates.map((t) => <option key={t.id} value={t.id}>{t.name}{t.is_default ? ' (default)' : ''}</option>)}
          </select>
          <Button size="sm" variant="secondary" disabled={busy} onClick={() => void run(() => salesTrackerApi.updateToLatest(month), 'Added the template’s newer columns to this month')}>Update to latest template</Button>
          {canManage && <Button size="sm" variant="secondary" disabled={busy} onClick={() => void run(async () => { const r = await salesTrackerApi.resync(month); setResyncUrl(r.data.google_url) }, 'Google Sheet rewritten from the app')}>Resync Google Sheet</Button>}
          {(resyncUrl || sheet.google_url) && <a className="text-sm text-emerald-700 hover:underline" target="_blank" rel="noreferrer" href={(resyncUrl || sheet.google_url) as string}>📗 Open Google Sheet</a>}
        </div>
        <p className="mt-2 text-[11px] text-gray-400">{sheet.columns.length} columns: {sheet.columns.map((c) => c.label).join(', ')}</p>
      </div>

      <div className="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
        <div className="mb-3 flex flex-wrap items-baseline justify-between gap-2">
          <div><p className="text-sm font-semibold text-gray-800">Sales targets</p>
            <p className="text-xs text-gray-500">“Save for {monthLabel(month)}” sets this month only. “Every month” sets the default used by any month without its own target.</p></div>
          <p className="text-sm text-gray-600">Team total: <b>₹{total.toLocaleString('en-IN')}</b></p>
        </div>
        <div className="divide-y divide-gray-100">
          {staff.map((s) => (
            <div key={s.id} className="flex flex-wrap items-center gap-2 py-2">
              <span className="w-44 truncate text-sm font-medium text-gray-800">{s.name}</span>
              <span className="text-gray-400">₹</span>
              <input type="number" min={0} className="input !w-36 !py-1.5" value={draft[s.id] ?? ''} placeholder="0" onChange={(e) => setDraft({ ...draft, [s.id]: e.target.value })} />
              <Button size="sm" disabled={busy || draft[s.id] === undefined || draft[s.id] === ''} onClick={() => void run(() => salesTrackerApi.setTarget(month, s.id, +draft[s.id]), `Target saved for ${monthLabel(month)}`)}>Save for {monthLabel(month)}</Button>
              <Button size="sm" variant="secondary" disabled={busy || draft[s.id] === undefined || draft[s.id] === ''} onClick={() => void run(() => salesTrackerApi.setTarget('common', s.id, +draft[s.id]), 'Saved as the every-month target')}>Every month</Button>
              {targets[String(s.id)] ? <span className="text-xs text-gray-400">current: ₹{targets[String(s.id)].toLocaleString('en-IN')}</span> : null}
            </div>))}
          {staff.length === 0 && <p className="py-4 text-sm text-gray-400">No staff found.</p>}
        </div>
      </div>
    </div>
  )
}
