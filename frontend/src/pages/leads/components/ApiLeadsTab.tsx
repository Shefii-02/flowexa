// Leads → API Integration → "API leads": the leads that arrived through the access tokens, filtered by date, assignment, staff and stage.
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadApiTokenApi } from '@/api'
import { Badge, EmptyState, Pagination, Spinner } from '@/components/ui'
import { fmt, formatPhone, getError } from '@/utils'

type Row = { id: number; name: string | null; phone: string; stage: string; token: string | null; assigned_to: number | null; staff: string | null; created_at: string }

export default function ApiLeadsTab({ tokens, staff }: { tokens: { id: number; name: string }[]; staff: { id: number; name: string }[] }) {
  const [f, setF] = useState({ from: '', to: '', assigned: '', stage: '', token_id: '', search: '' })
  const [page, setPage] = useState(1)
  const [res, setRes] = useState<any>(null)
  const [loading, setLoading] = useState(true)
  const set = (k: keyof typeof f, v: string) => { setF((p) => ({ ...p, [k]: v })); setPage(1) }

  const load = useCallback(() => {
    setLoading(true)
    const params: Record<string, unknown> = { page, per_page: 20 }
    Object.entries(f).forEach(([k, v]) => { if (v) params[k] = v })
    leadApiTokenApi.leads(params).then((r) => setRes(r.data)).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [f, page])
  useEffect(() => { const t = setTimeout(load, f.search ? 300 : 0); return () => clearTimeout(t) }, [load, f.search])

  const stages: { key: string; label: string }[] = res?.stages ?? []
  const stageLabel = (k: string) => stages.find((s) => s.key === k)?.label ?? k.replace(/_/g, ' ')
  const active = Object.values(f).some(Boolean)
  const s = res?.summary

  return (
    <div className="space-y-4">
      {s && (
        <div className="grid grid-cols-3 gap-3 text-center">
          {[['Received', s.total], ['Assigned', s.assigned], ['Unassigned', s.unassigned]].map(([l, v]) => (
            <div key={l as string} className="rounded-xl border border-gray-200 bg-white py-2"><p className="text-lg font-semibold text-gray-900">{fmt.number(v as number)}</p><p className="text-xs text-gray-500">{l}</p></div>
          ))}
        </div>
      )}
      <div className="flex flex-wrap items-center gap-2">
        <input className="input max-w-[200px]" placeholder="Search name / phone" value={f.search} onChange={(e) => set('search', e.target.value)} />
        <div className="flex items-center gap-1 text-xs text-gray-400">Received
          <input type="date" className="input !w-auto !py-1.5" value={f.from} max={f.to || undefined} onChange={(e) => set('from', e.target.value)} /> –
          <input type="date" className="input !w-auto !py-1.5" value={f.to} min={f.from || undefined} onChange={(e) => set('to', e.target.value)} /></div>
        <select className="select max-w-[190px]" value={f.assigned} onChange={(e) => set('assigned', e.target.value)}>
          <option value="">Assigned + unassigned</option><option value="unassigned">Unassigned</option><option value="assigned">Assigned (any staff)</option>
          {staff.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
        </select>
        <select className="select max-w-[160px]" value={f.stage} onChange={(e) => set('stage', e.target.value)}>
          <option value="">All stages</option>{stages.map((x) => <option key={x.key} value={x.key}>{x.label}</option>)}
        </select>
        {tokens.length > 1 && <select className="select max-w-[170px]" value={f.token_id} onChange={(e) => set('token_id', e.target.value)}>
          <option value="">All tokens</option>{tokens.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select>}
        {active && <button className="text-xs text-gray-400 hover:text-gray-600" onClick={() => { setF({ from: '', to: '', assigned: '', stage: '', token_id: '', search: '' }); setPage(1) }}>✕ Clear filters</button>}
      </div>

      {loading && !res ? <div className="flex justify-center py-10"><Spinner /></div> : !res?.data?.length ? (
        <EmptyState icon="🔌" title="No API leads" desc={active ? 'No leads match these filters.' : 'Leads sent through an access token will be listed here.'} />
      ) : (
        <div className={`table-wrapper ${loading ? 'opacity-60' : ''}`}>
          <table className="table">
            <thead><tr><th>Lead</th><th>Phone</th><th>Token</th><th>Stage</th><th>Assigned to</th><th>Received</th></tr></thead>
            <tbody>
              {(res.data as Row[]).map((r) => (
                <tr key={r.id}>
                  <td><Link to={`/crm/leads/${r.id}`} className="font-medium text-brand-700 hover:underline">{r.name || '—'}</Link></td>
                  <td className="font-mono text-xs text-gray-600">{formatPhone(r.phone)}</td>
                  <td className="text-xs text-gray-500">{r.token || '—'}</td>
                  <td><Badge variant="gray">{stageLabel(r.stage)}</Badge></td>
                  <td>{r.staff ? <span className="text-sm">{r.staff}</span> : <Badge variant="yellow">Unassigned</Badge>}</td>
                  <td className="text-xs text-gray-400">{fmt.relative(r.created_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <Pagination page={page} lastPage={res.last_page} total={res.total} perPage={20} onChange={setPage} />
        </div>
      )}
    </div>
  )
}
