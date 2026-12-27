// HR Administration → Payroll — generate a monthly run, adjust line items, release, export.
import { thisMonth } from '@/utils'
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { Link } from 'react-router-dom'
import { ConfirmModal } from '@/components/ui'
import { PageHeader, Modal, err, inp, money } from './hrShared'

const stamp = (iso?: string | null) => (iso ? new Date(iso).toLocaleString('en-IN', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '')
/** HR vs Accounts, person by person, with the part that differs (read-only): lets someone see where a net-pay gap comes from before releasing. */
const CompareAccounts = ({ runId }: { runId: number }) => {
  const [d, setD] = useState<any>(null)
  const [failed, setFailed] = useState(false)
  useEffect(() => { api.get(`/hr/payroll/runs/${runId}/compare-accounts`).then(r => setD(r.data?.data ?? null)).catch(() => setFailed(true)) }, [runId])
  if (failed) return <p className="text-xs text-red-700">Could not load the comparison.</p>
  if (!d) return <p className="text-xs text-gray-500">Loading the comparison…</p>
  const label: Record<string, string> = { same: 'matches', differs: 'differs', only_in_hr: 'only in HR', only_in_accounts: 'only in Accounts' }
  return (
    <div className="mt-1 overflow-x-auto rounded-lg border border-amber-200 bg-white">
      <table className="min-w-full text-xs">
        <thead className="bg-amber-50 text-left text-amber-800"><tr><th className="px-2 py-1.5">Person</th><th className="px-2 py-1.5 text-right">HR net</th><th className="px-2 py-1.5 text-right">Accounts net</th><th className="px-2 py-1.5 text-right">Difference</th><th className="px-2 py-1.5">Why</th></tr></thead>
        <tbody className="divide-y divide-gray-100">
          {d.rows.map((x: any) => (
            <tr key={x.user_id} className={x.status === 'same' ? 'text-gray-400' : ''}>
              <td className="px-2 py-1.5 font-medium">{x.name}</td>
              <td className="px-2 py-1.5 text-right">{money(x.hr_net)}</td>
              <td className="px-2 py-1.5 text-right">{money(x.accounts_net)}</td>
              <td className={`px-2 py-1.5 text-right font-semibold ${x.difference === 0 ? '' : 'text-red-700'}`}>{x.difference > 0 ? '+' : ''}{money(x.difference)}</td>
              <td className="px-2 py-1.5">{x.parts.length > 0 ? x.parts.map((p: any, i: number) => <div key={i}>{p.label}: <b>{p.difference > 0 ? '+' : ''}{money(p.difference)}</b>{p.hr != null && p.accounts != null ? ` (HR ${money(p.hr)} · Accounts ${money(p.accounts)})` : ''}</div>) : label[x.status]}</td>
            </tr>))}
          <tr className="bg-amber-50 font-semibold"><td className="px-2 py-1.5">Total</td><td className="px-2 py-1.5 text-right">{money(d.hr_net)}</td><td className="px-2 py-1.5 text-right">{money(d.accounts_net)}</td><td className="px-2 py-1.5 text-right text-red-700">{d.difference > 0 ? '+' : ''}{money(d.difference)}</td><td /></tr>
        </tbody>
      </table>
    </div>
  )
}

/** The Accounts payroll is a SEPARATE record of the same month. Say so when it is already posted / paid but this HR run is not released, so the two never look like a contradiction. */
const AccountsNote = ({ r, onRelease }: { r: any; onRelease?: (id: number) => void }) => {
  const [showCmp, setShowCmp] = useState(false)
  const a = r?.accounts_payroll
  if (!a || !['posted', 'paid'].includes(a.status) || r.status === 'released') return null
  if ((r.items_count ?? (Array.isArray(r.items) ? r.items.length : 1)) === 0) return null   // an empty draft (no pay lines) is nothing to release
  const hrNet = r.totals?.net_pay != null ? Number(r.totals.net_pay) : null
  const differs = hrNet != null && a.net != null && Math.abs(hrNet - Number(a.net)) >= 0.5
  return (
    <div className="mt-1 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-2 text-xs text-amber-800 space-y-1">
      <p>
        ⚠ <b>Accounts → Monthly payroll already shows {r.period} as {a.status === 'paid' ? 'Paid' : 'Posted'}</b>{a.paid_on ? ` (${String(a.paid_on).slice(0, 10)})` : ''}, but this HR payroll is still <b>{r.status}</b>, so no payslip has been released here.
        These are two separate records. Releasing here sends the payslips; it does not change Accounts, and it will not book {r.period} in Accounts a second time.
      </p>
      {hrNet != null && a.net != null && (
        <p className={differs ? 'font-semibold text-red-700' : ''}>
          Net pay: HR {money(hrNet)} · Accounts {money(Number(a.net))}{differs ? ' — these differ. Check before releasing: the payslips will show the HR figure.' : ' — they match.'}
        </p>
      )}
      <button type="button" onClick={() => setShowCmp(v => !v)} className="mr-2 rounded-lg border border-amber-300 bg-white px-3 py-1 text-xs font-medium text-amber-800 hover:bg-amber-100">{showCmp ? 'Hide comparison' : 'See who differs'}</button>
      {showCmp && <CompareAccounts runId={r.id} />}
      {onRelease && <button type="button" onClick={() => onRelease(r.id)} className="rounded-lg bg-amber-600 px-3 py-1 text-xs font-medium text-white hover:bg-amber-700">Release now — Accounts already paid</button>}
    </div>
  )
}
/** "Generated 26 Nov 2026, 02:15 pm by Asha · Released …" */
const RunTimes = ({ r }: { r: any }) => (
  <span className="text-xs text-gray-400">
    Generated {stamp(r.created_at)}{r.generator?.name ? ` by ${r.generator.name}` : ''}
    {r.status === 'released' && r.released_at ? ` · Released ${stamp(r.released_at)}${r.releaser?.name ? ` by ${r.releaser.name}` : ''}` : ''}
    {r.updated_at && r.created_at && new Date(r.updated_at).getTime() - new Date(r.created_at).getTime() > 60_000 && r.status !== 'released' ? ` · Last changed ${stamp(r.updated_at)}` : ''}   {/* only when it really changed after it was generated */}
  </span>
)

/** A supplementary run: someone the regular (released) run left out, or arrears for people already paid. */
function SupplementaryModal({ periods, onClose, onDone }: { periods: string[]; onClose: () => void; onDone: (run: any) => void }) {
  const [period, setPeriod] = useState(periods[0] ?? '')
  const [label, setLabel] = useState('Supplementary')
  const [staff, setStaff] = useState<any[]>([])
  const [rows, setRows] = useState<{ user_id: string; include_pay: boolean; arrears_label: string; arrears_amount: string }[]>([{ user_id: '', include_pay: false, arrears_label: '', arrears_amount: '' }])
  const [busy, setBusy] = useState(false)
  useEffect(() => { api.get('/hr/staff-options').then(r => setStaff(r.data?.data ?? r.data ?? [])).catch(() => {}) }, [])
  const set = (i: number, patch: any) => setRows(rs => rs.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  const submit = async () => {
    const people = rows.filter(r => r.user_id).map(r => ({ user_id: Number(r.user_id), include_pay: r.include_pay,
      arrears: r.arrears_label.trim() && Number(r.arrears_amount) ? [{ label: r.arrears_label.trim(), amount: Number(r.arrears_amount) }] : [] }))
    if (!people.length) { toast.error('Pick at least one person.'); return }
    setBusy(true)
    try { const r = await api.post('/hr/payroll/runs/supplementary', { period, label: label.trim() || 'Supplementary', people }); toast.success(r.data.message); onDone(r.data.data) } catch (e) { toast.error(err(e)) } finally { setBusy(false) }
  }
  return (
    <Modal title="Supplementary payroll run" onClose={onClose}>
      <p className="text-xs text-gray-500">For a month whose payroll is already released: pay someone who was added afterwards (their full month, worked out as usual) and/or arrears — a raise back-pay, a missed bonus. It is a separate run you review and release.</p>
      {periods.length === 0 ? <p className="text-sm text-amber-700">No month has a released payroll yet.</p> : <>
        <div className="grid grid-cols-2 gap-3">
          <label className="text-xs text-gray-500">Month<select value={period} onChange={e => setPeriod(e.target.value)} className={`block mt-1 w-full ${inp}`}>{periods.map(p => <option key={p}>{p}</option>)}</select></label>
          <label className="text-xs text-gray-500">Name of the run<input value={label} onChange={e => setLabel(e.target.value)} maxLength={120} className={`block mt-1 w-full ${inp}`} /></label>
        </div>
        {rows.map((r, i) => (
          <div key={i} className="border border-gray-200 rounded-lg p-2 space-y-2">
            <select value={r.user_id} onChange={e => set(i, { user_id: e.target.value })} className={`w-full ${inp}`}><option value="">Select staff…</option>{staff.map((s: any) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
            <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={r.include_pay} onChange={e => set(i, { include_pay: e.target.checked })} /> Pay their full month (they were not in the regular run)</label>
            <div className="grid grid-cols-3 gap-2"><input placeholder="Arrears for… (optional)" value={r.arrears_label} onChange={e => set(i, { arrears_label: e.target.value })} className={`col-span-2 ${inp}`} /><input type="number" placeholder="₹ amount" value={r.arrears_amount} onChange={e => set(i, { arrears_amount: e.target.value })} className={inp} /></div>
          </div>))}
        <button onClick={() => setRows(rs => [...rs, { user_id: '', include_pay: false, arrears_label: '', arrears_amount: '' }])} className="text-xs text-indigo-600 text-left">+ Add another person</button>
        <button onClick={submit} disabled={busy} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm disabled:opacity-50">Create supplementary run</button>
      </>}
    </Modal>
  )
}

export default function HrPayrollPage() {
  const [suppl, setSuppl] = useState(false)
  const [runs, setRuns] = useState<any[]>([])
  const [month, setMonth] = useState(thisMonth())
  const [open, setOpen] = useState<any | null>(null)
  const [editItem, setEditItem] = useState<any | null>(null)
  const [editRun, setEditRun] = useState<any | null>(null)

  const load = useCallback(() => { api.get('/hr/payroll/runs').then(r => setRuns(r.data?.data ?? [])).catch(() => {}) }, [])
  useEffect(() => { load() }, [load])

  const [dlg, setDlg] = useState<{ title: string; message: string; label: string; danger?: boolean; run: () => Promise<void> } | null>(null)
  const [dlgBusy, setDlgBusy] = useState(false)
  const ask = (d: NonNullable<typeof dlg>) => setDlg(d)
  const runDlg = async () => { if (!dlg) return; setDlgBusy(true); try { await dlg.run() } finally { setDlgBusy(false); setDlg(null) } }

  const generate = async (allowCurrent = false) => {
    try { const r = await api.post('/hr/payroll/runs', { period: month, ...(allowCurrent ? { allow_current: true } : {}) }); setOpen(r.data.data); load(); toast.success('Payroll generated') }
    catch (e: any) {
      // the month is not over: say so and let the admin knowingly go ahead
      if (e?.response?.data?.errors?.current_month) {
        ask({ title: 'Month not finished', message: `${e.response.data.errors.period?.[0] ?? 'This month is not over yet.'}\n\nGenerate it anyway? You can re-generate once the month ends.`, label: 'Generate anyway', danger: false, run: () => generate(true) })
        return
      }
      toast.error(err(e))
    }
  }
  const openRun = async (id: number) => { const r = await api.get(`/hr/payroll/runs/${id}`); setOpen(r.data.data) }
  const doRelease = async (id: number) => {
    try { const r = await api.post(`/hr/payroll/runs/${id}/release`); setOpen(r.data.data); load(); toast.success('Released'); if (r.data.accounting) toast(r.data.accounting, { icon: '🧾', duration: 7000 }) }
    catch (e) { toast.error(err(e)) }
  }
  const release = (id: number) => ask({ title: 'Release payroll?', message: 'Release this payroll? It can no longer be edited.', label: 'Release', danger: false, run: () => doRelease(id) })
  const saveItem = async () => {
    try {
      await api.patch(`/hr/payroll/items/${editItem.id}`, {
        base_pay: Number(editItem.base_pay), overtime_pay: Number(editItem.overtime_pay),
        incentive_pay: Number(editItem.incentive_pay), allowances: Number(editItem.allowances),
        deductions: Number(editItem.deductions), note: editItem.note || null,
      })
      setEditItem(null); openRun(open.id); toast.success('Line updated')
    } catch (e) { toast.error(err(e)) }
  }
  const saveRun = async () => {
    try { const r = await api.patch(`/hr/payroll/runs/${editRun.id}`, { notes: editRun.notes || null }); if (open?.id === editRun.id) setOpen((o: any) => ({ ...o, ...r.data.data })); setEditRun(null); load(); toast.success('Saved') }
    catch (e) { toast.error(err(e)) }
  }
  const deleteRun = (r: any) => ask({ title: 'Delete payroll?', message: `Delete the ${r.period} payroll? All its pay lines and adjustments are removed. You can generate it again afterwards.`, label: 'Delete', run: async () => {
    try { await api.delete(`/hr/payroll/runs/${r.id}`); if (open?.id === r.id) setOpen(null); load(); toast.success('Payroll deleted') }
    catch (e) { toast.error(err(e)) }
  } })
  const reopen = (r: any) => ask({ title: 'Reopen payroll?', message: `Reopen the released ${r.period} payroll? It goes back to draft so lines can be corrected, and its incentives stop counting as paid until you release it again.`, label: 'Reopen', danger: false, run: async () => {
    try { const x = await api.post(`/hr/payroll/runs/${r.id}/reopen`); setOpen(x.data.data); load(); toast.success('Reopened as draft') }
    catch (e) { toast.error(err(e)) }
  } })
  const exportCsv = async (id: number) => {
    const r = await api.get(`/hr/payroll/runs/${id}/report`)
    const rows = r.data.rows as any[]
    const head = Object.keys(rows[0] ?? { staff: '' })
    const csv = [head.join(','), ...rows.map(x => head.map(k => `"${x[k] ?? ''}"`).join(','))].join('\n')
    const a = document.createElement('a')
    a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }))
    a.download = `payroll-${r.data.period}.csv`; a.click()
  }

  return (
    <div className="p-6 mx-auto space-y-5">
      <PageHeader icon="💰" title="Payroll" sub="Generate, adjust and release each month's payroll" />

      {open ? (
        <div className="space-y-3">
          <button onClick={() => setOpen(null)} className="text-sm text-indigo-600">← All runs</button>
          <div className="flex items-center justify-between flex-wrap gap-2">
            <div>
              <h3 className="font-semibold text-gray-800">Payroll {open.period}{open.seq > 0 ? ` · ${open.label || 'Supplementary'}` : ''} · <span className={open.status === 'released' ? 'text-green-600' : 'text-amber-600'}>{open.status}</span></h3>
              <RunTimes r={open} />
              <AccountsNote r={open} onRelease={release} />
              {open.notes && <p className="text-xs text-gray-600 mt-0.5">Note: {open.notes}</p>}
            </div>
            <div className="flex gap-2 flex-wrap">
              <button onClick={() => setEditRun({ id: open.id, period: open.period, notes: open.notes ?? '' })} className="text-sm border border-gray-200 rounded-lg px-3 py-1.5">Edit note</button>
              {open.status === 'released'
                ? <button onClick={() => reopen(open)} className="text-sm border border-amber-300 text-amber-700 rounded-lg px-3 py-1.5">Reopen to edit</button>
                : <button onClick={() => deleteRun(open)} className="text-sm border border-red-200 text-red-600 rounded-lg px-3 py-1.5">Delete payroll</button>}
              <button onClick={() => exportCsv(open.id)} className="text-sm border border-gray-200 rounded-lg px-3 py-1.5">Export CSV</button>
              {open.status !== 'released' && <>
                {!(open.seq > 0) && <button onClick={() => generate()} className="text-sm border border-gray-200 rounded-lg px-3 py-1.5">Re-generate</button>}
                <button onClick={async () => { try { const r = await api.post(`/hr/payroll/runs/${open.id}/review`, { reviewed: !open.reviewed_at }); setOpen({ ...open, reviewed_at: r.data.data.reviewed_at }); load() } catch (e) { toast.error(err(e)) } }}
                  className={`text-sm rounded-lg px-3 py-1.5 border ${open.reviewed_at ? 'border-green-300 text-green-700 bg-green-50' : 'border-gray-200'}`}>{open.reviewed_at ? '✓ Reviewed (undo)' : 'Mark reviewed'}</button>
                <button onClick={() => release(open.id)} className="text-sm bg-green-600 text-white rounded-lg px-3 py-1.5">Release payroll</button>
              </>}
            </div>
          </div>
          <div className="grid grid-cols-2 sm:grid-cols-5 gap-2 text-center">
            {[['Staff', open.totals?.staff], ['Base', money(open.totals?.base_pay)], ['Incentive', money(open.totals?.incentive_pay)], ['Allowances', money(open.totals?.allowances)], ['Deductions', money(open.totals?.deductions)], ['Net payout', money(open.totals?.net_pay)]].map(([k, v]) => (
              <div key={k as string} className="bg-white border border-gray-200 rounded-xl px-3 py-2"><div className="text-lg font-bold">{v}</div><div className="text-[11px] text-gray-400">{k}</div></div>
            ))}
          </div>
          {(() => {
            const waiting = (open.items ?? []).filter((i: any) => Number(i.computed?.ot_pending_minutes) > 0)
            if (!waiting.length) return null
            return (
              <div className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 flex flex-wrap items-center justify-between gap-2">
                <span>⏱️ Overtime is waiting for approval and is <b>not paid</b> in this run: {waiting.map((i: any) => `${i.user?.name} ${i.computed.ot_pending_minutes} min`).join(', ')}.</span>
                <Link to="/hr/admin/attendance-approvals" className="underline font-medium">Approve overtime →</Link>
              </div>
            )
          })()}
          <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
            <table className="w-full text-sm">
              <thead><tr className="text-left text-gray-400 border-b border-gray-100">
                <th className="p-2">Staff</th><th className="p-2">Present</th><th className="p-2">Leave</th><th className="p-2">Absent</th><th className="p-2">Late</th><th className="p-2">Hrs</th><th className="p-2">Base</th><th className="p-2">OT</th><th className="p-2">Incentive</th><th className="p-2">Allow.</th><th className="p-2">Deduct</th><th className="p-2">Net</th><th className="p-2"></th>
              </tr></thead>
              <tbody>
                {open.items?.map((i: any) => (
                  <tr key={i.id} className="border-b border-gray-50">
                    <td className="p-2">{i.user?.name}</td>
                    <td className="p-2">{i.present_days}</td>
                    <td className="p-2">{Number(i.paid_leave_days) + Number(i.unpaid_leave_days)}</td>
                    <td className="p-2" title={[...(i.computed?.absent_dates ?? []).map((d: string) => `Absent ${d}`), ...(i.computed?.half_day_dates ?? []).map((d: string) => `Half day ${d}`)].join('\n') || undefined}>{i.absent_days}{(i.computed?.half_day_dates?.length ?? 0) > 0 && <span className="text-[11px] text-gray-400"> +{i.computed.half_day_dates.length}½</span>}</td>
                    <td className="p-2 text-amber-600">{i.late_days}</td>
                    <td className="p-2">{i.worked_hours}</td>
                    <td className="p-2">{money(i.base_pay)}</td>
                    <td className="p-2">{money(i.overtime_pay)}</td>
                    <td className="p-2">{money(i.incentive_pay)}</td>
                    <td className="p-2">{money(i.allowances)}</td>
                    <td className="p-2 text-red-500">{money(i.deductions)}</td>
                    <td className="p-2 font-semibold">{money(i.net_pay)}</td>
                    <td className="p-2">{open.status !== 'released' && <button onClick={() => setEditItem({ ...i })} className="text-xs text-indigo-600 hover:underline">Edit</button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {editItem && (
            <Modal title={`Adjust — ${editItem.user?.name}`} onClose={() => setEditItem(null)}>
              {(['base_pay', 'overtime_pay', 'incentive_pay', 'allowances', 'deductions'] as const).map(k => (
                <label key={k} className="text-xs text-gray-500 capitalize">{k.replace('_', ' ')}
                  <input type="number" value={editItem[k]} onChange={e => setEditItem((p: any) => ({ ...p, [k]: e.target.value }))} className={`block mt-1 w-full ${inp}`} />
                </label>
              ))}
              <input value={editItem.note ?? ''} onChange={e => setEditItem((p: any) => ({ ...p, note: e.target.value }))} placeholder="Note (why adjusted)" className={`w-full ${inp}`} />
              <button onClick={saveItem} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
            </Modal>
          )}
        </div>
      ) : (
        <div className="space-y-3">
          <div className="flex items-end gap-2">
            <label className="text-xs text-gray-500">Month<input type="month" value={month} onChange={e => setMonth(e.target.value)} className={`block mt-1 ${inp}`} /></label>
            <button onClick={() => generate()} className="text-sm bg-indigo-600 text-white rounded-lg px-3 py-2">Generate payroll</button>
            <button onClick={() => setSuppl(true)} className="text-sm border border-gray-200 rounded-lg px-3 py-2">+ Supplementary run</button>
          </div>
          <div className="bg-white border border-gray-200 rounded-xl divide-y divide-gray-50">
            {runs.map(r => (
              <div key={r.id} className="flex items-center justify-between p-3">
                <div>
                  <span className="font-medium">{r.period}{r.seq > 0 && <span className="ml-1 text-xs text-indigo-600 font-normal">· {r.label || 'Supplementary'}</span>}</span>
                  <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${r.status === 'released' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-700'}`}>{r.status}</span>
                  <span className="ml-2 text-xs text-gray-400">{r.items_count} staff · net {money(r.totals?.net_pay)}</span>
                  <div><RunTimes r={r} />{r.notes && <span className="text-xs text-gray-500"> · {r.notes}</span>}</div>
                  <AccountsNote r={r} onRelease={release} />
                </div>
                <div className="flex items-center gap-3">
                  <button onClick={() => openRun(r.id)} className="text-sm text-indigo-600 hover:underline">Open</button>
                  <button onClick={() => setEditRun({ id: r.id, period: r.period, notes: r.notes ?? '' })} className="text-sm text-gray-500 hover:underline">Edit</button>
                  {r.status === 'released'
                    ? <button onClick={() => reopen(r)} className="text-sm text-amber-600 hover:underline">Reopen</button>
                    : <button onClick={() => deleteRun(r)} className="text-sm text-red-500 hover:underline">Delete</button>}
                </div>
              </div>
            ))}
            {runs.length === 0 && <p className="p-4 text-center text-gray-400 text-sm">No payroll runs yet.</p>}
          </div>
        </div>
      )}
      {suppl && <SupplementaryModal periods={[...new Set(runs.filter(r => r.seq === 0 && r.status === 'released').map(r => r.period))] as string[]} onClose={() => setSuppl(false)} onDone={run => { setSuppl(false); load(); setOpen(run) }} />}
      {editRun && (
        <Modal title={`Edit payroll — ${editRun.period}`} onClose={() => setEditRun(null)}>
          <label className="text-xs text-gray-500">Note <span className="text-gray-400">(shown on the run — e.g. why it was regenerated or corrected)</span>
            <textarea value={editRun.notes} onChange={e => setEditRun((p: any) => ({ ...p, notes: e.target.value }))} rows={3} maxLength={1000} className={`block mt-1 w-full ${inp}`} />
          </label>
          <p className="text-[11px] text-gray-400">To change what each person is paid, open the payroll and use Edit on their line (draft payrolls only).</p>
          <button onClick={saveRun} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
        </Modal>
      )}
      <ConfirmModal open={!!dlg} title={dlg?.title ?? ''} message={dlg?.message ?? ''} confirmLabel={dlg?.label ?? 'Confirm'} danger={dlg?.danger ?? true}
        loading={dlgBusy} onConfirm={runDlg} onCancel={() => setDlg(null)} />
    </div>
  )
}
