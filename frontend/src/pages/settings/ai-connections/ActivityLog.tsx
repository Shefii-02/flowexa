import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { Badge, Button, Drawer, EmptyState, Pagination, Select, Spinner } from '@/components/ui'
import { getError, downloadBlob } from '@/utils'
import { staffApi } from '@/api'
import { mcpApi, type McpActivityDetail, type McpActivityFilters, type McpActivityRow, type McpToolModule } from '@/api/mcpApi'
import { KIND_LABEL, humanize, when } from './shared'

const EMPTY: McpActivityFilters = { user_id: '', client: '', module: '', tool: '', kind: '', ok: '', from: '', to: '' }
const clean = (f: McpActivityFilters): McpActivityFilters => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '')) as McpActivityFilters
const action = (r: McpActivityRow) => r.kind === 'tool_call' ? humanize(r.tool) : KIND_LABEL[r.kind] ?? humanize(r.kind)

/** 6. Activity log. Admins see everyone's rows and can export; others see only their own. Every string is shown as text. */
export default function ActivityLog({ isAdmin, modules, refresh }: { isAdmin: boolean; refresh: number; modules: McpToolModule[] }) {
  const [filters, setFilters] = useState<McpActivityFilters>(EMPTY)
  const [applied, setApplied] = useState<McpActivityFilters>(EMPTY)
  const [page, setPage] = useState(1)
  const [rows, setRows] = useState<McpActivityRow[] | null>(null)
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: 25, total: 0 })
  const [users, setUsers] = useState<{ id: number; name: string }[]>([])
  const [open, setOpen] = useState<McpActivityDetail | null>(null)
  const [opening, setOpening] = useState(false)
  const [exporting, setExporting] = useState(false)

  useEffect(() => {
    if (!isAdmin) return
    staffApi.list({ per_page: 500 }).then(r => setUsers((r.data.data ?? []).map((u: { id: number; name: string }) => ({ id: u.id, name: u.name })))).catch(() => setUsers([]))
  }, [isAdmin])

  const load = useCallback(() => {
    setRows(null)
    mcpApi.activity({ ...clean(applied), page, per_page: 25 })
      .then(r => { setRows(r.data.data); setMeta(r.data.meta) })
      .catch(e => { setRows([]); toast.error(getError(e)) })
  }, [applied, page, refresh])
  useEffect(load, [load])

  const set = (k: keyof McpActivityFilters) => (e: { target: { value: string } }) => setFilters(f => ({ ...f, [k]: e.target.value }))
  const search = () => { setPage(1); setApplied(filters) }
  const reset = () => { setFilters(EMPTY); setApplied(EMPTY); setPage(1) }

  const view = async (id: number) => {
    setOpening(true); setOpen(null)
    try { setOpen((await mcpApi.activityRow(id)).data) } catch (e) { toast.error(getError(e)) } finally { setOpening(false) }
  }
  const exportCsv = async () => {
    setExporting(true)
    try {
      const r = await mcpApi.exportActivity(clean(applied))
      downloadBlob(r.data, `ai-activity-${new Date().toISOString().slice(0, 10).replace(/-/g, '')}.csv`)
    } catch (e) { toast.error(getError(e)) } finally { setExporting(false) }
  }

  const title = isAdmin ? 'Activity log' : 'My activity'
  const tools = modules.flatMap(m => m.tools.map(t => t.name))
  const opts = (first: string, list: { value: string; label: string }[]) => [{ value: '', label: first }, ...list]

  return (
    <div className="card">
      <div className="card-header">
        <h3 className="card-title">{title}</h3>
        {isAdmin && <Button size="sm" variant="secondary" loading={exporting} onClick={exportCsv}>Export CSV</Button>}
      </div>
      <div className="card-body border-b border-gray-100">
        <div className="grid grid-cols-2 md:grid-cols-4 gap-2">
          {isAdmin && <Select aria-label="User" value={filters.user_id} onChange={set('user_id')} options={opts('All users', users.map(u => ({ value: String(u.id), label: u.name })))} />}
          <input className="input" aria-label="App" placeholder="App (e.g. Claude)" value={filters.client} onChange={set('client')} />
          <Select aria-label="Module" value={filters.module} onChange={set('module')} options={opts('All modules', modules.map(m => ({ value: m.module, label: m.module_label })))} />
          <Select aria-label="Tool" value={filters.tool} onChange={set('tool')} options={opts('All tools', tools.map(t => ({ value: t, label: humanize(t) })))} />
          <Select aria-label="Kind" value={filters.kind} onChange={set('kind')} options={opts('All kinds', [{ value: 'tool_call', label: 'Tool call' }, { value: 'connected', label: 'Connected' }, { value: 'revoked', label: 'Revoked' }, { value: 'settings_changed', label: 'Settings changed' }])} />
          <Select aria-label="Result" value={filters.ok} onChange={set('ok')} options={opts('Any result', [{ value: 'true', label: 'OK' }, { value: 'false', label: 'Failed' }])} />
          <input type="date" className="input" aria-label="From" value={filters.from} onChange={set('from')} />
          <input type="date" className="input" aria-label="To" value={filters.to} onChange={set('to')} />
        </div>
        <div className="flex gap-2 mt-2"><Button size="sm" onClick={search}>Apply filters</Button><Button size="sm" variant="ghost" onClick={reset}>Clear</Button></div>
      </div>
      {!rows ? <div className="flex justify-center py-10"><Spinner /></div>
        : rows.length === 0 ? <EmptyState icon="🧾" title="No activity found" desc="Nothing matches these filters yet." /> : (
          <div className="table-wrapper">
            <table className="table">
              <thead><tr><th>Time</th>{isAdmin && <th>User</th>}<th>App</th><th>Module</th><th>Action</th><th>Result</th><th>Duration</th></tr></thead>
              <tbody>
                {rows.map(r => (
                  <tr key={r.id} className="cursor-pointer hover:bg-gray-50" onClick={() => view(r.id)}>
                    <td className="text-xs text-gray-500 whitespace-nowrap">{when(r.created_at)}</td>
                    {isAdmin && <td>{r.user?.name ?? '—'}</td>}
                    <td>{r.client_name ?? '—'}</td>
                    <td>{r.module ? humanize(r.module) : '—'}</td>
                    <td>{action(r)}</td>
                    <td><span title={r.error ?? undefined}><Badge variant={r.ok ? 'green' : 'red'}>{r.ok ? 'OK' : 'Failed'}</Badge></span></td>
                    <td className="text-xs text-gray-500">{r.duration_ms != null ? `${r.duration_ms} ms` : '—'}</td>
                  </tr>))}
              </tbody>
            </table>
          </div>)}
      <Pagination page={meta.current_page} lastPage={meta.last_page} total={meta.total} perPage={meta.per_page} onChange={setPage} />

      <Drawer open={opening || !!open} onClose={() => { setOpen(null); setOpening(false) }} title="Activity details" size="lg">
        {!open ? <div className="flex justify-center py-10"><Spinner /></div> : (
          <div className="space-y-3 text-sm">
            <dl className="grid grid-cols-3 gap-y-2">
              {([
                ['Time', when(open.created_at)], ['User', open.user?.name ?? '—'], ['App', open.client_name ?? '—'],
                ['Module', open.module ? humanize(open.module) : '—'], ['Action', action(open)], ['Result', open.ok ? 'OK' : 'Failed'],
                ['Duration', open.duration_ms != null ? `${open.duration_ms} ms` : '—'], ['Summary', open.result_summary ?? '—'], ['Error', open.error ?? '—'],
              ] as [string, string][]).map(([k, v]) => (<div key={k} className="contents"><dt className="text-gray-500">{k}</dt><dd className="col-span-2 text-gray-900 break-words">{v}</dd></div>))}
            </dl>
            <div>
              <p className="text-gray-500 mb-1">Arguments</p>
              <pre className="rounded-lg bg-gray-50 border border-gray-200 p-3 text-xs overflow-auto max-h-96">{JSON.stringify(open.arguments ?? {}, null, 2)}</pre>
            </div>
          </div>)}
      </Drawer>
    </div>
  )
}
