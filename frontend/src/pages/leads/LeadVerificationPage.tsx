// Verify (approve) converted and closed leads — for people with the "leads.verify" permission.
// Filter by outcome, staff member and one start/end calendar, then approve many at once.
import { useLeadRules } from '@/lib/useLeadRules'
import { confirmDialog } from '@/lib/confirmDialog'
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadVerificationApi, staffApi, heldLeadApi } from '@/api'
import { usePermission } from '@/store'
import { Badge, Button, EmptyState, Modal, Pagination, Spinner, StatCard } from '@/components/ui'
import DateRangePicker from '@/components/ui/DateRangePicker'
import StaffPicker from './components/StaffPicker'
import TeamAdmissions from './components/TeamAdmissions'
import { fmt, getError, stageConfig } from '@/utils'
import { pid } from '@/lib/publicId'

type Row = {
  id: number; contact: string; phone: string; outcome: 'converted' | 'closed'; closed_at: string | null; staff: string | null
  category: string | null; source: string | null; source_label?: string | null; email?: string | null; created_at?: string | null; product?: string | null; sale_value: string | null; cost: string | null; verified_at: string | null; verified_by: string | null
  stage?: string; rollback_to?: string | null   // rollback_to = the stage a Reject sends it back to
  rejected_at?: string | null; reject_reason?: string | null
  impact?: { target: number; achieved: number; after: number; incentive: number } | null   // what approving does to the owner's target and incentive
}
type Summary = { pending: number; verified: number; converted: number; closed: number; rejected?: number }
const PER = 25
const money = (v: string | number | null) => v == null || v === '' ? '—' : `₹${new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 }).format(Number(v))}`

