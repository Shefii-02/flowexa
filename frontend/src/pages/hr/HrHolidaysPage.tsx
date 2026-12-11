import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { inputCls, PageTitle } from './hrPeople'

type Holiday = { id: number; date: string; name: string }

/** Company holidays — used by attendance, payroll working days and lead assignment. */
export default function HrHolidaysPage() {
  const [rows, setRows] = useState<Holiday[]>([])
  const [date, setDate] = useState('')
  const [name, setName] = useState('')
  const load = useCallback(() => { api.get('/working-hours').then(r => setRows(r.data?.holidays ?? [])).catch(() => toast.error('Could not load holidays.')) }, [])
  useEffect(() => { load() }, [load])
  const add = async () => { try { await api.post('/working-hours/holidays', { date, name }); setDate(''); setName(''); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? e?.response?.data?.errors?.date?.[0] ?? 'Could not add.') } }
  const remove = async (id: number) => { await api.delete(`/working-hours/holidays/${id}`); load() }
  return (
    <div className="space-y-4">
      <PageTitle sub="A holiday is not a working day: nobody is marked absent and payroll skips it.">Holidays</PageTitle>
      <div className="bg-white border border-gray-200 rounded-xl p-4 flex flex-wrap gap-2">
        <input type="date" className={inputCls} value={date} onChange={e => setDate(e.target.value)} />
        <input className={`${inputCls} flex-1 min-w-[180px]`} placeholder="Holiday name, e.g. Diwali" value={name} onChange={e => setName(e.target.value)} />
        <button disabled={!date || !name.trim()} onClick={add} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">Add holiday</button>
      </div>
      <div className="bg-white border border-gray-200 rounded-xl divide-y divide-gray-50">
        {rows.length === 0 && <p className="p-6 text-center text-sm text-gray-400">No upcoming holidays.</p>}
        {rows.map(h => <div key={h.id} className="flex items-center justify-between px-4 py-2 text-sm"><span><b className="font-medium">{new Date(h.date).toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}</b> · {h.name}</span><button onClick={() => remove(h.id)} className="text-xs text-gray-400 hover:text-red-600">Remove</button></div>)}
      </div>
    </div>
  )
}
