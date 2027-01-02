import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadHandoverApi, leadSplitApi, leadSwitchApi, type ConvertedRow, type SplitRow } from '@/api'
import { usePermission } from '@/store'
import { Button, Drawer, EmptyState, Spinner } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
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
  const [rows, setRows] = useState<ConvertedRow[]>([])
  const [canSplit, setCanSplit] = useState(false)
  const [editing, setEditing] = useState<ConvertedRow | null>(null)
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
    leadHandoverApi.convertedSplits({ q: q.trim() || undefined, user: user ? +user : undefined, date_from: from || undefined, date_to: to || undefined })
      .then((r) => { setRows(r.data.data); setCanSplit(r.data.can_split) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [q, user, from, to])
  useEffect(() => { load() }, [load])

  // one row per lead already; the kind filter looks at every move the lead went through
  const leads = useMemo(() => rows.map((x) => ({ ...x, kinds: new Set(x.moves.map((m) => TRANSFER_SECTIONS.find((sec) => sec.match({ source: m.source, type: m.type } as never))?.key ?? '').filter(Boolean)) }))
    .filter((x) => (!kind || x.kinds.has(kind)) && (!adm || x.latest.admission_status === adm)), [rows, kind, adm])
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
            <thead className="bg-gray-50 text-left text-xs text-gray-500"><tr><th className="p-3">Lead</th><th className="p-3">Kind of move</th><th className="p-3">Original owner</th><th className="p-3">Current owner</th><th className="p-3">Staff handled</th><th className="p-3">Closed by</th><th className="p-3">Enrolled</th><th className="p-3 text-right">Deal value</th><th className="p-3">Split</th><th className="p-3">Admission</th></tr></thead>
            <tbody className="divide-y divide-gray-100">
              {leads.map((x) => { const { latest: r, kinds } = x; return (
                <tr key={r.lead_id}>
                  <td className="p-3"><div className="font-medium text-gray-900">{r.can_open ? <Link to={`/crm/leads/${r.lead_id}`} className="hover:underline">{r.lead_name}</Link> : r.lead_name}</div><div className="text-xs text-gray-400">{r.lead_phone ?? '—'}</div></td>
                  <td className="p-3"><div className="flex flex-wrap gap-1">{[...kinds].map((k) => { const s = TRANSFER_SECTIONS.find((x) => x.key === k)!; return <Link key={k} to={s.path} className="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700 hover:bg-gray-200">{s.icon} {s.title}</Link> })}</div><div className="mt-0.5 text-[11px] text-gray-400">last move {shortDate(r.starts_at ?? r.created_at)}</div></td>
                  <td className="p-3 text-gray-700">{r.original_owner?.name ?? '—'}</td>
                  <td className="p-3 font-medium text-gray-900">{r.current_owner?.name ?? '—'}</td>
                  <td className="p-3"><span className="rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-semibold text-indigo-700" title={x.handled.map((h) => `${h.name}${h.roles.length ? ' (' + h.roles.map((ro) => ro.replace('_', ' ')).join(', ') + ')' : ''}`).join('\n')}>{x.handled_count} staff</span>
                    <div className="mt-0.5 max-w-[180px] text-[11px] leading-tight text-gray-500">{x.handled.map((h) => h.name).join(' → ')}</div></td>
                  <td className="p-3 text-gray-700">{r.closer ?? <span className="text-gray-300">—</span>}</td>
                  <td className="p-3 text-xs text-gray-500">{shortDate(r.enrolled_at)}</td>
                  <td className="p-3 text-right text-gray-700">{money(r.sale_value)}</td>
                  <td className="p-3 text-xs">
                    <span className={`rounded-full px-2 py-0.5 font-medium ${x.split.status === 'approved' ? 'bg-green-100 text-green-700' : x.split.status === 'pending' ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-600'}`}>{x.split.status === 'approved' ? `Split approved v${x.split.version}` : x.split.status === 'pending' ? 'Waiting' : 'Not split'}</span>
                    {canSplit && <button className="mt-1 block text-brand-600 hover:underline" onClick={() => setEditing(x)}>{x.split.status === 'approved' ? 'Edit split' : 'Set split & approve'}</button>}
                  </td>
                  <td className="p-3">{r.admission_status ? <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${ADMISSION[r.admission_status].cls}`}>{ADMISSION[r.admission_status].label}</span> : '—'}</td>
                </tr>) })}
            </tbody>
          </table>
        </div>
      )}
      <SplitDrawer row={editing} onClose={() => setEditing(null)} onDone={() => { setEditing(null); load() }} />
    </div>
  )
}


const ROLE_LABEL: Record<string, string> = { owner: 'Original owner', follow_up: 'Follow-up', closer: 'Closer', receiver: 'Payment receiver' }

/** Set each person's share of target credit, incentive points and commission for one enrolled lead, then approve it. Posted credits are reversed and re-posted. */
function SplitDrawer({ row, onClose, onDone }: { row: ConvertedRow | null; onClose: () => void; onDone: () => void }) {
  const [rows, setRows] = useState<SplitRow[]>([])
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const open = !!row
  useEffect(() => {
    if (!row) return
    const have = new Set(row.split.rows.map((r) => r.user_id))
    // everyone who handled the lead is on the sheet; the ones with no share yet start at 0
    setRows([...row.split.rows.map((r) => ({ ...r })), ...row.handled.filter((h) => !have.has(h.id)).map((h) => ({ user_id: h.id, name: h.name, role: h.roles[0] ?? 'follow_up', target: 0, points: 0, commission: 0 }))])
    setNote('')
  }, [row])
  const sale = Number(row?.sale_value ?? 0)
  const sum = (k: 'target' | 'points' | 'commission') => Math.round(rows.reduce((a, r) => a + (Number(r[k]) || 0), 0) * 1000) / 1000
  const was = (uid: number) => row?.split.rows.filter((r) => r.user_id === uid).reduce((a, r) => a + sale * r.target / 100, 0) ?? 0
  const ok = rows.length > 0 && (['target', 'points', 'commission'] as const).every((k) => Math.abs(sum(k) - 100) < 0.0005)
  const set = (i: number, k: 'target' | 'points' | 'commission', v: string) => setRows((rs) => rs.map((r, j) => (j === i ? { ...r, [k]: v === '' ? 0 : Number(v) } : r)))
  const setAmt = (i: number, v: string | number | null) => setRows((rs) => rs.map((r, j) => (j === i ? { ...r, commission_amount: v === null || v === '' ? (v === '' ? 0 : null) : Number(v) } : r)))
  const evenly = () => setRows((rs) => { const live = rs.filter((r) => r.target > 0 || r.points > 0 || r.commission > 0); const use = live.length ? live : rs; const each = Math.floor(100000 / use.length) / 1000; return rs.map((r) => use.includes(r) ? { ...r, target: each, points: each, commission: each } : { ...r, target: 0, points: 0, commission: 0 }) })

  const save = async () => {
    if (!row || !ok) return
    if (!(await confirmDialog(`Approve this split for ${row.latest.lead_name}?\n\nCredits already given are reversed and posted again, so each person's target credit becomes their share of ₹${sale.toLocaleString('en-IN')}.`))) return
    setBusy(true)
    try { await leadSplitApi.apply(row.lead_id, rows.filter((r) => r.target > 0 || r.points > 0 || r.commission > 0), note.trim() || undefined); toast.success('Split approved — targets updated.'); onDone() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  return (
    <Drawer open={open} onClose={onClose} title={row ? `Split — ${row.latest.lead_name}` : 'Split'} size="xl">
      {row && (
        <div className="space-y-4 text-sm">
          <p className="text-gray-500">{row.handled_count} staff handled this lead. Decide each person's share; every column must add up to 100%. Target credit is each person's share of the deal value <b>₹{sale.toLocaleString('en-IN')}</b>.</p>
          <div className="overflow-x-auto rounded-lg border border-gray-100">
            <table className="w-full text-xs">
              <thead className="bg-gray-50 text-left text-gray-500"><tr><th className="p-2">Staff</th><th className="p-2">Role</th><th className="p-2 text-right">Target %</th><th className="p-2 text-right">Target credit ₹</th><th className="p-2 text-right">Points %</th><th className="p-2 text-right">Commission %</th><th className="p-2 text-right">Commission ₹</th></tr></thead>
              <tbody className="divide-y divide-gray-50">
                {rows.map((r, i) => {
                  const credit = sale * (Number(r.target) || 0) / 100; const diff = credit - was(r.user_id)
                  return (
                    <tr key={`${r.user_id}-${r.role}-${i}`}>
                      <td className="p-2 font-medium text-gray-800">{r.name ?? `#${r.user_id}`}</td>
                      <td className="p-2 text-gray-600">{ROLE_LABEL[r.role] ?? r.role}</td>
                      <td className="p-2 text-right"><input type="number" min={0} max={100} step="0.01" className="input !py-1 w-20 text-right" value={r.target} onChange={(e) => set(i, 'target', e.target.value)} /></td>
                      <td className="p-2 text-right">₹{credit.toLocaleString('en-IN', { maximumFractionDigits: 0 })}{Math.abs(diff) > 0.5 && <span className={`ml-1 text-[10px] ${diff < 0 ? 'text-red-600' : 'text-green-600'}`}>{diff < 0 ? '▼' : '▲'} {Math.abs(diff).toLocaleString('en-IN', { maximumFractionDigits: 0 })}</span>}</td>
                      <td className="p-2 text-right"><input type="number" min={0} max={100} step="0.01" className="input !py-1 w-20 text-right" value={r.points} onChange={(e) => set(i, 'points', e.target.value)} /></td>
                      <td className="p-2 text-right"><input type="number" min={0} max={100} step="0.01" className="input !py-1 w-20 text-right" value={r.commission} onChange={(e) => set(i, 'commission', e.target.value)} /></td>
                      <td className="p-2 text-right">
                        {r.commission_amount != null
                          ? <div className="flex items-center justify-end gap-1"><input type="number" min={0} step="0.01" className="input !py-1 w-24 text-right" value={r.commission_amount} onChange={(e) => setAmt(i, e.target.value)} /><button type="button" className="text-[10px] text-brand-600 hover:underline" onClick={() => setAmt(i, null)}>Use plan</button></div>
                          : <div><span className="font-medium text-gray-800">{r.plan_commission != null ? money(r.plan_commission) : '—'}</span><span className="ml-1 text-[10px] text-gray-400">{r.plan_commission != null ? 'plan' : 'plan off'}</span><button type="button" className="block w-full text-right text-[10px] text-brand-600 hover:underline" onClick={() => setAmt(i, r.plan_commission ?? 0)}>Enter manually</button></div>}
                      </td>
                    </tr>)
                })}
              </tbody>
              <tfoot className="bg-gray-50 font-semibold text-gray-700"><tr><td className="p-2" colSpan={2}>Total</td>
                {(['target', 'points', 'commission'] as const).map((k, n) => <td key={k} colSpan={k === 'target' ? 2 : 1} className={`p-2 text-right ${Math.abs(sum(k) - 100) < 0.0005 ? 'text-green-700' : 'text-red-600'}`}>{sum(k)}%{n === 0 ? '' : ''}</td>)}
                <td className="p-2 text-right text-gray-700">{money(rows.reduce((t, r) => t + (r.commission_amount ?? r.plan_commission ?? 0), 0))}</td>
              </tr></tfoot>
            </table>
          </div>
          <div className="flex flex-wrap items-center gap-3"><button className="text-xs text-brand-600 hover:underline" onClick={evenly}>Split evenly between those with a share</button>{!ok && <span className="text-xs text-red-600">Each column must add up to exactly 100%.</span>}</div>
          <textarea className="input w-full" rows={2} maxLength={1000} placeholder="Why this split (optional)" value={note} onChange={(e) => setNote(e.target.value)} />
          <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button onClick={save} loading={busy} disabled={!ok}>Approve split</Button></div>
        </div>
      )}
    </Drawer>
  )
}
