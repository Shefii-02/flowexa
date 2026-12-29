import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadHandoverApi, leadSwitchApi, type TransferRow } from '@/api'
import { usePermission } from '@/store'
import { EmptyState, Spinner } from '@/components/ui'
import DateRangePicker from '@/components/ui/DateRangePicker'
import { getError } from '@/utils'
import { TRANSFER_SECTIONS } from './components/transferSections'

const shortDate = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
const money = (v: number | string | null) => v == null || v === '' ? '—' : `₹${Number(v).toLocaleString('en-IN')}`
const ADMISSION: Record<string, { label: string; cls: string }> = {
  pending: { label: '⏳ Confirmation pending', cls: 'bg-amber-100 text-amber-700' },
  approved: { label: '✓ Approved', cls: 'bg-green-100 text-green-700' },
  rejected: { label: '✕ Rejected', cls: 'bg-red-100 text-red-700' },
}

/**
 * Review & Approvals → Transferred & Converted: leads that changed hands AND ended up Enrolled. They cannot be sent back to the original owner (the admission
 * belongs to whoever converted it), so they get their own list: who had the lead first, who has it now, who closed it, the sale and where its approval stands.
 */
export default function TransferredConvertedPage() {
  const canVerify = usePermission('leads.verify')
  const [rows, setRows] = useState<TransferRow[]>([])
  const [loading, setLoading] = useState(true)
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [q, setQ] = useState('')
  const [user, setUser] = useState('')
  const [kind, setKind] = useState('')
  const [adm, setAdm] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')

  useEffect(() => { leadSwitchApi.staffOptions(true).then((r) => setStaff(r.data.data ?? [])).catch(() => {}) }, [])
  const load = useCallback(() => {
    setLoading(true)
    leadHandoverApi.list({ lead_stage: 'enrolled', q: q.trim() || undefined, user: user ? +user : undefined, date_from: from || undefined, date_to: to || undefined })
      .then((r) => setRows(r.data.data)).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [q, user, from, to])
  useEffect(() => { load() }, [load])

  // one line per lead: its newest move, with every kind of move it went through
  const leads = useMemo(() => {
    const by = new Map<number, { latest: TransferRow; kinds: Set<string> }>()
    for (const r of rows) {
      const k = TRANSFER_SECTIONS.find((s) => s.match(r))?.key ?? ''
      const cur = by.get(r.lead_id)
      if (!cur) by.set(r.lead_id, { latest: r, kinds: new Set(k ? [k] : []) }); else if (k) cur.kinds.add(k)
    }
    return [...by.values()].filter((x) => (!kind || x.kinds.has(kind)) && (!adm || x.latest.admission_status === adm))
  }, [rows, kind, adm])
  const counts = { pending: 0, approved: 0, rejected: 0 } as Record<string, number>
  leads.forEach((x) => { if (x.latest.admission_status) counts[x.latest.admission_status]++ })

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Transferred &amp; converted leads</h1>
          <p className="text-sm text-gray-500">Leads that were moved between staff and then enrolled. They stay with whoever converted them — review who had the lead first, who closed it and whether the admission is approved.</p></div>
        {canVerify && <Link to="/crm/leads/verification" className="text-sm text-brand-600 hover:underline">Approve admissions → Verify Leads</Link>}
      </div>

      <div className="grid grid-cols-3 gap-3">
        {(['pending', 'approved', 'rejected'] as const).map((k) => (
          <button key={k} type="button" onClick={() => setAdm(adm === k ? '' : k)} className={`card p-3 text-center ${adm === k ? 'ring-2 ring-brand-500' : ''}`}>
            <div className="text-2xl font-semibold text-gray-900">{counts[k]}</div><div className="text-xs text-gray-500">{ADMISSION[k].label}</div>
          </button>))}
      </div>

      <div className="card p-3 grid grid-cols-2 md:grid-cols-5 gap-3 items-end">
        <label className="block text-xs text-gray-500 col-span-2 md:col-span-1">Search lead<input className="input mt-1 w-full" placeholder="Name / mobile…" value={q} onChange={(e) => setQ(e.target.value)} /></label>
        <label className="block text-xs text-gray-500">Staff involved<select className="input mt-1 w-full" value={user} onChange={(e) => setUser(e.target.value)}><option value="">Anyone</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
        <label className="block text-xs text-gray-500">Kind of move<select className="input mt-1 w-full" value={kind} onChange={(e) => setKind(e.target.value)}><option value="">All kinds</option>{TRANSFER_SECTIONS.map((s) => <option key={s.key} value={s.key}>{s.title}</option>)}</select></label>
        <div><DateRangePicker label="Moved between" from={from} to={to} onChange={(f, t) => { setFrom(f); setTo(t) }} /></div>
        <button className="text-sm text-gray-500 hover:text-gray-800 text-left pb-2" onClick={() => { setQ(''); setUser(''); setKind(''); setAdm(''); setFrom(''); setTo('') }}>Clear filters</button>
      </div>

      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : leads.length === 0 ? <EmptyState icon="🎓" title="No transferred leads have been converted" /> : (
        <div className="card overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-gray-50 text-left text-xs text-gray-500"><tr><th className="p-3">Lead</th><th className="p-3">Kind of move</th><th className="p-3">Original owner</th><th className="p-3">Current owner</th><th className="p-3">Closed by</th><th className="p-3">Enrolled</th><th className="p-3 text-right">Deal value</th><th className="p-3">Admission</th></tr></thead>
            <tbody className="divide-y divide-gray-100">
              {leads.map(({ latest: r, kinds }) => (
                <tr key={r.lead_id}>
                  <td className="p-3"><div className="font-medium text-gray-900">{r.can_open ? <Link to={`/crm/leads/${r.lead_id}`} className="hover:underline">{r.lead_name}</Link> : r.lead_name}</div><div className="text-xs text-gray-400">{r.lead_phone ?? '—'}</div></td>
                  <td className="p-3"><div className="flex flex-wrap gap-1">{[...kinds].map((k) => { const s = TRANSFER_SECTIONS.find((x) => x.key === k)!; return <Link key={k} to={s.path} className="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700 hover:bg-gray-200">{s.icon} {s.title}</Link> })}</div><div className="mt-0.5 text-[11px] text-gray-400">last move {shortDate(r.starts_at ?? r.created_at)}</div></td>
                  <td className="p-3 text-gray-700">{r.original_owner?.name ?? '—'}</td>
                  <td className="p-3 font-medium text-gray-900">{r.current_owner?.name ?? '—'}</td>
                  <td className="p-3 text-gray-700">{r.closer ?? <span className="text-gray-300">—</span>}</td>
                  <td className="p-3 text-xs text-gray-500">{shortDate(r.enrolled_at)}</td>
                  <td className="p-3 text-right text-gray-700">{money(r.sale_value)}</td>
                  <td className="p-3">{r.admission_status ? <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${ADMISSION[r.admission_status].cls}`}>{ADMISSION[r.admission_status].label}</span> : '—'}</td>
                </tr>))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}
