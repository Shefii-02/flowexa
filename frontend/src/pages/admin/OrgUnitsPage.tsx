import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { inputCls, PageTitle } from '../hr/hrPeople'

type Unit = { id: number; kind: 'department' | 'branch'; name: string; people: number }

/** Departments and branches. Staff get a department on their profile and a location (branch) in HR; this is where the lists are kept. */
export default function OrgUnitsPage() {
  const [rows, setRows] = useState<Unit[]>([]); const [name, setName] = useState({ department: '', branch: '' })
  const load = useCallback(() => { api.get('/admin/org-units').then(r => setRows(r.data.data)).catch(() => toast.error('Could not load.')) }, [])
  useEffect(() => { load() }, [load])
  const add = async (kind: 'department' | 'branch') => { try { await api.post('/admin/org-units', { kind, name: name[kind] }); setName(n => ({ ...n, [kind]: '' })); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not add.') } }
  const remove = async (u: Unit) => { try { await api.delete(`/admin/org-units/${u.id}`); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not remove.') } }
  const Col = ({ kind, title }: { kind: 'department' | 'branch'; title: string }) => (
    <div className="bg-white border border-gray-200 rounded-xl p-4">
      <h3 className="text-sm font-semibold text-gray-800 mb-2">{title}</h3>
      <div className="flex gap-2 mb-3"><input className={`${inputCls} flex-1`} placeholder={kind === 'department' ? 'e.g. Sales' : 'e.g. Kochi office'} value={name[kind]} onChange={e => setName(n => ({ ...n, [kind]: e.target.value }))} onKeyDown={e => e.key === 'Enter' && name[kind].trim() && add(kind)} />
        <button disabled={!name[kind].trim()} onClick={() => add(kind)} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Add</button></div>
      <ul className="divide-y divide-gray-50">{rows.filter(r => r.kind === kind).length === 0 && <li className="py-3 text-sm text-gray-400">None yet.</li>}
        {rows.filter(r => r.kind === kind).map(r => <li key={r.id} className="flex items-center justify-between py-1.5 text-sm"><span>{r.name} <span className="text-xs text-gray-400">· {r.people} {r.people === 1 ? 'person' : 'people'}</span></span><button onClick={() => remove(r)} className="text-xs text-gray-400 hover:text-red-600">Remove</button></li>)}</ul>
    </div>)
  return (
    <div className="space-y-4">
      <PageTitle sub="Pick a person's department on their staff profile and their location in HR → Employee profile.">Departments & branches</PageTitle>
      <div className="grid md:grid-cols-2 gap-3"><Col kind="department" title="Departments" /><Col kind="branch" title="Branches / locations" /></div>
    </div>
  )
}
