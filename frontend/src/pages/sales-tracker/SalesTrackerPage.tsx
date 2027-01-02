// Sales Team → Sales Tracker: this month's sheet, live totals against targets, duplicate and verification handling.
import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { salesTrackerApi, type TrackerFilters, type TrackerRow, type TrackerSheet, type TrackerTotals } from '@/api'
import { Button, ConfirmModal, Modal, Spinner } from '@/components/ui'
import { useAppSelector, usePermission, usePermissionAny } from '@/store'
import { getError } from '@/utils'
import EntryDrawer from './EntryDrawer'
import TrackerGrid from './TrackerGrid'
import { StaffSummary, TrackerKpis } from './TrackerTotals'
import { monthKey, monthLabel, shiftMonth } from './trackerFormat'

const HIDDEN_KEY = 'sales-tracker.hidden-columns'
const readHidden = (): string[] => { try { const v = JSON.parse(localStorage.getItem(HIDDEN_KEY) ?? '[]'); return Array.isArray(v) ? v : [] } catch { return [] } }

export default function SalesTrackerPage() {
  const me = useAppSelector((s) => s.auth.user) as any
  const meId: number | null = me?.id ?? null
  const canManage = usePermission('sales_tracker.manage')
  const canVerify = usePermission('sales_tracker.verify')
  const canTemplates = usePermission('sales_tracker.templates')
  const viewAll = usePermissionAny(['sales_tracker.view_all', 'sales_tracker.manage', 'sales_tracker.verify'])

  const [month, setMonth] = useState(monthKey())
  const [filters, setFilters] = useState<TrackerFilters>({})
  const [q, setQ] = useState('')
  const [sheet, setSheet] = useState<TrackerSheet | null>(null)
  const [rows, setRows] = useState<TrackerRow[]>([])
  const [totals, setTotals] = useState<TrackerTotals | null>(null)
  const [names, setNames] = useState<Record<string, string>>({})
  const [loading, setLoading] = useState(true)
  const [drawer, setDrawer] = useState<{ entry: TrackerRow | null } | null>(null)
  const [del, setDel] = useState<TrackerRow | null>(null)
  const [verify, setVerify] = useState<{ row: TrackerRow; decision: 'verified' | 'rejected'; note: string } | null>(null)
  const [busy, setBusy] = useState(false)
  // which fields this person wants in the listing (remembered in this browser); the first column always stays as the row's anchor
  const [hidden, setHidden] = useState<string[]>(readHidden)
  const [pickOpen, setPickOpen] = useState(false)
  const toggleCol = (key: string) => setHidden((h) => {
    const next = h.includes(key) ? h.filter((k) => k !== key) : [...h, key]
    try { localStorage.setItem(HIDDEN_KEY, JSON.stringify(next)) } catch { /* private window */ }
    return next
  })
  const shownColumns = useMemo(() => (sheet?.columns ?? []).filter((c, i) => i === 0 || !hidden.includes(c.key)), [sheet, hidden])

  const params = useMemo(() => Object.fromEntries(Object.entries({ ...filters, q }).filter(([, v]) => v !== undefined && v !== '')) as TrackerFilters, [filters, q])

  const load = useCallback(async () => {
    try {
      const r = (await salesTrackerApi.entries(month, params)).data
      setSheet(r.sheet); setRows(r.entries); setTotals(r.totals); setNames(r.staff)
    } catch (e) { toast.error(getError(e)) } finally { setLoading(false) }
  }, [month, params])
  useEffect(() => { const t = setTimeout(() => void load(), q ? 350 : 0); return () => clearTimeout(t) }, [load]) // eslint-disable-line react-hooks/exhaustive-deps

  const staff = useMemo(() => Object.entries(names).map(([id, name]) => ({ id: +id, name })).sort((a, b) => a.name.localeCompare(b.name)), [names])
  const setF = (k: keyof TrackerFilters, v: string) => setFilters((f) => ({ ...f, [k]: v }))
  const act = async (fn: () => Promise<unknown>, ok: string) => {
    setBusy(true)
    try { await fn(); toast.success(ok); await load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (loading && !sheet) return <div className="flex justify-center py-16"><Spinner size="lg" /></div>
  const sel = 'select !w-auto !py-1.5 text-sm'
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-xl font-bold text-gray-900">Sales Tracker</h1>
          <p className="text-sm text-gray-500">{viewAll ? 'Every staff member’s sales for the month.' : 'Your sales for the month.'} New leads and conversions are added automatically.</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <div className="flex items-center overflow-hidden rounded-xl border border-gray-200 bg-white text-sm">
            <button className="px-3 py-1.5 hover:bg-gray-50" onClick={() => setMonth(shiftMonth(month, -1))} aria-label="Previous month">‹</button>
            <span className="min-w-[8.5rem] px-2 text-center font-medium">{monthLabel(month)}</span>
            <button className="px-3 py-1.5 hover:bg-gray-50" onClick={() => setMonth(shiftMonth(month, 1))} aria-label="Next month">›</button>
          </div>
          {sheet?.google_url && <a href={sheet.google_url} target="_blank" rel="noreferrer" className="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-sm text-emerald-700 hover:bg-emerald-50">📗 Google Sheet</a>}
          {sheet && (
            <div className="relative">
              <button className="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50" onClick={() => setPickOpen((o) => !o)}>
                ☰ Fields ({shownColumns.length}/{sheet.columns.length})</button>
              {pickOpen && (
                <>
                  <div className="fixed inset-0 z-30" onClick={() => setPickOpen(false)} />
                  <div className="absolute right-0 z-40 mt-1 max-h-80 w-64 overflow-auto rounded-xl border border-gray-200 bg-white p-2 shadow-lg">
                    <p className="px-2 pb-1 text-[11px] text-gray-400">Tick the fields to show in the listing</p>
                    {sheet.columns.map((c, i) => (
                      <label key={c.key} className="flex items-center gap-2 rounded px-2 py-1 text-sm hover:bg-gray-50">
                        <input type="checkbox" disabled={i === 0} checked={i === 0 || !hidden.includes(c.key)} onChange={() => toggleCol(c.key)} />{c.label}
                      </label>))}
                    {hidden.length > 0 && <button className="mt-1 w-full rounded px-2 py-1 text-left text-xs text-brand-600 hover:bg-gray-50" onClick={() => { setHidden([]); try { localStorage.removeItem(HIDDEN_KEY) } catch { /* ignore */ } }}>Show all fields</button>}
                  </div>
                </>)}
            </div>)}
          {canTemplates && <button className="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50" disabled={busy}
            title="Add the template's newer fields to this month's listing" onClick={() => void act(() => salesTrackerApi.updateToLatest(month), 'Listing now has the template’s latest fields')}>↻ Apply latest template</button>}
          {canTemplates && <Link to="/sales-tracker/settings" className="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">⚙ Template &amp; targets</Link>}
          <Button onClick={() => setDrawer({ entry: null })}>+ Add entry</Button>
        </div>
      </div>

      {totals && <TrackerKpis totals={totals} />}

      <div className="flex flex-wrap items-center gap-2">
        <input className="input !w-56 !py-1.5 text-sm" placeholder="Search name or mobile" value={q} onChange={(e) => setQ(e.target.value)} />
        {viewAll && <select className={sel} value={filters.user_id ?? ''} onChange={(e) => setF('user_id', e.target.value)}><option value="">All staff</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>}
        <select className={sel} value={filters.status ?? ''} onChange={(e) => setF('status', e.target.value)}><option value="">Any status</option><option>Lead</option><option>Converted</option><option>Lost</option></select>
        <select className={sel} value={filters.payment_method ?? ''} onChange={(e) => setF('payment_method', e.target.value)}><option value="">Any payment method</option><option>On time</option><option>Installment</option></select>
        <select className={sel} value={filters.payment_type ?? ''} onChange={(e) => setF('payment_type', e.target.value)}><option value="">Any payment type</option><option>Advance</option><option>Part</option><option>Full</option></select>
        <select className={sel} value={filters.verification ?? ''} onChange={(e) => setF('verification', e.target.value)}><option value="">Any verification</option><option value="pending">Pending</option><option value="verified">Verified</option><option value="rejected">Rejected</option></select>
        <input className="input !w-40 !py-1.5 text-sm" placeholder="Product" value={filters.product ?? ''} onChange={(e) => setF('product', e.target.value)} />
        <input type="date" className="input !w-36 !py-1.5 text-sm" value={filters.from ?? ''} onChange={(e) => setF('from', e.target.value)} aria-label="From date" />
        <input type="date" className="input !w-36 !py-1.5 text-sm" value={filters.to ?? ''} onChange={(e) => setF('to', e.target.value)} aria-label="To date" />
        <label className="flex items-center gap-1.5 text-sm text-gray-600"><input type="checkbox" checked={filters.duplicates === '1'} onChange={(e) => setF('duplicates', e.target.checked ? '1' : '')} />Duplicates only</label>
        {(Object.values(filters).some(Boolean) || q) && <button className="text-sm text-brand-600 hover:underline" onClick={() => { setFilters({}); setQ('') }}>Clear</button>}
      </div>

      {sheet && totals && (
        <TrackerGrid columns={shownColumns} rows={rows} totals={totals} names={names} viewAll={viewAll} canManage={canManage} canVerify={canVerify} meId={meId}
          onEdit={(r) => setDrawer({ entry: r })} onDelete={setDel} onVerify={(r, d) => setVerify({ row: r, decision: d, note: '' })}
          onNotDuplicate={(r) => void act(() => salesTrackerApi.notDuplicate(r.id), 'Marked as not a duplicate')} />)}

      {viewAll && totals && <StaffSummary totals={totals} names={names} />}

      {sheet && <EntryDrawer open={!!drawer} onClose={() => setDrawer(null)} month={month} columns={sheet.columns} entry={drawer?.entry ?? null} staff={staff} canManage={canManage} meId={meId} onSaved={() => void load()} />}

      <ConfirmModal open={!!del} title="Delete this entry?" message="It is removed from the sheet and the totals. A Google Sheet copy is marked Deleted." confirmLabel="Delete" loading={busy}
        onConfirm={() => del && void act(() => salesTrackerApi.deleteEntry(del.id), 'Entry deleted').then(() => setDel(null))} onCancel={() => setDel(null)} />

      <Modal open={!!verify} onClose={() => setVerify(null)} title={verify?.decision === 'rejected' ? 'Reject this entry' : 'Verify this entry'}
        footer={<><Button variant="secondary" onClick={() => setVerify(null)} disabled={busy}>Cancel</Button>
          <Button variant={verify?.decision === 'rejected' ? 'danger' : undefined} loading={busy} onClick={() => verify && void act(() => salesTrackerApi.verify(verify.row.id, verify.decision, verify.note || undefined), verify.decision === 'rejected' ? 'Entry rejected' : 'Entry verified').then(() => setVerify(null))}>
            {verify?.decision === 'rejected' ? 'Reject' : 'Verify'}</Button></>}>
        <label className="block text-xs font-medium text-gray-600">Note <span className="text-gray-400">(optional)</span>
          <input className="input mt-1 block w-full" value={verify?.note ?? ''} onChange={(e) => verify && setVerify({ ...verify, note: e.target.value })} placeholder={verify?.decision === 'rejected' ? 'e.g. receipt missing' : 'e.g. payment seen in bank'} /></label>
        {verify?.decision === 'rejected' && <p className="mt-2 text-[11px] text-red-600">A rejected entry no longer counts toward sales, targets or totals. The employee can fix it and send it back.</p>}
      </Modal>
    </div>
  )
}
