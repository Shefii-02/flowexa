// WA Chat → Automations → Activity: what the AI agent and the automation rules did, as a table you can filter.
import { useCallback, useEffect, useState } from 'react'
import { Loader2 } from 'lucide-react'
import { toast } from 'react-hot-toast'
import api from '@/api/client'
import { getError } from '@/utils'

type Row = { id: number; rule_type: string; action_taken: string | null; contact_phone: string; session_id: string | null; status: string; error_message: string | null; trigger_data: Record<string, any> | null; created_at: string }
const TYPES: [string, string][] = [['', 'Everything'], ['ai_agent', 'AI agent'], ['welcome_message', 'Welcome message'], ['out_of_office', 'Out of office'], ['keyword_trigger', 'Keyword'], ['lead_qualifier', 'Lead qualifier']]
const label = (r: Row) => r.rule_type === 'ai_agent' ? (r.action_taken ?? 'ai').replace(/_/g, ' ') : r.rule_type.replace(/_/g, ' ')
const detail = (r: Row) => r.error_message || [r.trigger_data?.reason, r.trigger_data?.intent, r.trigger_data?.in_office_hours === false ? 'outside office hours' : r.trigger_data?.in_office_hours ? 'in office hours' : null, r.trigger_data?.text].filter(Boolean).join(' · ') || '—'
const cell = 'px-3 py-2 text-xs'

export default function ActivityTab() {
  const [type, setType] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [res, setRes] = useState<{ data: Row[]; last_page: number; total: number } | null>(null)
  const [loading, setLoading] = useState(true)

  const load = useCallback(() => {
    setLoading(true)
    api.get('/wa-agent/automations/logs', { params: { page, rule_type: type || undefined, status: status || undefined } })
      .then(r => setRes(r.data)).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [page, type, status])
  useEffect(() => { load() }, [load])

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-2 items-center">
        <select className="px-2 py-1.5 text-xs border border-gray-200 rounded-md" value={type} onChange={e => { setType(e.target.value); setPage(1) }}>{TYPES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
        <select className="px-2 py-1.5 text-xs border border-gray-200 rounded-md" value={status} onChange={e => { setStatus(e.target.value); setPage(1) }}><option value="">Any result</option><option value="success">Success</option><option value="failed">Failed</option></select>
        <button onClick={load} className="text-xs text-brand-600 hover:underline">Refresh</button>
        {res && <span className="ml-auto text-xs text-gray-400">{res.total} events</span>}
      </div>
      <div className="overflow-x-auto border border-gray-200 rounded-xl bg-white">
        <table className="min-w-[760px] w-full text-left">
          <thead className="bg-gray-50 text-[11px] uppercase text-gray-500"><tr>{['When', 'What happened', 'Contact', 'Session', 'Result', 'Details'].map(h => <th key={h} className="px-3 py-2 font-medium">{h}</th>)}</tr></thead>
          <tbody className="divide-y divide-gray-100">
            {loading && !res ? <tr><td colSpan={6} className="py-10 text-center"><Loader2 size={18} className="animate-spin inline text-gray-400" /></td></tr>
              : res?.data.length ? res.data.map(r => (
                <tr key={r.id}>
                  <td className={`${cell} text-gray-500 whitespace-nowrap`}>{new Date(r.created_at).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })}</td>
                  <td className={`${cell} font-medium text-gray-800 capitalize`}>{label(r)}</td>
                  <td className={`${cell} font-mono text-gray-600`}>{r.contact_phone}</td>
                  <td className={`${cell} text-gray-500`}>{r.session_id ?? '—'}</td>
                  <td className={cell}><span className={`px-2 py-0.5 rounded-full ${r.status === 'success' ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-600'}`}>{r.status}</span></td>
                  <td className={`${cell} text-gray-500 max-w-[260px] truncate`} title={detail(r)}>{detail(r)}</td>
                </tr>))
              : <tr><td colSpan={6} className="py-10 text-center text-xs text-gray-400">Nothing yet.</td></tr>}
          </tbody>
        </table>
      </div>
      {res && res.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-xs">
          <button disabled={page <= 1} onClick={() => setPage(p => p - 1)} className="px-3 py-1 border rounded disabled:opacity-40">Prev</button>
          <span className="text-gray-500">{page} / {res.last_page}</span>
          <button disabled={page >= res.last_page} onClick={() => setPage(p => p + 1)} className="px-3 py-1 border rounded disabled:opacity-40">Next</button>
        </div>
      )}
    </div>
  )
}
