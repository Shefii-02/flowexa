// My field visits for a day: each GPS check-in in order, the distance between stops, and a map link per stop.
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { getError, todayLocal } from '@/utils'

const km = (m: number) => (m >= 1000 ? `${(m / 1000).toFixed(1)} km` : `${m} m`)
export default function FieldVisitsPage() {
  const [date, setDate] = useState(todayLocal())
  const [d, setD] = useState<any>(null)
  useEffect(() => { setD(null); api.get('/leads/visits/route', { params: { date } }).then(r => setD(r.data)).catch(e => toast.error(getError(e))) }, [date])
  return (
    <div className="max-w-3xl mx-auto space-y-4 pb-10">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div><h1 className="page-title">📍 Field Visits</h1><p className="page-sub">Your check-ins for the day, in order. Check in from a lead's page (“📍 Check in (visit)”).</p></div>
        <input type="date" className="input" max={todayLocal()} value={date} onChange={e => setDate(e.target.value)} />
      </div>
      {!d ? <div className="flex justify-center py-12"><Spinner /></div> : d.visits.length === 0 ? <div className="text-center py-12 text-gray-400"><div className="text-4xl mb-2">🧭</div>No visits checked in on this day.</div> : (
        <>
          <div className="grid grid-cols-2 gap-3"><div className="rounded-2xl bg-gradient-to-br from-orange-400 to-rose-500 text-white p-3.5"><div className="text-xs text-white/80">Visits</div><div className="text-2xl font-bold">{d.visits.length}</div></div>
            <div className="rounded-2xl bg-gradient-to-br from-sky-500 to-indigo-600 text-white p-3.5"><div className="text-xs text-white/80">Route (straight line)</div><div className="text-2xl font-bold">{km(d.total_m)}</div></div></div>
          <ol className="space-y-2">{d.visits.map((v: any, i: number) => (
            <li key={v.id} className="flex gap-3 bg-white border border-gray-100 rounded-2xl shadow-sm p-3">
              <div className="w-8 h-8 rounded-full bg-orange-100 text-orange-700 font-bold flex items-center justify-center shrink-0">{i + 1}</div>
              <div className="flex-1 min-w-0">
                <Link to={`/crm/leads/${v.lead_id}`} className="font-medium text-gray-900 hover:text-indigo-600">{v.name}</Link>
                <div className="text-xs text-gray-500">{new Date(v.at).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })}{v.leg_m > 0 && ` · ${km(v.leg_m)} from the previous stop`}</div>
                {v.note && <div className="text-xs text-gray-600 mt-0.5">“{v.note}”</div>}
              </div>
              <a href={v.map} target="_blank" rel="noreferrer" className="text-xs text-indigo-600 hover:underline self-center whitespace-nowrap">View on map ↗</a>
            </li>))}</ol>
        </>)}
    </div>
  )
}
