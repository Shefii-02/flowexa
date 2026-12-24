import { useEffect, useMemo, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { usePermission } from '@/store'

// the lead sources an ignored number can be limited to (keys = LeadSourceGate::SOURCES)
const SOURCE_CHIPS: [string, string][] = [['wa_chat', 'WA Chat'], ['whatsapp_cloud', 'WA Cloud'], ['instagram', 'Instagram'], ['website', 'Website chat'], ['meta_ads', 'Meta Ads'], ['flow', 'Flow Builder'], ['api', 'Lead API']]
type Ign = { id: number; number: string; label: string | null; sources: string[]; added_by: string | null; added_at: string | null }
const toggle = (list: string[], k: string) => (list.includes(k) ? list.filter((x) => x !== k) : [...list, k])

/** Numbers that are never captured as a lead (a staff member's own one-to-one chats …), optionally only on chosen sources. */
export default function LeadIgnoredNumbersPage() {
  const canManage = usePermission('leads.manage')
  const [rows, setRows] = useState<Ign[] | null>(null)
  const [bulk, setBulk] = useState('')
  const [pickSrc, setPickSrc] = useState<string[]>([])   // none ticked = ignore on every source
  const [q, setQ] = useState('')
  const [saving, setSaving] = useState(false)

  const load = () => api.get('/leads/ignored-numbers').then((r) => setRows(r.data.data ?? [])).catch(() => setRows([]))
  useEffect(() => { void load() }, [])

  // one number per line, or paste many: "919876543210, Ravi (sales)" — the name is optional
  const add = async () => {
    const numbers = bulk.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const [n, ...rest] = l.split(/[,\t;]/); return { number: n.trim(), label: rest.join(' ').trim() || undefined } })
    if (!numbers.length) return toast.error('Enter at least one number.')
    setSaving(true)
    try { const r = await api.post('/leads/ignored-numbers', { numbers, sources: pickSrc }); toast.success(r.data.message); setBulk(''); void load() }
    catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  const setSources = async (r: Ign, sources: string[]) => {
    setRows((l) => (l ?? []).map((x) => (x.id === r.id ? { ...x, sources } : x)))
    try { await api.put(`/leads/ignored-numbers/${r.id}`, { sources }) } catch (e) { toast.error(getError(e)); void load() }
  }
  const remove = async (r: Ign) => { try { await api.delete(`/leads/ignored-numbers/${r.id}`); void load() } catch (e) { toast.error(getError(e)) } }

  const shown = useMemo(() => {
    const t = q.trim().toLowerCase(); const digits = t.replace(/\D/g, '')
    return (rows ?? []).filter((r) => !t || (r.label ?? '').toLowerCase().includes(t) || (digits && r.number.includes(digits)))
  }, [rows, q])

  return (
    <div className="space-y-5 max-w-4xl">
      <div>
        <h1 className="page-title">Ignored numbers</h1>
        <p className="page-sub">Chats from these numbers — for example a staff member’s own one-to-one messages — are never captured as a lead. Leads that already exist are left as they are.</p>
      </div>

      {canManage && (
        <div className="card p-4 space-y-3">
          <p className="text-sm font-semibold text-gray-800">Add numbers</p>
          <textarea className="input w-full font-mono text-sm" rows={3} value={bulk} onChange={(e) => setBulk(e.target.value)}
            placeholder={'One per line — number, then an optional name:\n919876543210, Ravi (sales)\n98765 43210'} />
          <div>
            <p className="text-xs text-gray-500 mb-1">Ignore on which sources? <span className="text-gray-400">(none ticked = all sources)</span></p>
            <div className="flex flex-wrap gap-1.5">
              {SOURCE_CHIPS.map(([k, l]) => (
                <button key={k} type="button" onClick={() => setPickSrc(toggle(pickSrc, k))}
                  className={`rounded-full border px-2.5 py-1 text-xs ${pickSrc.includes(k) ? 'border-brand-600 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>{l}</button>
              ))}
            </div>
          </div>
          <div className="flex items-center gap-3">
            <button type="button" className="btn-primary" disabled={saving} onClick={() => void add()}>Add numbers</button>
            <span className="text-xs text-gray-400">9876543210, +91 98765 43210 and 919876543210 are the same number.</span>
          </div>
        </div>
      )}

      <div className="card overflow-hidden">
        <div className="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100">
          <p className="text-sm font-semibold text-gray-800">Ignored numbers {rows && <span className="font-normal text-gray-400">({rows.length})</span>}</p>
          <input className="input w-56" placeholder="Search number or name" value={q} onChange={(e) => setQ(e.target.value)} />
        </div>
        {rows === null ? <div className="p-6"><Spinner /></div> : shown.length === 0 ? (
          <p className="px-4 py-6 text-sm text-gray-400">{rows.length ? 'No match.' : 'No ignored numbers yet.'}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-gray-50 text-left text-xs text-gray-500">
                <tr><th className="px-4 py-2 font-medium">Number</th><th className="px-4 py-2 font-medium">Name</th><th className="px-4 py-2 font-medium">Ignored on</th><th className="px-4 py-2 font-medium">Added</th><th className="px-4 py-2" /></tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {shown.map((r) => (
                  <tr key={r.id} className="align-top">
                    <td className="px-4 py-2.5 font-mono text-gray-800 whitespace-nowrap">+{r.number}</td>
                    <td className="px-4 py-2.5 text-gray-600">{r.label || <span className="text-gray-300">—</span>}</td>
                    <td className="px-4 py-2.5">
                      <div className="flex flex-wrap items-center gap-1">
                        {!r.sources.length && <span className="text-[11px] text-gray-400 mr-1">All sources —</span>}
                        {SOURCE_CHIPS.map(([k, l]) => (
                          <button key={k} type="button" disabled={!canManage} onClick={() => void setSources(r, toggle(r.sources, k))}
                            className={`rounded-full border px-2 py-0.5 text-[11px] ${r.sources.includes(k) ? 'border-brand-600 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-400'} ${canManage ? 'hover:bg-gray-50' : ''}`}>{l}</button>
                        ))}
                      </div>
                    </td>
                    <td className="px-4 py-2.5 text-xs text-gray-400 whitespace-nowrap">{r.added_by ?? ''}{r.added_at ? <><br />{new Date(r.added_at).toLocaleDateString()}</> : null}</td>
                    <td className="px-4 py-2.5 text-right">{canManage && <button type="button" className="text-xs text-red-500 hover:underline" onClick={() => void remove(r)}>Remove</button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  )
}
