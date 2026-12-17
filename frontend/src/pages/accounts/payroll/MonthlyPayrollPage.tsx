import { useCallback, useEffect, useState } from 'react'
import { confirmDialog } from '@/lib/confirmDialog'
import { accountsApi } from '@/api'
import { Button, ConfirmModal, EmptyState, Input, Modal, Select, TableSkeleton } from '@/components/ui'
import { downloadBlob, getError } from '@/utils'
import toast from 'react-hot-toast'
import { inr, monthLabel, Stat, StatusPill, today } from '../shared'

import AccountsPageFrame from '../components/AccountsPageFrame'

// ─── Monthly payroll: open → review → post → pay ────────────────────────────
function MonthlyPayrollView() {
  const [list, setList] = useState<any>(null)
  const [openId, setOpenId] = useState<number | null>(null)
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => { accountsApi.payrollRuns().then(r => setList(r.data)).catch(e => toast.error(getError(e))) }, [])
  useEffect(() => { load() }, [load])
  const start = async () => {
    setBusy(true)
    try { const { data } = await accountsApi.createPayrollRun(list.next_period); toast.success(data.message); load(); setOpenId(data.run.id) } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  if (openId) return <RunDetail id={openId} onBack={() => { setOpenId(null); load() }} />
  if (!list) return <TableSkeleton rows={4} cols={6} />
  return (
    <div className="card">
      <div className="card-header"><p className="text-sm text-gray-500">Payroll runs month by month, in order — no gaps.</p>
        <div className="ml-auto"><Button onClick={start} loading={busy}>Open {monthLabel(list.next_period)} payroll</Button></div></div>
      {(() => {
        // HR keeps its own payroll for the same month: when this one is posted / paid but HR is not released, say so
        const apart = list.rows.filter((r: any) => ['posted', 'paid'].includes(r.status) && r.hr_payroll && r.hr_payroll.status !== 'released' && (r.hr_payroll.items ?? 1) > 0)
        return apart.length > 0 ? (
          <div className="mx-4 mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
            ⚠ Accounts and HR keep <b>separate payroll records</b>. {apart.map((r: any) => monthLabel(r.period)).join(', ')} {apart.length > 1 ? 'are' : 'is'} {apart.every((r: any) => r.status === 'paid') ? 'Paid' : 'posted or paid'} here, but the HR payroll for {apart.length > 1 ? 'those months is' : 'that month is'} still a draft or not released, so no payslip has gone out. Release it in HR Admin → Payroll (use <b>Release now — Accounts already paid</b>). From now on Accounts will not post or pay a month while its HR payroll is unreleased.
            {apart.filter((r: any) => r.hr_payroll.net != null && Math.abs(Number(r.hr_payroll.net) - Number(r.total_net)) >= 0.5).map((r: any) => (
              <div key={r.id} className="mt-1 font-semibold text-red-700">{monthLabel(r.period)}: Accounts net {inr(r.total_net)} vs HR net {inr(r.hr_payroll.net)} — these differ, check before releasing.</div>))}
          </div>) : null
      })()}
      {list.rows.length === 0 ? <EmptyState icon="💼" title="No payroll yet" desc="Add employees first, then open the first month." /> : (
        <div className="table-wrapper"><table className="table">
          <thead><tr><th>Month</th><th className="text-right">Gross</th><th className="text-right">Deductions</th><th className="text-right">Net pay</th><th className="text-right">Provisions accrued</th><th>Status</th><th /></tr></thead>
          <tbody>{list.rows.map((r: any) => (
            <tr key={r.id}><td className="font-medium">{monthLabel(r.period)}</td><td className="text-right">{inr(r.total_gross)}</td><td className="text-right text-gray-500">{inr(r.total_deductions)}</td>
              <td className="text-right font-medium">{inr(r.total_net)}</td><td className="text-right text-gray-500">{inr(r.total_provisions)}</td><td><StatusPill status={r.status} />{['posted', 'paid'].includes(r.status) && r.hr_payroll && r.hr_payroll.status !== 'released' && (r.hr_payroll.items ?? 1) > 0 && <div className="mt-0.5 text-[11px] text-amber-700">HR payroll: {r.hr_payroll.status}, no payslip released</div>}</td>
              <td className="text-right"><button className="text-xs text-blue-600 hover:underline" onClick={() => setOpenId(r.id)}>Open</button></td></tr>
          ))}</tbody>
        </table></div>
      )}
    </div>
  )
}

