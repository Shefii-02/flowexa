import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { useStaffAgents } from '@/hooks/useStaffAgents'
import { confirmDialog } from '@/lib/confirmDialog'
import { getError } from '@/utils'
import { ListSkeleton } from '@/components/ui'

type Freq = 'daily' | 'weekly' | 'biweekly' | 'monthly' | 'dates' | 'once'
type Template = {
  id: number; title: string; description: string | null; category: string | null; priority: string
  assignee_ids: number[]; assignees: { id: number; name: string }[]
  frequency: Freq; weekdays: number[] | null; month_day: number | null; dates: string[] | null
  start_date: string | null; end_date: string | null; due_time: string | null
  skip_weekly_off: boolean; skip_on_leave: boolean; is_active: boolean
}
type Form = Omit<Template, 'id' | 'assignees' | 'description'> & { id?: number; description: string }

const FREQ: { key: Freq; label: string }[] = [
  { key: 'daily', label: 'Every day' }, { key: 'weekly', label: 'Weekly (pick days)' }, { key: 'biweekly', label: 'Every 2 weeks' },
  { key: 'monthly', label: 'Monthly' }, { key: 'dates', label: 'Selected dates' }, { key: 'once', label: 'Once (pre-set date)' },
]
const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
const CATEGORIES = ['hr', 'attendance', 'reports', 'accounts', 'sales', 'other']
const empty = (): Form => ({
  title: '', description: '', category: 'hr', priority: 'medium', assignee_ids: [], frequency: 'daily', weekdays: [1, 2, 3, 4, 5], month_day: 1, dates: [],
  start_date: null, end_date: null, due_time: '18:00', skip_weekly_off: true, skip_on_leave: true, is_active: true,
})

function summary(t: Template): string {
  switch (t.frequency) {
    case 'daily': return 'Every day'
    case 'weekly': return 'Every ' + (t.weekdays ?? []).map(d => DAYS[d]).join(', ')
    case 'biweekly': return 'Every 2 weeks · ' + (t.weekdays ?? []).map(d => DAYS[d]).join(', ')
    case 'monthly': return `Monthly · day ${t.month_day}`
    case 'once': return 'Once · ' + (t.dates ?? [])[0]
    default: return `${(t.dates ?? []).length} selected dates`
  }
}

