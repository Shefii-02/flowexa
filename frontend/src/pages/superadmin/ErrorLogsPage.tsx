// src/pages/superadmin/ErrorLogsPage.tsx
// Bug tracker across all three systems — Laravel's own report() hook, React
// frontend crashes (window.onerror / unhandledrejection / ErrorBoundary), and
// backend-node's own audit trail (proxied live, never stored here). Pick a
// source tab to see just that system's errors, and clear just that trail.
import { useEffect, useState, useCallback } from 'react'
import { useSearchParams } from 'react-router-dom'
import { superadminApi } from '@/api'
import { Badge, Button, ConfirmModal, EmptyState, Pagination, TableSkeleton, Modal, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import toast from 'react-hot-toast'
import { decodePid } from '@/lib/publicId'

const SOURCES = [
  { value: 'laravel',      label: 'Laravel',       icon: '🐘' },
  { value: 'frontend',     label: 'React Frontend', icon: '⚛️' },
  { value: 'backend_node', label: 'Backend (Node)', icon: '🟢' },
  { value: 'permission',   label: 'Permission denied', icon: '🔒' },   // every 403 staff hit: who, which call, what permission would open it, the fix
]

export default function ErrorLogsPage() {
  const [params, setParams] = useSearchParams()
  const source = params.get('source') || 'laravel'
  const companyId = String(decodePid(params.get('company_id')) ?? '')   // ?company_id=u1k9x (or an old plain number)
  const isNode = source === 'backend_node'
  const isPerm = source === 'permission'
  const inlineDetail = isNode || isPerm   // these rows already carry everything — no per-id detail call

  const setSource = (s: string) => setParams((prev) => {
    const next = new URLSearchParams(prev)
    next.set('source', s)
    next.delete('company_id')
    return next
  })

  const [companies, setCompanies] = useState<any[]>([])
  const [rows, setRows] = useState<any[]>([])
  const [total, setTotal] = useState(0)
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)

  const [exceptionFilter, setExceptionFilter] = useState('')
  const [search, setSearch] = useState('')
  const [client, setClient] = useState('')   // '' = everywhere · app = the phone app · portal = the website
  const [status, setStatus] = useState('')   // permission denials: pending | solved

  const [detailId, setDetailId] = useState<number | null>(null)
  const [detail, setDetail] = useState<any>(null)
  const [detailLoading, setDetailLoading] = useState(false)

  const [clearConfirm, setClearConfirm] = useState(false)
  const [clearing, setClearing] = useState(false)

  useEffect(() => {
    superadminApi.companies({ per_page: 200 }).then((r) => {
      const payload = r.data
      setCompanies(Array.isArray(payload) ? payload : payload?.data ?? [])
    }).catch(() => {})
  }, [])

  const load = useCallback(() => {
    setLoading(true)
    superadminApi.errorLogs({
      source,
      company_id: companyId || undefined,
      exception: !isNode && !isPerm && exceptionFilter ? exceptionFilter : undefined,
      search: !isNode && search ? search : undefined,
      client: !isNode && !isPerm && client ? client : undefined,
      status: isPerm && status ? status : undefined,
      page,
      per_page: 30,
    }).then((r) => {
      setRows(r.data.data ?? [])
      setTotal(r.data.total ?? 0)
    }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [source, isNode, isPerm, companyId, exceptionFilter, search, status, client, page])

  useEffect(() => { load() }, [load])
  useEffect(() => { setPage(1) }, [source])

  useEffect(() => {
    if (!detailId) { setDetail(null); return }
    if (inlineDetail) {
      // No per-id detail call for the proxied node trail or the permission denials — the row already has everything.
      setDetail(rows.find((r) => r.id === detailId) ?? null)
      return
    }
    setDetailLoading(true)
    superadminApi.showError(detailId)
      .then((r) => setDetail(r.data.error))
      .catch((e) => toast.error(getError(e)))
      .finally(() => setDetailLoading(false))
  }, [detailId, inlineDetail, rows])

  const handleClear = async () => {
    setClearing(true)
    try {
      const { data } = await superadminApi.clearErrorLogs(source)
      toast.success(data.message)
      setClearConfirm(false)
      load()
    } catch (e) {
      toast.error(getError(e))
    } finally {
      setClearing(false)
    }
  }

  const sourceMeta = SOURCES.find((s) => s.value === source)!

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 className="page-title">Error Logs</h1>
          <p className="page-sub">{total} {isPerm ? `permission denial${total === 1 ? '' : 's'}` : `${sourceMeta.label} exception${total === 1 ? '' : 's'}`}{!isNode ? ' — filter by company to see exactly what one company has hit.' : ' — live from the gateway, nothing is stored on this side.'}</p>
        </div>
        <Button variant="danger" onClick={() => setClearConfirm(true)}>🗑 Clear {sourceMeta.label} logs</Button>
      </div>

      {/* Source tabs */}
      <div className="subtab-bar">
        {SOURCES.map((s) => (
          <button key={s.value} onClick={() => setSource(s.value)} className={`subtab ${source === s.value ? 'subtab-active' : ''}`}>
            {s.icon} {s.label}
          </button>
        ))}
      </div>

      <div className="card">
        <div className="card-header gap-3 flex-wrap">
          {!isNode && (
            <>
              <select className="select max-w-[220px]" value={companyId} onChange={(e) => { setParams((prev) => { const next = new URLSearchParams(prev); if (e.target.value) next.set('company_id', e.target.value); else next.delete('company_id'); return next }); setPage(1) }}>
                <option value="">All companies</option>
                {companies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
              {!isPerm && <select className="select max-w-[170px]" value={client} onChange={(e) => { setClient(e.target.value); setPage(1) }} aria-label="Where it came from"><option value="">App + website</option><option value="app">📱 Phone app</option><option value="portal">🖥 Website</option></select>}
              {!isPerm && <input className="input max-w-xs" placeholder="Exception class..." value={exceptionFilter} onChange={(e) => { setExceptionFilter(e.target.value); setPage(1) }} />}
              {isPerm && <select className="select max-w-[160px]" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}><option value="">Pending + solved</option><option value="pending">Pending</option><option value="solved">Solved</option></select>}
              <input className="input max-w-xs" placeholder={isPerm ? 'Search person, call or permission…' : 'Search message...'} value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
            </>
          )}
        </div>

        {loading ? <TableSkeleton rows={10} cols={5} /> : rows.length === 0 ? (
          <EmptyState icon="✅" title="No errors" desc="Nothing has thrown recently for this filter." />
        ) : (
          <>
            <div className="table-wrapper">
              <table className="table">
                <thead>{isPerm
                  ? <tr><th>Last hit</th><th>Company</th><th>Who</th><th>Call refused</th><th>Needs</th><th>Hits</th><th>Status</th></tr>
                  : <tr><th>Time</th>{!isNode && <th>From</th>}{!isNode && <th>Company</th>}{!isNode && <th>Staff</th>}<th>{isNode ? 'Action' : 'Exception'}</th><th>Message</th><th>Where</th></tr>}</thead>
                <tbody>
                  {rows.map((r) => isPerm ? (
                    <tr key={r.id} className="cursor-pointer" onClick={() => setDetailId(r.id)}>
                      <td className="text-xs text-gray-500 whitespace-nowrap">{r.created_at ? fmt.datetime(r.created_at) : '—'}</td>
                      <td className="text-xs">{r.company?.name ?? '—'}</td>
                      <td className="text-xs">{r.user?.name ?? '—'}{r.actor_role ? <span className="block text-gray-400">{r.actor_role}</span> : null}</td>
                      <td className="text-xs font-mono max-w-xs truncate" title={r.path}><span className="text-gray-400">{r.method}</span> {r.path}</td>
                      <td className="text-xs max-w-[220px] truncate" title={r.required_permission ?? ''}>{r.required_permission ? <Badge variant="yellow">{r.required_permission}</Badge> : <span className="text-gray-300">—</span>}</td>
                      <td className="text-xs text-right">{r.hits}</td>
                      <td><Badge variant={r.status === 'solved' ? 'green' : 'red'}>{r.status}</Badge></td>
                    </tr>
                  ) : (
                    <tr key={r.id} className="cursor-pointer" onClick={() => setDetailId(r.id)}>
                      <td className="text-xs text-gray-500 whitespace-nowrap">{r.created_at ? fmt.datetime(r.created_at) : '—'}</td>
                      {!isNode && <td className="text-xs whitespace-nowrap">{r.client === 'app' ? <Badge variant="blue">📱 App</Badge> : r.client === 'portal' ? <Badge variant="gray">🖥 Web</Badge> : <span className="text-gray-300" title="A command, a queue job, or logged before this was recorded">—</span>}</td>}
                      {!isNode && <td className="text-xs">{r.company?.name ?? '—'}</td>}
                      {!isNode && <td className="text-xs">{r.user?.name ?? <span className="text-gray-300">—</span>}{r.actor_role ? <span className="block text-gray-400">{r.actor_role}</span> : null}</td>}
                      <td><Badge variant="red">{(r.exception_class ?? '—').split('\\').pop()}</Badge></td>
                      <td className="text-xs max-w-md truncate">{r.message}</td>
                      <td className="text-xs text-gray-400 font-mono">{r.file ? `${String(r.file).split('/').pop()}${r.line ? ':' + r.line : ''}` : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination page={page} lastPage={Math.ceil(total / 30)} total={total} perPage={30} onChange={setPage} />
          </>
        )}
      </div>

      <Modal open={!!detailId} onClose={() => setDetailId(null)} title="Error detail" size="lg">
        {detailLoading ? <div className="flex justify-center py-10"><Spinner /></div> : detail && (
          <div className="space-y-3 text-sm">
            <p><span className="text-gray-400">When:</span> {detail.created_at ? fmt.datetime(detail.created_at) : '—'}</p>
            {!isNode && (
              <p><span className="text-gray-400">Company:</span> {detail.company?.name ?? '—'} · <span className="text-gray-400">User:</span> {detail.user?.name ?? '—'} {detail.actor_role ? `(${detail.actor_role})` : ''}</p>
            )}
            {(detail.method || detail.url) && <p><span className="text-gray-400">Request:</span> {detail.method} {detail.url}</p>}
            {!isNode && !isPerm && (detail.client || detail.user_agent) && <p><span className="text-gray-400">From:</span> {detail.client === 'app' ? '📱 Phone app' : detail.client === 'portal' ? '🖥 Website' : '—'}{detail.user_agent ? <span className="block text-xs text-gray-400 break-all">{detail.user_agent}</span> : null}</p>}
            {isPerm && (
              <div className="space-y-1.5 rounded-lg border border-amber-200 bg-amber-50/60 p-3">
                <p><span className="text-gray-400">Needs:</span> {detail.required_permission ? detail.required_permission.split(',').map((p: string) => <Badge key={p} variant="yellow">{p.trim()}</Badge>) : '—'} <span className="text-xs text-gray-400">(any one opens it)</span></p>
                <p><span className="text-gray-400">Hit:</span> {detail.hits} time{detail.hits === 1 ? '' : 's'} · <span className="text-gray-400">Client:</span> {detail.client}{detail.error_code ? ` · ${detail.error_code}` : ''} · <span className="text-gray-400">Status:</span> {detail.status}{detail.solved_at ? ` (${fmt.datetime(detail.solved_at)})` : ''}</p>
                {detail.route_name && <p className="text-xs text-gray-500">Route: {detail.route_name}</p>}
                {detail.solution && <p><span className="text-gray-400">How to fix:</span> {detail.solution}</p>}
              </div>
            )}
            <p className="font-mono text-xs">{detail.exception_class}</p>
            <p className="text-red-600">{detail.message}</p>
            {detail.file && <p className="text-gray-400 text-xs">{detail.file}{detail.line ? `:${detail.line}` : ''}</p>}
            {detail.trace && (
              <div><p className="text-gray-400 mb-1">Trace</p><pre className="bg-gray-50 rounded-lg p-3 text-xs overflow-x-auto max-h-96 whitespace-pre-wrap">{detail.trace}</pre></div>
            )}
          </div>
        )}
      </Modal>

      <ConfirmModal
        open={clearConfirm}
        title={`Clear ${sourceMeta.label} logs?`}
        message={isNode
          ? 'Permanently deletes every row in the gateway\'s own audit/error trail. This cannot be undone.'
          : `Permanently deletes every stored ${sourceMeta.label} error log entry. This cannot be undone.`}
        confirmLabel="Clear logs"
        onConfirm={handleClear}
        onCancel={() => setClearConfirm(false)}
        loading={clearing}
      />
    </div>
  )
}