function RunDetail({ id, onBack }: { id: number; onBack: () => void }) {
  const [d, setD] = useState<any>(null)
  const [banks, setBanks] = useState<any[]>([])
  const [pay, setPay] = useState<any>(null)
  const [del, setDel] = useState(false)
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => { accountsApi.payrollRun(id).then(r => setD(r.data)).catch(e => toast.error(getError(e))) }, [id])
  useEffect(() => { load() }, [load])
  useEffect(() => { accountsApi.ledgers({ group: 'bank,cash' }).then(r => setBanks(r.data.ledgers)).catch(() => {}) }, [])
  const act = async (fn: () => Promise<any>) => { setBusy(true); try { const r = await fn(); toast.success(r?.data?.message || 'Done.'); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) } }
  const edit = (line: any, k: string, v: string) => setD((x: any) => ({ ...x, run: { ...x.run, lines: x.run.lines.map((l: any) => l.id === line.id ? { ...l, [k]: v } : l) } }))
  const commit = async (line: any) => {
    try { const r = await accountsApi.updatePayrollLine(id, line.id, { commission: Number(line.commission) || 0, unpaid_days: Number(line.unpaid_days) || 0, other_deductions: Number(line.other_deductions) || 0 }); setD((x: any) => ({ ...x, run: r.data.run })) }
    catch (e) { toast.error(getError(e)); load() }
  }
  // payslips are a real PDF made by the server (one page per employee, or one person's); the register is a CSV for the accountant
  const payslips = async (lineId?: number) => {
    try { const r = await accountsApi.payslipsPdf(id, lineId); window.open(URL.createObjectURL(new Blob([r.data], { type: 'application/pdf' })), '_blank') }
    catch (e) { toast.error(getError(e)) }
  }
  const register = async () => {
    try { const r = await accountsApi.salaryRegister(id); downloadBlob(new Blob([r.data], { type: 'text/csv' }), `salary-register-${d.run.period}.csv`) }
    catch (e) { toast.error(getError(e)) }
  }
  if (!d) return <TableSkeleton rows={4} cols={6} />
  const run = d.run; const draft = run.status === 'draft'
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-3">
        <button className="text-sm text-blue-600 hover:underline" onClick={onBack}>← All months</button>
        <h3 className="font-semibold">{monthLabel(run.period)} payroll</h3><StatusPill status={run.status} />
        <div className="ml-auto flex flex-wrap gap-2">
          <Button variant="secondary" onClick={() => payslips()}>Payslips (PDF)</Button>
          <Button variant="secondary" onClick={register}>Salary register (CSV)</Button>
          {draft && <><Button variant="secondary" onClick={() => act(() => accountsApi.refreshPayrollRun(id))}>Refresh from employees</Button>
            <Button variant="secondary" onClick={() => setDel(true)}>Delete</Button>
            <Button loading={busy} onClick={async () => { if (await confirmDialog('Post this payroll to the books? It books the salary expense and payables, and the amounts can no longer be edited (you can take it back to draft later).', { title: 'Post payroll', confirmLabel: 'Post payroll', danger: false })) act(() => accountsApi.postPayrollRun(id)) }}>Post payroll</Button></>}
          {run.status === 'posted' && <><Button variant="secondary" loading={busy} onClick={async () => { if (await confirmDialog('Take this payroll back to draft? The entry it booked is removed.', { title: 'Back to draft', confirmLabel: 'Take back' })) act(() => accountsApi.unpostPayrollRun(id)) }}>Take back to draft</Button>
            <Button onClick={() => setPay({ account_ledger_id: '', date: today() })}>Pay salaries</Button></>}
          {run.status === 'paid' && <Button variant="secondary" loading={busy} onClick={() => act(() => accountsApi.unpayPayrollRun(id))}>Reverse payment</Button>}
        </div>
      </div>
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <Stat label="Gross" value={inr(run.total_gross)} /><Stat label="Deductions" value={inr(run.total_deductions)} /><Stat label="Net pay" value={inr(run.total_net)} tone="text-green-600" /><Stat label="Provisions accrued" value={inr(run.total_provisions)} sub="leave · gratuity · ticket · end of service" />
      </div>
      <div className="card"><div className="table-wrapper"><table className="table">
        <thead><tr><th>Employee</th><th className="text-right">Basic</th><th className="text-right">Allowance</th><th className="text-right w-28">Commission</th><th className="text-right w-24">Unpaid days</th><th className="text-right w-28">Other deductions</th><th className="text-right" title="Employee provident fund">PF</th><th className="text-right">ESI</th><th className="text-right" title="Professional tax">PT</th><th className="text-right" title="TDS on salary">TDS</th><th className="text-right" title="Salary advance / loan recovery">Advance</th><th className="text-right">Net</th><th className="text-right">Provisions</th><th /></tr></thead>
        <tbody>{run.lines.map((l: any) => (
          <tr key={l.id}><td className="font-medium">{l.employee?.name}<p className="text-xs text-gray-400 font-normal">{l.employee?.designation}</p></td>
            <td className="text-right">{inr(l.basic)}</td><td className="text-right">{inr(l.allowance)}</td>
            {(['commission', 'unpaid_days', 'other_deductions'] as const).map(k => (
              <td key={k} className="text-right">{draft ? <input className="input !py-1 text-right" type="number" min="0" value={l[k]} onChange={e => edit(l, k, e.target.value)} onBlur={() => commit(l)} /> : (k === 'unpaid_days' ? l[k] : inr(l[k]))}</td>))}
            {(['pf_employee', 'esi_employee', 'professional_tax', 'tds', 'advance_recovery'] as const).map(k => <td key={k} className="text-right text-xs text-gray-600">{l[k] ? inr(l[k]) : '—'}</td>)}
            <td className="text-right font-medium">{inr(l.net)}</td><td className="text-right text-gray-500 text-xs">{inr(l.leave_accrual + l.ticket_accrual + l.eos_accrual + l.gratuity_accrual)}</td>
            <td className="text-right"><button className="text-xs text-blue-600 hover:underline" onClick={() => payslips(l.id)}>Payslip</button></td></tr>
        ))}</tbody>
      </table></div></div>
      {run.paid_on && <p className="text-xs text-gray-500">Paid on {String(run.paid_on).slice(0, 10)}.</p>}
      {pay && (
        <Modal open onClose={() => setPay(null)} title={`Pay ${monthLabel(run.period)} salaries — ${inr(run.total_net)}`}
          footer={<><Button variant="secondary" onClick={() => setPay(null)}>Cancel</Button><Button loading={busy} disabled={!pay.account_ledger_id} onClick={async () => { await act(() => accountsApi.payPayrollRun(id, pay)); setPay(null) }}>Pay</Button></>}>
          <div className="grid sm:grid-cols-2 gap-4">
            <Select label="Pay from" value={pay.account_ledger_id} onChange={e => setPay({ ...pay, account_ledger_id: e.target.value })} options={[{ value: '', label: 'Select bank / cash…' }, ...banks.map(b => ({ value: b.id, label: b.name }))]} />
            <Input label="Payment date" type="date" value={pay.date} onChange={e => setPay({ ...pay, date: e.target.value })} />
          </div>
        </Modal>
      )}
      <ConfirmModal open={del} title="Delete draft payroll?" message="The month can be opened again afterwards." onConfirm={async () => { try { await accountsApi.deletePayrollRun(id); toast.success('Deleted.'); onBack() } catch (e) { toast.error(getError(e)) } setDel(false) }} onCancel={() => setDel(false)} />
    </div>
  )
}

/** /accounts/payroll/runs */
export default function MonthlyPayrollPage() {
  return (
    <AccountsPageFrame path="payroll/runs">
      <MonthlyPayrollView />
    </AccountsPageFrame>
  )
}