/** Tasks → Routine: set-once tasks that appear in each person's daily tasks automatically (daily report, attendance sheet…). */
export default function RoutineTasksPage() {
  const agents = useStaffAgents()
  const [rows, setRows] = useState<Template[]>([])
  const [loading, setLoading] = useState(true)
  const [form, setForm] = useState<Form | null>(null)
  const [dateInput, setDateInput] = useState('')

  const load = useCallback(() => {
    api.get('/tasks/templates').then(r => setRows(r.data?.templates ?? []))
      .catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [])
  useEffect(load, [load])

  const set = <K extends keyof Form>(k: K, v: Form[K]) => setForm(f => (f ? { ...f, [k]: v } : f))
  const toggleIn = (k: 'assignee_ids' | 'weekdays', v: number) =>
    setForm(f => { if (!f) return f; const cur = (f[k] ?? []) as number[]; return { ...f, [k]: cur.includes(v) ? cur.filter(x => x !== v) : [...cur, v] } })

  const save = async () => {
    if (!form) return
    const body = { ...form, due_time: form.due_time || null, start_date: form.start_date || null, end_date: form.end_date || null }
    try {
      if (form.id) await api.put(`/tasks/templates/${form.id}`, body); else await api.post('/tasks/templates', body)
      toast.success('Saved — due tasks are created automatically each day'); setForm(null); load()
    } catch (e) { toast.error(getError(e)) }
  }
  const runNow = async () => {
    try { const r = await api.post('/tasks/templates/run'); toast.success(`${r.data?.created ?? 0} tasks created for today`) } catch (e) { toast.error(getError(e)) }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h1 className="page-title">Routine tasks</h1>
          <p className="page-sub">Set a task once — it lands in each person's daily tasks on the days you choose (reports, attendance sheet, month-end…).</p>
        </div>
        <div className="flex gap-2">
          <button onClick={runNow} className="px-3 py-2 border border-gray-300 rounded-lg text-sm">Create today's now</button>
          <button onClick={() => setForm(empty())} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700">+ New routine task</button>
        </div>
      </div>

      {loading ? <ListSkeleton rows={4} /> : rows.length === 0 ? <p className="text-sm text-gray-400">No routine tasks yet.</p> : (
        <div className="bg-white border border-gray-200 rounded-xl divide-y">
          {rows.map(t => (
            <div key={t.id} className={`p-3 flex flex-wrap items-center gap-3 ${t.is_active ? '' : 'opacity-50'}`}>
              <div className="flex-1 min-w-[200px]">
                <p className="font-medium text-sm">{t.title} {t.category && <span className="ml-1 text-[11px] uppercase text-gray-400">{t.category}</span>}</p>
                <p className="text-xs text-gray-500">{summary(t)}{t.due_time ? ` · by ${t.due_time.slice(0, 5)}` : ''} · {t.assignees.map(a => a.name).join(', ')}</p>
              </div>
              <button className="text-xs text-indigo-600" onClick={() => setForm({ ...t, description: t.description ?? '', dates: t.dates ?? [], weekdays: t.weekdays ?? [], due_time: t.due_time?.slice(0, 5) ?? '' })}>Edit</button>
              <button className="text-xs text-gray-500" onClick={() => api.post(`/tasks/templates/${t.id}/toggle`).then(load)}>{t.is_active ? 'Pause' : 'Resume'}</button>
              <button className="text-xs text-red-500" onClick={async () => { if (await confirmDialog('Delete this routine task? Tasks already created stay.')) api.delete(`/tasks/templates/${t.id}`).then(load).catch(e => toast.error(getError(e))) }}>Delete</button>
            </div>
          ))}
        </div>
      )}

      {form && (
        <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4" onClick={() => setForm(null)}>
          <div className="bg-white rounded-xl w-full max-w-lg max-h-[90vh] overflow-y-auto p-5 space-y-3" onClick={e => e.stopPropagation()}>
            <h2 className="font-semibold">{form.id ? 'Edit' : 'New'} routine task</h2>
            <input className="input w-full" placeholder="Task (e.g. Send daily report)" value={form.title} onChange={e => set('title', e.target.value)} />
            <textarea className="input w-full" rows={2} placeholder="Details (optional)" value={form.description} onChange={e => set('description', e.target.value)} />
            <div className="grid grid-cols-3 gap-2">
              <select className="input" value={form.category ?? ''} onChange={e => set('category', e.target.value)}>{CATEGORIES.map(c => <option key={c}>{c}</option>)}</select>
              <select className="input" value={form.priority} onChange={e => set('priority', e.target.value)}><option>low</option><option>medium</option><option>high</option></select>
              <input type="time" className="input" value={form.due_time ?? ''} onChange={e => set('due_time', e.target.value)} title="Due by" />
            </div>

            <div>
              <p className="text-xs font-medium text-gray-500 mb-1">Who (each gets their own task)</p>
              <div className="flex flex-wrap gap-1 max-h-32 overflow-y-auto">
                {agents.map(a => (
                  <button key={a.id} type="button" onClick={() => toggleIn('assignee_ids', a.id)}
                    className={`px-2 py-1 rounded-full text-xs border ${form.assignee_ids.includes(a.id) ? 'bg-indigo-600 text-white border-indigo-600' : 'border-gray-300 text-gray-600'}`}>{a.name}</button>
                ))}
              </div>
            </div>

            <div>
              <p className="text-xs font-medium text-gray-500 mb-1">How often</p>
              <select className="input w-full" value={form.frequency} onChange={e => set('frequency', e.target.value as Freq)}>{FREQ.map(f => <option key={f.key} value={f.key}>{f.label}</option>)}</select>
            </div>
            {(form.frequency === 'weekly' || form.frequency === 'biweekly') && (
              <div className="flex gap-1">{DAYS.map((d, i) => (
                <button key={d} type="button" onClick={() => toggleIn('weekdays', i)}
                  className={`flex-1 py-1 rounded text-xs border ${(form.weekdays ?? []).includes(i) ? 'bg-indigo-600 text-white border-indigo-600' : 'border-gray-300 text-gray-600'}`}>{d}</button>
              ))}</div>
            )}
            {form.frequency === 'monthly' && (
              <label className="text-sm flex items-center gap-2">Day of month
                <input type="number" min={1} max={31} className="input w-20" value={form.month_day ?? 1} onChange={e => set('month_day', Number(e.target.value))} />
                <span className="text-xs text-gray-400">(31 = last day in shorter months)</span></label>
            )}
            {(form.frequency === 'dates' || form.frequency === 'once') && (
              <div className="space-y-1">
                <div className="flex gap-2">
                  <input type="date" className="input flex-1" value={dateInput} onChange={e => setDateInput(e.target.value)} />
                  <button type="button" className="px-3 border rounded-lg text-sm" onClick={() => {
                    if (!dateInput) return
                    set('dates', form.frequency === 'once' ? [dateInput] : Array.from(new Set([...(form.dates ?? []), dateInput])).sort()); setDateInput('')
                  }}>Add</button>
                </div>
                <div className="flex flex-wrap gap-1">{(form.dates ?? []).map(d => (
                  <span key={d} className="px-2 py-0.5 rounded-full bg-gray-100 text-xs">{d} <button onClick={() => set('dates', (form.dates ?? []).filter(x => x !== d))}>×</button></span>
                ))}</div>
              </div>
            )}
            {form.frequency !== 'once' && form.frequency !== 'dates' && (
              <div className="grid grid-cols-2 gap-2 text-xs text-gray-500">
                <label>Starts<input type="date" className="input w-full" value={form.start_date ?? ''} onChange={e => set('start_date', e.target.value || null)} /></label>
                <label>Ends (optional)<input type="date" className="input w-full" value={form.end_date ?? ''} onChange={e => set('end_date', e.target.value || null)} /></label>
              </div>
            )}
            <label className="text-sm flex items-center gap-2"><input type="checkbox" checked={form.skip_weekly_off} onChange={e => set('skip_weekly_off', e.target.checked)} /> Skip a person's weekly off</label>
            <label className="text-sm flex items-center gap-2"><input type="checkbox" checked={form.skip_on_leave} onChange={e => set('skip_on_leave', e.target.checked)} /> Skip days they are on approved leave</label>

            <div className="flex justify-end gap-2 pt-2">
              <button className="px-3 py-2 text-sm" onClick={() => setForm(null)}>Cancel</button>
              <button className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm" onClick={save}>Save</button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
