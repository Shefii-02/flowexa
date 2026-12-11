import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { downloadBlob } from '@/utils'
import { inputCls, PageTitle } from '../hr/hrPeople'

type Row = { id: number; module: string; action: string; summary: string; ip: string | null; created_at: string; user: string | null }

/** The company audit trail: who changed what, when. Filter by person, module, date and text; export the same filter to Excel. */
export default function AuditLogPage() {
  const [rows, setRows] = useState<Row[] | null>(null)
  const [modules, setModules] = useState<string[]>([]); const [users, setUsers] = useState<{ id: number; name: string }[]>([])
  const [f, setF] = useState({ user_id: '', module: '', from: '', to: '', search: '' })
  const [page, setPage] = useState(1); const [last, setLast] = useState(1); const [total, setTotal] = useState(0)
  const params = useCallback(() => Object.fromEntries(Object.entries(f).filter(([, v]) => v)), [f])
  const load = useCallback(() => {
    api.get('/admin/audit-log', { params: { ...params(), page } }).then(r => { setRows(r.data.data); setModules(r.data.modules); setUsers(r.data.users); setLast(r.data.last_page); setTotal(r.data.total) })
      .catch(() => { setRows([]); toast.error('Could not load the audit log.') })
  }, [params, page])
  useEffect(() => { const t = setTimeout(load, f.search ? 300 : 0); return () => clearTimeout(t) }, [load, f.search])
  const exportXlsx = async () => { try { const r = await api.get('/admin/audit-log/export', { params: params(), responseType: 'blob' }); downloadBlob(new Blob([r.data]), `audit-log-${new Date().toISOString().slice(0, 10)}.xlsx`) } catch { toast.error('Export failed.') } }
  const set = (k: string, v: string) => { setPage(1); setF(p => ({ ...p, [k]: v })) }
  return (
    <div className="space-y-4">
      <PageTitle sub="Roles, staff, security, data and integration changes — who did what, and when.">Audit log</PageTitle>
      <div className="flex flex-wrap gap-2">
        <select className={inputCls} value={f.user_id} onChange={e => set('user_id', e.target.value)}><option value="">Anyone</option>{users.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}</select>
        <select className={inputCls} value={f.module} onChange={e => set('module', e.target.value)}><option value="">All modules</option>{modules.map(m => <option key={m} value={m}>{m}</option>)}</select>
        <input type="date" className={inputCls} value={f.from} onChange={e => set('from', e.target.value)} /><input type="date" className={inputCls} value={f.to} onChange={e => set('to', e.target.value)} />
        <input className={`${inputCls} w-56`} placeholder="Search…" value={f.search} onChange={e => set('search', e.target.value)} />
        <button onClick={exportXlsx} className="ml-auto text-sm px-3 py-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50">⬇ Export Excel</button>
      </div>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['When', 'Who', 'Module', 'What', 'IP'].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows === null && <tr><td colSpan={5} className="p-6 text-center text-gray-400">Loading…</td></tr>}
            {rows?.length === 0 && <tr><td colSpan={5} className="p-6 text-center text-gray-400">No events match.</td></tr>}
            {rows?.map(r => <tr key={r.id} className="border-b border-gray-50"><td className="px-3 py-1.5 text-xs text-gray-500 whitespace-nowrap">{new Date(r.created_at).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })}</td><td className="px-3 text-xs">{r.user ?? 'System'}</td>
              <td className="px-3"><span className="text-[11px] px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700">{r.module}</span></td><td className="px-3 text-gray-800">{r.summary}</td><td className="px-3 text-xs text-gray-400">{r.ip}</td></tr>)}</tbody></table>
      </div>
      <div className="flex items-center justify-between text-xs text-gray-500"><span>{total} events</span><span className="flex gap-2"><button disabled={page <= 1} onClick={() => setPage(p => p - 1)} className="px-2 py-1 border rounded disabled:opacity-30">‹ Prev</button><span>Page {page} of {last}</span><button disabled={page >= last} onClick={() => setPage(p => p + 1)} className="px-2 py-1 border rounded disabled:opacity-30">Next ›</button></span></div>
    </div>
  )
}
