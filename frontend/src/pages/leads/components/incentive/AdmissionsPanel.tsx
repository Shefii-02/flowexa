// Converted leads — audit history: each admission with its status, who held which role, and the allocation on file (with the override form).
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { Link } from 'react-router-dom'
import { leadJourneyApi, payoutApi } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import { usePermission } from '@/store'

type Row = Awaited<ReturnType<typeof payoutApi.audit>>['data']['rows'][number]
type Version = Awaited<ReturnType<typeof payoutApi.contribution>>['data']['versions'][number]
const TONE: Record<string, string> = { approved: 'bg-emerald-50 text-emerald-700', awaiting: 'bg-amber-50 text-amber-700', rejected: 'bg-red-50 text-red-700' }

export default function AdmissionsPanel() {
  const canManage = usePermission('leads.manage')
  const [status, setStatus] = useState('')
  const [rows, setRows] = useState<Row[] | null>(null)
  const [open, setOpen] = useState<number | null>(null)
  const [versions, setVersions] = useState<Version[]>([])
  const [edit, setEdit] = useState<{ reason: string; rows: { user_id: number; name: string | null; role: string; percent: number }[] } | null>(null)
  const [queue, setQueue] = useState<{ id: number; lead_id: number; lead_name: string | null; created_at: string }[]>([])
  useEffect(() => { leadJourneyApi.queue('pending').then((r) => setQueue(r.data.splits)).catch(() => undefined) }, [])
  const load = () => { setRows(null); payoutApi.audit({ status: status || undefined }).then((r) => setRows(r.data.rows)).catch(() => setRows([])) }
  useEffect(load, [status])

  const show = async (id: number) => { if (open === id) { setOpen(null); return } setOpen(id); setEdit(null); const r = await payoutApi.contribution(id).catch(() => null); setVersions(r?.data.versions ?? []) }
  const total = edit ? Math.round(edit.rows.reduce((a, r) => a + Number(r.percent || 0), 0) * 1000) / 1000 : 0
  const save = async (id: number) => {
    if (!edit) return
    try { await payoutApi.override(id, edit.reason, edit.rows.map((r) => ({ user_id: r.user_id, role: r.role, percent: Number(r.percent) }))); toast.success('Saved as a new version'); setEdit(null); const r = await payoutApi.contribution(id); setVersions(r.data.versions); load() }
    catch (e) { toast.error(getError(e)) }
  }

  return (
    <div className="space-y-3">
      {queue.length > 0 && (
        <div className="card divide-y divide-gray-100"><p className="px-4 py-3 text-sm font-semibold text-gray-800">Splits waiting for your decision ({queue.length})</p>
          {queue.map((q) => <div key={q.id} className="flex items-center gap-3 px-4 py-2 text-xs"><span className="flex-1 font-medium">{q.lead_name ?? `Lead #${q.lead_id}`}</span><span className="text-gray-400">{fmt.date(q.created_at as any)}</span><Link className="text-brand-600 hover:underline" to={`/crm/leads/${q.lead_id}`}>Review &amp; allocate →</Link></div>)}
        </div>
      )}
      <select className="select w-44" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">Any status</option><option value="awaiting">Awaiting approval</option><option value="approved">Approved</option><option value="rejected">Rejected</option></select>
      {!rows ? <div className="card p-6"><Spinner /></div> : (
        <div className="card overflow-x-auto"><table className="w-full text-xs"><thead><tr className="text-left text-gray-500"><th className="p-2">Lead</th><th className="p-2">Converted</th><th className="p-2">Status</th><th className="p-2">Owner</th><th className="p-2">Follow-up</th><th className="p-2">Closer</th><th className="p-2">Receiver</th><th className="p-2">Allocation</th><th className="p-2" /></tr></thead>
          <tbody>{rows.length === 0 && <tr><td colSpan={9} className="p-6 text-center text-gray-400">No converted leads.</td></tr>}
            {rows.map((r) => (<>
              <tr key={r.lead_id} className="border-t border-gray-100"><td className="p-2 font-medium">{r.name}</td><td className="p-2">{r.enrolled_at ? fmt.date(r.enrolled_at as any) : '—'}</td><td className="p-2"><span className={`rounded px-1.5 py-0.5 ${TONE[r.status]}`}>{r.status}</span></td>
                {['owner', 'follow_up', 'closer', 'receiver'].map((k) => <td key={k} className="p-2">{(r.roles[k] ?? []).join(', ') || '—'}</td>)}
                <td className="p-2">{r.allocation_versions ? `v${r.allocation_versions}` : 'not saved'}{r.reversals ? ` · ${r.reversals} reversal(s)` : ''}</td><td className="p-2"><button type="button" className="text-brand-600 hover:underline" onClick={() => void show(r.lead_id)}>{open === r.lead_id ? 'Close' : 'Details'}</button></td></tr>
              {open === r.lead_id && <tr key={`d${r.lead_id}`}><td colSpan={9} className="bg-gray-50 p-3 space-y-2">
                {versions.length === 0 && <p className="text-gray-400">No allocation saved yet — it is saved when the admission is approved.</p>}
                {versions.map((v) => <div key={v.id}><p className="font-semibold text-gray-700">Version {v.version}{v.policy_version ? ` · policy v${v.policy_version}` : ''} · {fmt.date(v.created_at as any)}{v.created_by ? ` · ${v.created_by}` : ''}{v.override_reason ? ` · override: ${v.override_reason}` : ''}</p>
                  <p className="text-gray-600">{v.rows.map((x) => `${x.name ?? '#' + x.user_id} (${x.role.replace('_', ' ')}) ${x.percent}%`).join(' · ')}</p></div>)}
                {canManage && versions.length > 0 && !edit && <button type="button" className="text-brand-600 hover:underline" onClick={() => setEdit({ reason: '', rows: versions[0].rows.map((x) => ({ ...x })) })}>Override allocation…</button>}
                {edit && <div className="space-y-2">
                  {edit.rows.map((x, i) => <div key={i} className="flex items-center gap-2"><span className="w-48">{x.name} <span className="text-gray-400">({x.role.replace('_', ' ')})</span></span><input type="number" min={0} step="any" className="input w-24" value={x.percent} onChange={(e) => setEdit({ ...edit, rows: edit.rows.map((y, j) => (j === i ? { ...y, percent: Number(e.target.value) } : y)) })} /> %</div>)}
                  <p className={Math.abs(total - 100) > 0.0005 ? 'text-red-600' : 'text-emerald-600'}>Total {total}% {Math.abs(total - 100) > 0.0005 ? '— must be exactly 100%' : '✓'}</p>
                  <input className="input w-full" placeholder="Reason for the override (required)" value={edit.reason} onChange={(e) => setEdit({ ...edit, reason: e.target.value })} />
                  <div className="flex gap-2"><Button disabled={!edit.reason.trim() || Math.abs(total - 100) > 0.0005} onClick={() => void save(r.lead_id)}>Save as new version</Button><Button variant="secondary" onClick={() => setEdit(null)}>Cancel</Button></div></div>}
              </td></tr>}
            </>))}</tbody></table></div>
      )}
    </div>
  )
}
