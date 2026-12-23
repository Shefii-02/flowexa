// Settings → Access denied. For the company owner / admin: every time a staff member was refused (403) — who, which URL, what permission
// would open it, how to fix it, when, and whether it is solved. Rows can be marked solved / pending and deleted in bulk.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { permissionDenialApi } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { getError } from '@/utils'

type Row = {
  id: number; user: string; email: string | null; role: string | null; method: string; url: string; client: string
  message: string; required_permission: string | null; solution: string; hits: number
  status: 'pending' | 'solved'; at: string; solved_at: string | null
}

const when = (iso: string) => new Date(iso).toLocaleString(undefined, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })

export default function AccessDeniedTab() {
  const [rows, setRows] = useState<Row[] | null>(null)
  const [pending, setPending] = useState(0)
  const [total, setTotal] = useState(0)
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [status, setStatus] = useState<'' | 'pending' | 'solved'>('')
  const [search, setSearch] = useState('')
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    permissionDenialApi.list({ page, status: status || undefined, search: search || undefined })
      .then((r) => { setRows(r.data.data); setPending(r.data.pending); setTotal(r.data.meta.total); setLastPage(r.data.meta.last_page) })
      .catch((e) => toast.error(getError(e)))
  }, [page, status, search])
  useEffect(() => { const t = setTimeout(load, search ? 300 : 0); return () => clearTimeout(t) }, [load, search])

  const allOn = !!rows?.length && rows.every((r) => picked.has(r.id))
  const toggle = (id: number) => setPicked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n })
  const toggleAll = () => setPicked(allOn ? new Set() : new Set((rows ?? []).map((r) => r.id)))

  const run = async (fn: () => Promise<any>) => {
    setBusy(true)
    try { const r = await fn(); toast.success(r.data.message); setPicked(new Set()); load() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const ids = [...picked]
  const del = (list: number[]) => { if (list.length && confirm(`Delete ${list.length} record(s)? This cannot be undone.`)) run(() => permissionDenialApi.remove(list)) }

  return (
    <div className="space-y-4">
      <div>
        <h2 className="text-lg font-semibold">Access denied</h2>
        <p className="text-sm text-gray-500">Where your staff were blocked. Open Settings → Permissions to give a role the permission shown, then mark the row solved.</p>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <select className="input w-auto" value={status} onChange={(e) => { setStatus(e.target.value as any); setPage(1) }}>
          <option value="">All ({total})</option><option value="pending">Pending ({pending})</option><option value="solved">Solved</option>
        </select>
        <input className="input w-64" placeholder="Search staff, URL or permission" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        <div className="ml-auto flex flex-wrap gap-2">
          {picked.size > 0 && <>
            <Button size="sm" variant="secondary" disabled={busy} onClick={() => run(() => permissionDenialApi.setStatus(ids, 'solved'))}>Mark solved ({picked.size})</Button>
            <Button size="sm" variant="secondary" disabled={busy} onClick={() => run(() => permissionDenialApi.setStatus(ids, 'pending'))}>Mark pending</Button>
            <Button size="sm" variant="danger" disabled={busy} onClick={() => del(ids)}>Delete ({picked.size})</Button>
          </>}
          <Button size="sm" variant="secondary" disabled={busy} onClick={() => confirm('Delete every solved record?') && run(() => permissionDenialApi.removeSolved())}>Clear all solved</Button>
        </div>
      </div>

      {rows === null ? <Spinner /> : rows.length === 0 ? (
        <div className="rounded-xl border border-dashed p-10 text-center text-sm text-gray-500">No access-denied errors. 🎉</div>
      ) : (
        <div className="overflow-x-auto rounded-xl border">
          <table className="w-full text-sm">
            <thead className="bg-gray-50 text-left text-xs uppercase text-gray-500">
              <tr>
                <th className="p-3"><input type="checkbox" checked={allOn} onChange={toggleAll} /></th>
                <th className="p-3">Staff</th><th className="p-3">URL</th><th className="p-3">Issue</th>
                <th className="p-3">Needed permission</th><th className="p-3">Solution</th><th className="p-3">Date &amp; time</th>
                <th className="p-3">Status</th><th className="p-3">Action</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id} className="border-t align-top">
                  <td className="p-3"><input type="checkbox" checked={picked.has(r.id)} onChange={() => toggle(r.id)} /></td>
                  <td className="p-3"><div className="font-medium">{r.user}</div><div className="text-xs text-gray-500">{r.role ?? '—'} · {r.client}</div></td>
                  <td className="p-3 max-w-[260px]"><code className="break-all text-xs"><b>{r.method}</b> {r.url}</code></td>
                  <td className="p-3 max-w-[220px]">{r.message}{r.hits > 1 && <span className="ml-1 text-xs text-gray-500">×{r.hits}</span>}</td>
                  <td className="p-3 max-w-[200px]">{r.required_permission ? <code className="break-words text-xs">{r.required_permission}</code> : '—'}</td>
                  <td className="p-3 max-w-[300px] text-gray-600">{r.solution}</td>
                  <td className="p-3 whitespace-nowrap">{when(r.at)}</td>
                  <td className="p-3">
                    <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${r.status === 'solved' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-700'}`}>
                      {r.status === 'solved' ? 'Solved' : 'Pending'}
                    </span>
                  </td>
                  <td className="p-3 whitespace-nowrap space-x-2">
                    <button className="text-brand-600 hover:underline" disabled={busy}
                      onClick={() => run(() => permissionDenialApi.setStatus([r.id], r.status === 'solved' ? 'pending' : 'solved'))}>
                      {r.status === 'solved' ? 'Reopen' : 'Mark solved'}
                    </button>
                    <button className="text-red-600 hover:underline" disabled={busy} onClick={() => del([r.id])}>Delete</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {lastPage > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Prev</Button>
          <span>{page} / {lastPage}</span>
          <Button size="sm" variant="secondary" disabled={page >= lastPage} onClick={() => setPage(page + 1)}>Next</Button>
        </div>
      )}
    </div>
  )
}
