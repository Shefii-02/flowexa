import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { useNavigate } from 'react-router-dom'
import { useStaffOptions, inputCls, PageTitle } from './hrPeople'

type Item = { label: string; done: boolean }
type List = { id: number; name: string; kind: string; due_on: string | null; status: string; items: Item[] }

/** Onboarding (new joiners) and Exits (leavers): a checklist per person, closed automatically when every item is ticked. */
export default function HrChecklistsPage({ kind }: { kind: 'onboarding' | 'exit' }) {
  const nav = useNavigate()
  const people = useStaffOptions()
  const [rows, setRows] = useState<List[]>([])
  const [uid, setUid] = useState('')
  const [due, setDue] = useState('')
  const load = useCallback(() => { api.get('/hr/checklists', { params: { kind } }).then(r => setRows(r.data?.data ?? [])).catch(() => toast.error('Could not load.')) }, [kind])
  useEffect(() => { load() }, [load])

  const start = async () => { try { await api.post('/hr/checklists', { user_id: Number(uid), kind, due_on: due || null }); setUid(''); setDue(''); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not start.') } }
  const toggle = async (l: List, i: number) => { const items = l.items.map((x, n) => n === i ? { ...x, done: !x.done } : x); setRows(rs => rs.map(r => r.id === l.id ? { ...r, items } : r)); await api.patch(`/hr/checklists/${l.id}`, { items }); load() }
  const settle = async (l: List) => {
    if (!window.confirm(`Prepare ${l.name}'s full and final pay up to ${l.due_on}? It is created as a draft payroll run for you to review and release.`)) return
    try {
      const r = await api.post(`/hr/checklists/${l.id}/settlement`)
      toast.success(`Prepared — net ₹${Math.round(r.data.net_pay).toLocaleString('en-IN')}. Review it under Payroll.`, { duration: 6000 }); load(); nav('/hr/admin/payroll')
    } catch (e: any) { toast.error(e?.response?.data?.errors?.settlement?.[0] ?? e?.response?.data?.message ?? 'Could not prepare the settlement.') }
  }
  const remove = async (id: number) => { await api.delete(`/hr/checklists/${id}`); load() }

  return (
    <div className="space-y-4">
      <PageTitle sub={kind === 'onboarding' ? 'A joining checklist per new employee.' : 'A leaving checklist per employee: handover, assets, access, settlement.'}>{kind === 'onboarding' ? 'Onboarding' : 'Exits'}</PageTitle>
      <div className="bg-white border border-gray-200 rounded-xl p-4 flex flex-wrap gap-2 items-center">
        <select className={inputCls} value={uid} onChange={e => setUid(e.target.value)}><option value="">Employee…</option>{people.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
        <input className={inputCls} type="date" value={due} onChange={e => setDue(e.target.value)} title={kind === 'onboarding' ? 'Joining date' : 'Last working day'} />
        <button disabled={!uid} onClick={start} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Start checklist</button>
      </div>
      {rows.length === 0 && <p className="text-sm text-gray-400">Nothing here yet.</p>}
      <div className="grid md:grid-cols-2 gap-3">
        {rows.map(l => { const done = l.items.filter(i => i.done).length; return (
          <div key={l.id} className="bg-white border border-gray-200 rounded-xl p-4">
            <div className="flex justify-between"><div><p className="text-sm font-medium">{l.name}</p><p className="text-xs text-gray-500">{done}/{l.items.length} done{l.due_on ? ` · ${new Date(l.due_on).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })}` : ''}</p></div>
              <span className={`text-xs h-fit px-2 py-0.5 rounded-full ${l.status === 'done' ? 'bg-green-50 text-green-700' : 'bg-amber-50 text-amber-700'}`}>{l.status === 'done' ? 'Complete' : 'In progress'}</span></div>
            <ul className="mt-2 space-y-1">{l.items.map((it, i) => <li key={i}><label className="flex items-center gap-2 text-sm cursor-pointer"><input type="checkbox" checked={it.done} onChange={() => toggle(l, i)} /><span className={it.done ? 'line-through text-gray-400' : ''}>{it.label}</span></label></li>)}</ul>
            <div className="mt-2 flex items-center gap-3">
              {kind === 'exit' && <button disabled={!l.due_on} onClick={() => settle(l)} title={l.due_on ? '' : 'Set the last working day first'} className="text-xs px-2.5 py-1 rounded-lg bg-indigo-600 text-white disabled:opacity-40">Prepare full &amp; final</button>}
              <button onClick={() => remove(l.id)} className="text-xs text-gray-400 hover:text-red-600">Delete</button>
            </div>
          </div>) })}
      </div>
    </div>
  )
}