export default function LeadVerificationPage() {
  const rules = useLeadRules()
  const allowed = usePermission('leads.verify')
  const [outcome, setOutcome] = useState<'all' | 'converted' | 'closed'>('all')
  const [status, setStatus] = useState<'pending' | 'verified' | 'all' | 'rejected'>('pending')
  const [rejecting, setRejecting] = useState<Row[] | null>(null)   // the leads being sent back — opens the warning + reason popup
  const [rejectReason, setRejectReason] = useState('')
  const [staff, setStaff] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [rows, setRows] = useState<Row[]>([])
  const [total, setTotal] = useState(0)
  const [summary, setSummary] = useState<Summary | null>(null)
  const canReview = usePermission('leads.manage')
  const [waiting, setWaiting] = useState(0)   // new contacts waiting for a check (the other kind of verification)
  useEffect(() => { if (canReview) heldLeadApi.list({ status: 'held', reason: 'needs_review', per_page: 5 }).then(r => setWaiting(r.data.summary?.held ?? 0)).catch(() => {}) }, [canReview])
  const [loading, setLoading] = useState(true)
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [busy, setBusy] = useState(false)
  const [staffList, setStaffList] = useState<any[]>([])

  useEffect(() => { staffApi.performance().then(r => setStaffList(r.data.performance ?? [])).catch(() => {}) }, [])

  const filters = useCallback(() => ({ outcome, status, staff_id: staff || undefined, from: from || undefined, to: to || undefined, search: search || undefined }), [outcome, status, staff, from, to, search])

  const load = useCallback(() => {
    setLoading(true)
    leadVerificationApi.list({ ...filters(), page, per_page: PER })
      .then(r => { setRows(r.data.data ?? []); setTotal(r.data.total ?? 0); setSummary(r.data.summary ?? null) })
      .catch(e => toast.error(getError(e)))
      .finally(() => setLoading(false))
  }, [filters, page])

  useEffect(() => { if (allowed) load() }, [allowed, load])
  useEffect(() => { setPage(1); setPicked(new Set()) }, [outcome, status, staff, from, to, search])

  if (!allowed) return <div className="p-8"><EmptyState icon="🔒" title="No access" desc="You need the “Verify converted & closed leads” permission. Ask an admin to add it to your role." /></div>

  const toggle = (id: number) => setPicked(s => { const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n })
  const pageIds = rows.filter(r => !r.verified_at).map(r => r.id)
  const allOnPage = pageIds.length > 0 && pageIds.every(id => picked.has(id))

  const run = async (kind: 'approve' | 'revoke', body: Record<string, unknown>) => {
    setBusy(true)
    try {
      const { data } = await (kind === 'approve' ? leadVerificationApi.approve(body) : leadVerificationApi.revoke(body))
      toast.success(data.message); setPicked(new Set()); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const doReject = async () => {
    if (!rejecting || !rejectReason.trim()) { toast.error('Write why it is being sent back.'); return }
    setBusy(true)
    try {
      const { data } = await leadVerificationApi.reject({ lead_ids: rejecting.map(r => r.id), reason: rejectReason.trim() })
      toast.success(data.message); setRejecting(null); setRejectReason(''); setPicked(new Set()); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-5">
      <div>
        <h1 className="page-title">Verify leads</h1>
        <p className="page-sub">Check converted and closed leads, then approve them — one by one or many at once</p>
      </div>
      {waiting > 0 && (
        <Link to="/crm/leads/held?reason=needs_review" className="flex items-center gap-3 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-800 hover:bg-indigo-100">
          <span className="text-xl">🛂</span><span className="flex-1"><b>{waiting}</b> new contact{waiting === 1 ? ' is' : 's are'} waiting for a check before becoming leads</span><span className="font-medium">Open review →</span>
        </Link>
      )}

      {summary && (<>
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
          <StatCard label="Waiting for approval" value={fmt.number(summary.pending)} icon="⏳" />
          <StatCard label="Verified" value={fmt.number(summary.verified)} icon="✅" />
          <StatCard label="Converted" value={fmt.number(summary.converted)} icon="🏆" />
          <StatCard label="Closed (lost)" value={fmt.number(summary.closed)} icon="📕" />
        </div>
        <div className="mt-3"><TeamAdmissions /></div>
        {(summary.rejected ?? 0) > 0 && (
          <button type="button" onClick={() => setStatus('rejected')} className="mt-3 flex w-full items-center gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-left text-sm text-red-800 hover:bg-red-100">
            <span className="text-xl">↩️</span><span className="flex-1"><b>{summary.rejected}</b> lead{summary.rejected === 1 ? ' was' : 's were'} rejected and sent back to staff — they appear here again once closed</span><span className="font-medium">Show →</span>
          </button>
        )}
      </>)}

      <div className="card p-4 flex flex-wrap items-end gap-3">
        <div className="flex border border-gray-200 rounded-lg overflow-hidden text-sm">
          {(['all', 'converted', 'closed'] as const).map(o => <button key={o} onClick={() => setOutcome(o)} className={`px-3 py-1.5 ${outcome === o ? 'bg-brand-600 text-white' : 'bg-white text-gray-600'}`}>{o === 'all' ? 'Both' : o === 'converted' ? 'Converted' : 'Closed'}</button>)}
        </div>
        <div className="flex border border-gray-200 rounded-lg overflow-hidden text-sm">
          {(['pending', 'verified', 'rejected', 'all'] as const).map(s => <button key={s} onClick={() => setStatus(s)} className={`px-3 py-1.5 ${status === s ? 'bg-brand-600 text-white' : 'bg-white text-gray-600'}`}>{s === 'pending' ? 'Waiting' : s === 'verified' ? 'Verified' : s === 'rejected' ? `Rejected${summary?.rejected ? ` (${summary.rejected})` : ''}` : 'All'}</button>)}
        </div>
        <div className="w-52"><p className="text-xs text-gray-500 mb-1">Staff</p><StaffPicker staff={staffList} value={staff} onChange={setStaff} placeholder="All staff" /></div>
        <DateRangePicker label="Converted / closed between" from={from} to={to} onChange={(f, t) => { setFrom(f); setTo(t) }} />
        <input className="input !w-48" placeholder="Search name / phone" value={search} onChange={e => setSearch(e.target.value)} />
        {(staff || from || to || search) && <button className="text-xs text-gray-400 hover:underline mb-2" onClick={() => { setStaff(''); setFrom(''); setTo(''); setSearch('') }}>Clear filters</button>}
      </div>

      {(picked.size > 0 || (status !== 'verified' && summary && summary.pending > 0)) && (
        <div className="flex flex-wrap items-center gap-3 bg-brand-50 border border-brand-200 rounded-xl px-4 py-2.5">
          <span className="text-sm font-medium text-brand-800">{picked.size} selected</span>
          <Button size="sm" onClick={() => run('approve', { lead_ids: [...picked] })} loading={busy} disabled={picked.size === 0}>✔ Approve selected</Button>
          <Button size="sm" variant="secondary" onClick={() => setRejecting(rows.filter(r => picked.has(r.id)))} disabled={picked.size === 0}>↩ Reject selected</Button>
          {summary && summary.pending > 0 && status !== 'verified' && (
            <Button size="sm" variant="secondary" loading={busy}
              onClick={async () => { if ((await confirmDialog(`Approve all ${summary.pending} waiting lead(s) that match these filters?`))) run('approve', { all_matching: true, ...filters() }) }}>
              Approve all {fmt.number(summary.pending)} matching
            </Button>
          )}
          {picked.size > 0 && <button className="text-xs text-gray-400 hover:underline ml-auto" onClick={() => setPicked(new Set())}>Clear selection</button>}
        </div>
      )}

      <div className="card">
        {loading ? <div className="flex justify-center py-12"><Spinner size="lg" /></div> : rows.length === 0 ? (
          <EmptyState icon="🧾" title="Nothing to verify" desc={summary && summary.verified > 0 ? `No ${status === 'pending' ? 'waiting' : ''} converted or closed leads match these filters — ${summary.verified} are already verified (switch the status filter to see them).` : 'This page lists leads that reached Converted (Enrolled) or Closed (Lost). None have reached those stages yet — they appear here as soon as staff close one.'} />
        ) : (
          <>
            <div className="table-wrapper"><table className="table">
              <thead><tr>
                <th className="w-8"><input type="checkbox" checked={allOnPage} disabled={pageIds.length === 0} onChange={() => setPicked(allOnPage ? new Set() : new Set(pageIds))} /></th>
                <th>Customer / lead</th><th>Outcome</th><th>Product</th><th>Created</th><th>{status === 'rejected' ? 'Closed' : 'Closed on'}</th><th>Staff</th><th className="text-right">Deal value</th>{rules.show_lead_cost && <th className="text-right">Lead cost</th>}<th>Status</th><th></th>
              </tr></thead>
              <tbody>{rows.map(r => (
                <tr key={r.id} className={status === 'rejected' ? 'bg-red-50/60' : r.rejected_at ? 'bg-amber-50/70' : picked.has(r.id) ? 'bg-brand-50/40' : ''}>   {/* red = sent back; amber = closed again after an earlier rejection */}
                  <td><input type="checkbox" checked={picked.has(r.id)} disabled={!!r.verified_at} onChange={() => toggle(r.id)} /></td>
                  <td><Link to={`/crm/leads/${pid(r.id)}`} className="font-medium text-brand-700 hover:underline">{r.contact}</Link><p className="text-xs text-gray-400 font-mono">{r.phone}</p>
                    {r.email && <p className="text-xs text-gray-400">{r.email}</p>}
                    <div className="mt-1 flex flex-wrap gap-1">
                      {r.category && <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700">{r.category}</span>}
                      {r.source && <span className="rounded-full bg-sky-50 px-2 py-0.5 text-[11px] font-medium text-sky-700">{r.source_label ?? r.source}</span>}
                    </div>
                    {r.rejected_at && <p className="mt-0.5 text-[11px] text-red-600" title={r.reject_reason ?? ''}>↩ {status === 'rejected' ? 'Rejected' : 'Rejected earlier'} {fmt.relative(r.rejected_at)}{r.reject_reason ? ` — ${r.reject_reason}` : ''}</p>}</td>
                  <td>{status === 'rejected' ? <Badge variant="yellow">Back in {r.stage ? stageConfig[r.stage].label : 'earlier stage'}</Badge> : <Badge variant={r.outcome === 'converted' ? 'green' : 'red'}>{r.outcome === 'converted' ? 'Converted' : 'Closed'}</Badge>}</td>
                  <td className="text-sm text-gray-700 max-w-[180px]">{r.product ?? <span className="text-gray-300">—</span>}</td>
                  <td className="text-xs text-gray-600 whitespace-nowrap">{r.created_at ? new Date(r.created_at).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'}</td>
                  <td className="text-xs text-gray-600 whitespace-nowrap">{r.closed_at ? new Date(r.closed_at).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'}</td>
                  <td className="text-sm">{r.staff ?? <span className="text-gray-300">—</span>}</td>
                  <td className="text-right text-sm">{money(r.sale_value)}
                    {r.impact && !r.verified_at && (
                      <span className="block text-[10px] text-indigo-600 text-right whitespace-nowrap" title="What approving this admission does for the staff member">
                        Counts {money(r.impact.achieved)} → {money(r.impact.after)}{r.impact.target > 0 ? ` of ${money(r.impact.target)}` : ''}{r.impact.incentive > 0 ? ` · incentive ${money(r.impact.incentive)}` : ''}
                      </span>
                    )}
                  </td>
                  {rules.show_lead_cost && <td className="text-right text-sm text-gray-500">{money(r.cost)}</td>}
                  <td className="text-xs">{r.verified_at ? <span className="text-green-700">✔ {r.verified_by ?? 'Verified'}<span className="block text-gray-400">{fmt.relative(r.verified_at)}</span></span> : <span className="text-amber-600">Waiting</span>}</td>
                  <td className="text-right whitespace-nowrap space-x-2">
                    <Link to={`/crm/leads/${pid(r.id)}`} className="text-xs px-2.5 py-1 border border-brand-200 rounded-lg text-brand-600 hover:bg-brand-50">View</Link>
                    {status !== 'rejected' && (r.verified_at
                      ? <button className="text-xs text-gray-400 hover:underline" onClick={() => run('revoke', { lead_ids: [r.id] })}>Undo</button>
                      : <>
                          <button className="text-xs text-green-700 hover:underline" onClick={() => run('approve', { lead_ids: [r.id] })}>Approve</button>
                          <button className="text-xs text-red-600 hover:underline" onClick={() => setRejecting([r])}>Reject</button>
                        </>)}
                  </td>
                </tr>))}
              </tbody>
            </table></div>
            <Pagination page={page} lastPage={Math.max(1, Math.ceil(total / PER))} total={total} perPage={PER} onChange={setPage} />
          </>
        )}
      </div>

      <Modal open={rejecting !== null} onClose={() => { setRejecting(null); setRejectReason('') }} size="md" title={`Reject ${rejecting?.length === 1 ? 'this lead' : `${rejecting?.length ?? 0} leads`}?`}
        footer={<div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => { setRejecting(null); setRejectReason('') }}>Cancel</Button><Button variant="danger" loading={busy} onClick={doReject}>Reject &amp; send back</Button></div>}>
        {rejecting && (
          <div className="space-y-3 text-sm">
            <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">
              ⚠️ Each lead goes <b>back to the stage it was in before it was closed</b>, and its owner is notified. A recorded sale, incentive or installment plan is <b>not</b> undone — check those afterwards.
            </p>
            <ul className="max-h-40 overflow-y-auto divide-y divide-gray-100 rounded-lg border border-gray-100">
              {rejecting.map(r => (
                <li key={r.id} className="flex items-center justify-between gap-3 px-3 py-1.5">
                  <span className="truncate">{r.contact}<span className="ml-2 text-xs text-gray-400">{r.staff ?? ''}</span></span>
                  <span className="whitespace-nowrap text-xs"><Badge variant={r.outcome === 'converted' ? 'green' : 'red'}>{r.outcome === 'converted' ? 'Converted' : 'Closed'}</Badge> → <b>{r.rollback_to ?? 'earlier stage'}</b></span>
                </li>
              ))}
            </ul>
            <label className="block"><span className="label">Why is it being sent back? (the owner sees this)</span>
              <textarea className="textarea w-full mt-1" rows={3} autoFocus value={rejectReason} onChange={e => setRejectReason(e.target.value)} placeholder="e.g. payment proof missing, wrong item selected…" /></label>
          </div>
        )}
      </Modal>
    </div>
  )
}
