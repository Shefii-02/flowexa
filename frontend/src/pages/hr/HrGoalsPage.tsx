import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { useStaffOptions, inputCls, PageTitle } from './hrPeople'

type Goal = { id: number; user_id: number; name: string; title: string; description: string | null; period: string | null; progress: number; status: string; rating: number | null; review_note: string | null }

/** Goals and reviews: people track their own goals; managers set goals for their team and add a 1–5 review. */
export default function HrGoalsPage() {
  const people = useStaffOptions()
  const [rows, setRows] = useState<Goal[]>([])
  const [manage, setManage] = useState(false)
  const [f, setF] = useState({ user_id: '', title: '', period: '' })
  const load = useCallback(() => { api.get('/hr/goals').then(r => { setRows(r.data?.data ?? []); setManage(!!r.data?.can_manage) }).catch(() => toast.error('Could not load goals.')) }, [])
  useEffect(() => { load() }, [load])

  const add = async () => { try { await api.post('/hr/goals', { title: f.title, period: f.period || null, user_id: f.user_id ? Number(f.user_id) : null }); setF({ user_id: '', title: '', period: '' }); load() } catch { toast.error('Could not add.') } }
  const patch = async (id: number, d: object) => { try { await api.patch(`/hr/goals/${id}`, d); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not save.') } }

  return (
    <div className="space-y-4">
      <PageTitle sub={manage ? 'Set goals for your people, track progress and add a review.' : 'Your goals and progress.'}>Goals & reviews</PageTitle>
      <div className="bg-white border border-gray-200 rounded-xl p-4 flex flex-wrap gap-2">
        {manage && <select className={inputCls} value={f.user_id} onChange={e => setF({ ...f, user_id: e.target.value })}><option value="">Me</option>{people.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</select>}
        <input className={`${inputCls} flex-1 min-w-[200px]`} placeholder="Goal, e.g. Close 12 enrolments" value={f.title} onChange={e => setF({ ...f, title: e.target.value })} />
        <input className={`${inputCls} w-28`} placeholder="2026-Q4" value={f.period} onChange={e => setF({ ...f, period: e.target.value })} />
        <button disabled={!f.title.trim()} onClick={add} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Add goal</button>
      </div>
      {rows.length === 0 && <p className="text-sm text-gray-400">No goals yet.</p>}
      <div className="grid md:grid-cols-2 gap-3">
        {rows.map(g => (
          <div key={g.id} className="bg-white border border-gray-200 rounded-xl p-4 space-y-2">
            <div className="flex justify-between gap-2"><div><p className="text-sm font-medium text-gray-900">{g.title}</p><p className="text-xs text-gray-500">{g.name}{g.period ? ` · ${g.period}` : ''}</p></div>
              <span className={`text-xs h-fit px-2 py-0.5 rounded-full ${g.status === 'done' ? 'bg-green-50 text-green-700' : g.status === 'dropped' ? 'bg-gray-100 text-gray-500' : 'bg-blue-50 text-blue-700'}`}>{g.status}</span></div>
            <div className="flex items-center gap-2"><input type="range" min={0} max={100} step={5} value={g.progress} disabled={g.status !== 'open'} onChange={e => setRows(rs => rs.map(x => x.id === g.id ? { ...x, progress: Number(e.target.value) } : x))} onMouseUp={e => patch(g.id, { progress: Number((e.target as HTMLInputElement).value) })} onTouchEnd={e => patch(g.id, { progress: Number((e.target as HTMLInputElement).value) })} className="flex-1" /><span className="text-xs w-9 text-right">{g.progress}%</span></div>
            <div className="flex flex-wrap items-center gap-2 text-xs">
              {g.status === 'open' && <button onClick={() => patch(g.id, { status: 'done' })} className="text-green-700 hover:underline">Mark done</button>}
              {g.status === 'open' && <button onClick={() => patch(g.id, { status: 'dropped' })} className="text-gray-500 hover:underline">Drop</button>}
              {manage && <><span className="text-gray-300">|</span><span className="text-gray-500">Review:</span>
                {[1, 2, 3, 4, 5].map(n => <button key={n} onClick={() => patch(g.id, { rating: n })} className={`w-6 h-6 rounded ${g.rating && n <= g.rating ? 'bg-amber-400 text-white' : 'bg-gray-100 text-gray-500'}`}>{n}</button>)}</>}
              {!manage && g.rating && <span className="text-amber-600">Review: {g.rating}/5</span>}
            </div>
            {manage && <input className={`${inputCls} w-full text-xs`} placeholder="Review note…" defaultValue={g.review_note ?? ''} onBlur={e => e.target.value !== (g.review_note ?? '') && patch(g.id, { review_note: e.target.value })} />}
            {!manage && g.review_note && <p className="text-xs text-gray-600 bg-gray-50 rounded p-2">{g.review_note}</p>}
          </div>))}
      </div>
    </div>
  )
}
