import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadDeletedApi } from '@/api'
import { Button, ConfirmModal, Drawer, EmptyState, Pagination, Spinner, TableSkeleton } from '@/components/ui'
import { fmt, getError } from '@/utils'

interface Row { id: number; name: string | null; phone: string | null; category: string | null; stage: string; source: string | null; staff: string | null; created_at: string; deleted_at: string; verified_at?: string | null; delete_reason?: string | null; deleted_by?: string | null }

/** Deleted leads: everything removed from the lead list, with restore and (after a confirmation) permanent delete. */
export default function DeletedLeadsPage() {
  const [rows, setRows] = useState<Row[]>([])
  const [loading, setLoading] = useState(true)
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [search, setSearch] = useState('')
  const qs = new URLSearchParams(window.location.search)   // the dashboard's "Deleted" number opens this with its dates
  const [from, setFrom] = useState(qs.get('from') ?? '')
  const [to, setTo] = useState(qs.get('to') ?? '')
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [busy, setBusy] = useState(false)
  const [confirmPurge, setConfirmPurge] = useState(false)
  const [viewing, setViewing] = useState<{ id: number; detail: any | null } | null>(null)   // the View drawer
  const [verifyNeeded, setVerifyNeeded] = useState(false)   // Leads Settings → verify deleted leads
  const [rollback, setRollback] = useState<Row | null>(null)   // one lead being rolled back (restored)

  const load = useCallback(() => {
    setLoading(true)
    leadDeletedApi.list({ page, search: search || undefined, from: from || undefined, to: to || undefined, per_page: 20 })
      .then(r => { setRows(r.data.data ?? []); setLastPage(r.data.last_page ?? 1); setTotal(r.data.total ?? 0); setVerifyNeeded(!!r.data.verify_needed); setPicked(new Set()) })
      .catch(e => toast.error(getError(e)))
      .finally(() => setLoading(false))
  }, [page, search, from, to])
  useEffect(() => { load() }, [load])

  const ids = [...picked]
  const openView = (r: Row) => { setViewing({ id: r.id, detail: null }); leadDeletedApi.show(r.id).then(x => setViewing({ id: r.id, detail: x.data.data })).catch(e => { toast.error(getError(e)); setViewing(null) }) }
  const restoreOne = async (r: Row) => {
    setBusy(true)
    try { const x = await leadDeletedApi.restore([r.id]); toast.success(x.data.message); setRollback(null); setViewing(null); load() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const verify = async () => {
    setBusy(true)
    try { const r = await leadDeletedApi.verify(ids); toast.success(r.data.message); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const act = async (kind: 'restore' | 'purge') => {
    setBusy(true)
    try {
      const r = await (kind === 'restore' ? leadDeletedApi.restore(ids) : leadDeletedApi.purge(ids))
      toast.success(r.data.message)
      setConfirmPurge(false); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const all = rows.length > 0 && rows.every(r => picked.has(r.id))

  return (
    <div className="space-y-5" data-testid="deleted-leads">
      <div>
        <h1 className="page-title">Deleted Leads</h1>
        <p className="page-sub">Leads that were removed from the list. Restore one to put it back with its history, or delete it for good.</p>
      </div>

      <div className="card p-4 flex flex-wrap items-end gap-3">
        <label className="text-xs text-gray-600">Search<input className="input mt-1" placeholder="Name or phone" value={search} onChange={e => { setSearch(e.target.value); setPage(1) }} /></label>
        <label className="text-xs text-gray-600">Deleted from<input type="date" className="input mt-1" value={from} onChange={e => { setFrom(e.target.value); setPage(1) }} /></label>
        <label className="text-xs text-gray-600">to<input type="date" className="input mt-1" value={to} onChange={e => { setTo(e.target.value); setPage(1) }} /></label>
        <div className="flex-1" />
        {verifyNeeded && <Button variant="secondary" disabled={ids.length === 0} loading={busy} onClick={verify}>✓ Verify{ids.length ? ` (${ids.length})` : ''}</Button>}
        <Button variant="secondary" disabled={ids.length === 0} loading={busy} onClick={() => act('restore')}>Restore{ids.length ? ` (${ids.length})` : ''}</Button>
        <Button variant="danger" disabled={ids.length === 0} onClick={() => setConfirmPurge(true)}>Delete permanently</Button>
      </div>

      {loading ? <TableSkeleton rows={6} cols={6} /> : rows.length === 0 ? (
        <EmptyState icon="🗑️" title="No deleted leads" desc="Leads you delete from All Leads show up here." />
      ) : (
        <div className="card overflow-x-auto">
          <table className="table">
            <thead><tr>
              <th><input type="checkbox" checked={all} onChange={e => setPicked(e.target.checked ? new Set(rows.map(r => r.id)) : new Set())} /></th>
              <th>Name</th><th>Phone</th><th>Category</th><th>Stage</th><th>Staff</th><th>Source</th><th>Created</th><th>Deleted</th><th>Reason</th>{verifyNeeded && <th>Verified</th>}<th className="text-right">Actions</th>
            </tr></thead>
            <tbody>
              {rows.map(r => (
                <tr key={r.id}>
                  <td><input type="checkbox" checked={picked.has(r.id)} onChange={e => setPicked(p => { const n = new Set(p); e.target.checked ? n.add(r.id) : n.delete(r.id); return n })} /></td>
                  <td className="font-medium text-gray-900">{r.name || '—'}</td>
                  <td className="font-mono text-xs">{r.phone}</td>
                  <td>{r.category || '—'}</td>
                  <td className="capitalize">{r.stage.replace('_', ' ')}</td>
                  <td>{r.staff || '—'}</td>
                  <td>{r.source || '—'}</td>
                  <td className="text-xs text-gray-500">{fmt.date(r.created_at)}</td>
                  <td className="text-xs text-gray-500">{fmt.date(r.deleted_at)}{r.deleted_by && <span className="block text-gray-400">by {r.deleted_by}</span>}</td>
                  <td className="max-w-[220px] truncate text-xs text-gray-600" title={r.delete_reason ?? ''}>{r.delete_reason || <span className="text-gray-300">—</span>}</td>
                  {verifyNeeded && <td>{r.verified_at ? <span className="badge badge-green">Verified</span> : <span className="badge badge-yellow">Waiting</span>}</td>}
                  <td className="whitespace-nowrap text-right space-x-2">
                    <button className="text-xs px-2.5 py-1 border border-brand-200 rounded-lg text-brand-600 hover:bg-brand-50" onClick={() => openView(r)}>View</button>
                    <button className="text-xs px-2.5 py-1 border border-green-200 rounded-lg text-green-700 hover:bg-green-50" onClick={() => setRollback(r)}>↩ Roll back</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <Pagination page={page} lastPage={lastPage} total={total} perPage={20} onChange={setPage} />

      <ConfirmModal open={confirmPurge} title="Delete permanently?" message={`${ids.length} lead(s) will be removed for good. This cannot be undone.`}
        confirmLabel="Delete permanently" onConfirm={() => act('purge')} onCancel={() => setConfirmPurge(false)} loading={busy} />

      <ConfirmModal open={rollback !== null} title="Roll back this delete?" message={`${rollback?.name || rollback?.phone || 'This lead'} goes back into the lead list with its history, owner and stage.`}
        confirmLabel="Roll back" onConfirm={() => rollback && restoreOne(rollback)} onCancel={() => setRollback(null)} loading={busy} />

      <Drawer open={viewing !== null} onClose={() => setViewing(null)} size="md" title={viewing?.detail?.name || viewing?.detail?.phone || 'Deleted lead'}
        footer={viewing?.detail ? <div className="flex justify-end"><Button loading={busy} onClick={() => restoreOne({ id: viewing.id } as Row)}>↩ Roll back this delete</Button></div> : undefined}>
        {!viewing?.detail ? <div className="flex justify-center py-10"><Spinner /></div> : (() => {
          const d = viewing.detail
          return (
            <div className="space-y-4 text-sm">
              <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-red-800">
                <p className="font-medium">Deleted {d.deleted_at ? fmt.date(d.deleted_at) : ''}{d.deleted_by ? ` by ${d.deleted_by}` : ''}</p>
                <p className="mt-0.5">{d.delete_reason || 'No reason was given.'}</p>
              </div>
              <dl className="grid grid-cols-2 gap-x-4 gap-y-2">
                {([['Phone', d.phone], ['Email', d.email], ['Stage', d.stage?.replace('_', ' ')], ['Priority', d.priority], ['Category', d.category], ['Source', d.source], ['Owner', d.staff], ['Created', d.created_at ? fmt.date(d.created_at) : null], ['Sale value', d.sale_value ? `₹${d.sale_value}` : null]] as [string, string | null][]).map(([k, v]) => (
                  <div key={k}><dt className="text-xs text-gray-400">{k}</dt><dd className="text-gray-800">{v || '—'}</dd></div>
                ))}
              </dl>
              {d.notes && <div><p className="text-xs text-gray-400">Notes</p><p className="whitespace-pre-wrap text-gray-700">{d.notes}</p></div>}
              <div>
                <p className="mb-1 text-xs font-medium uppercase tracking-wide text-gray-400">History</p>
                <ul className="divide-y divide-gray-100 rounded-lg border border-gray-100">
                  {(d.events ?? []).length === 0 ? <li className="px-3 py-2 text-gray-400">Nothing logged.</li> : d.events.map((e: any) => (
                    <li key={e.id} className="flex justify-between gap-3 px-3 py-1.5">
                      <span className="text-gray-700">{String(e.event).replace(/^lead_/, '').replace(/_/g, ' ')}{e.payload?.reason ? ` — ${e.payload.reason}` : ''}{e.by ? <span className="text-gray-400"> · {e.by}</span> : null}</span>
                      <span className="whitespace-nowrap text-xs text-gray-400">{e.at ? fmt.date(e.at) : ''}</span>
                    </li>
                  ))}
                </ul>
              </div>
            </div>
          )
        })()}
      </Drawer>
    </div>
  )
}
