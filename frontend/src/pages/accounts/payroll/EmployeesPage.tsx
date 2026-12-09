import { useCallback, useEffect, useState } from 'react'
import { accountsApi, staffApi } from '@/api'
import { Button, ConfirmModal, EmptyState, Input, Modal, Select, TableSkeleton } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import { inr, monthLabel, Stat, StatusPill, today } from '../shared'

import AccountsPageFrame from '../components/AccountsPageFrame'

// ─── Employees and end-of-service settlement ────────────────────────────────
const blankEmp = () => ({ user_id: '', name: '', code: '', designation: '', joined_on: today(), left_on: '', basic: '', allowance: '', annual_ticket: '', leave_days_per_year: 30, eos_days_per_year: 0, leave_taken_days: '', ticket_used: '',
  pf_applicable: false, pf_cap_wage: true, esi_applicable: false, gratuity_applicable: false, professional_tax: '', tds_monthly: '', uan: '', esic_no: '', pan: '' })

function EmployeesView() {
  const [d, setD] = useState<any>(null)
  const [form, setForm] = useState<any>(null)
  const [settle, setSettle] = useState<any>(null)
  const [banks, setBanks] = useState<any[]>([])
  const [del, setDel] = useState<any>(null)
  const [busy, setBusy] = useState(false)
  const [staff, setStaff] = useState<any[]>([])          // company staff, for linking an employee to its login
  const [pick, setPick] = useState<any>(null)            // the "import from staff" dialog: { rows, chosen }
  const load = useCallback(() => { accountsApi.employees().then(r => setD(r.data)).catch(e => toast.error(getError(e))) }, [])
  useEffect(() => { load() }, [load])
  useEffect(() => { staffApi.list({ per_page: 200 }).then(r => setStaff((r.data.data ?? r.data.staff ?? []).map((x: any) => ({ id: x.id, name: x.name })))).catch(() => {}) }, [])
  useEffect(() => { accountsApi.ledgers({ group: 'bank,cash' }).then(r => setBanks(r.data.ledgers)).catch(() => {}) }, [])
  const set = (k: string, v: any) => setForm((f: any) => ({ ...f, [k]: v }))
  const num = (v: any) => (v === '' || v == null ? 0 : Number(v))

  const save = async () => {
    setBusy(true)
    try {
      const body = { ...form, user_id: form.user_id ? Number(form.user_id) : null, left_on: form.left_on || null, basic: num(form.basic), allowance: num(form.allowance), annual_ticket: num(form.annual_ticket), leave_taken_days: num(form.leave_taken_days), ticket_used: num(form.ticket_used), professional_tax: num(form.professional_tax), tds_monthly: num(form.tds_monthly), pan: form.pan ? String(form.pan).toUpperCase() : null }
      form.id ? await accountsApi.updateEmployee(form.id, body) : await accountsApi.createEmployee(body)
      toast.success('Saved.'); setForm(null); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const estimateTds = async () => {
    if (!form.id) { toast('Save the employee first — the estimate uses the saved salary.', { icon: 'ℹ️' }); return }
    try { const r = (await accountsApi.tdsEstimate(form.id)).data; set('tds_monthly', r.monthly_tds); toast(`${r.note}\nAnnual tax ${inr(r.annual_tax)} → ${inr(r.monthly_tds)} a month.`, { icon: '🧮', duration: 7000 }) }
    catch (e) { toast.error(getError(e)) }
  }
  const [adv, setAdv] = useState<any>(null)   // advances & loans dialog: { rows, outstanding, f }
  const blankAdv = () => ({ employee_id: '', kind: 'advance', given_on: today(), amount: '', monthly_recovery: '', account_ledger_id: '', notes: '' })
  const openAdv = async () => { try { const r = (await accountsApi.employeeAdvances()).data; setAdv({ ...r, f: blankAdv() }) } catch (e) { toast.error(getError(e)) } }
  const saveAdv = async () => {
    setBusy(true)
    try { const f = adv.f; await accountsApi.giveAdvance({ ...f, employee_id: Number(f.employee_id), amount: Number(f.amount), monthly_recovery: Number(f.monthly_recovery), account_ledger_id: Number(f.account_ledger_id) }); toast.success('Recorded.'); setAdv({ ...(await accountsApi.employeeAdvances()).data, f: blankAdv() }) }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const openPick = async () => {
    try { const rows = (await accountsApi.staffCandidates()).data.staff as any[]; setPick({ rows, chosen: new Set(rows.filter(r => r.ready).map(r => r.user_id)) }) }
    catch (e) { toast.error(getError(e)) }
  }
  const importPicked = async () => {
    setBusy(true)
    try {
      const { data } = await accountsApi.employeesFromStaff([...pick.chosen])
      toast.success(data.message)
      ;(data.skipped ?? []).forEach((s: any) => toast(`${s.name}: ${s.reason}`, { icon: 'ℹ️', duration: 6000 }))
      setPick(null); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const openSettle = async (e: any) => { try { setSettle({ emp: e, q: (await accountsApi.settlementQuote(e.id)).data, account_ledger_id: '' }) } catch (er) { toast.error(getError(er)) } }
  const doSettle = async () => {
    setBusy(true)
    try { const { data } = await accountsApi.settleEmployee(settle.emp.id, { date: settle.q.date, account_ledger_id: settle.account_ledger_id || null }); toast.success(data.message); setSettle(null); load() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!d) return <TableSkeleton rows={4} cols={6} />
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 md:grid-cols-3 gap-3">
        <Stat label="Active employees" value={d.active} /><Stat label="Monthly gross" value={inr(d.monthly_gross)} /><Stat label="Provisions held" value={inr(d.provisions_held)} sub="leave · gratuity · ticket · end of service" />
      </div>
      <div className="card">
        <div className="card-header"><div className="ml-auto flex gap-2"><Button variant="secondary" onClick={openAdv}>💸 Advances & loans</Button><Button variant="secondary" onClick={openPick}>👥 Add from staff</Button><Button onClick={() => setForm(blankEmp())}>+ Add employee</Button></div></div>
        {d.rows.length === 0 ? <EmptyState icon="👥" title="No employees" /> : (
          <div className="table-wrapper"><table className="table">
            <thead><tr><th>Employee</th><th>Joined</th><th className="text-right">Basic</th><th className="text-right">Allowance</th><th className="text-right">End-of-service held</th><th className="text-right">Leave held</th><th className="text-right">Ticket held</th><th>Status</th><th /></tr></thead>
            <tbody>{d.rows.map((e: any) => (
              <tr key={e.id}><td className="font-medium">{e.name}<p className="text-xs text-gray-400 font-normal">{[e.code, e.designation].filter(Boolean).join(' · ')}</p>{e.salary_mismatch && <p className="text-xs text-amber-600 font-normal" title="HR payroll pays this person from the salary in their HR profile; Accounts payroll from the basic + allowance here.">⚠ HR salary {inr(e.hr_salary)} ≠ here {inr(e.gross_monthly)}</p>}</td>
                <td className="text-sm">{String(e.joined_on).slice(0, 10)}{e.left_on && <p className="text-xs text-gray-400">to {String(e.left_on).slice(0, 10)}</p>}</td>
                <td className="text-right">{inr(e.basic)}</td><td className="text-right">{inr(e.allowance)}</td>
                <td className="text-right text-gray-500">{inr(e.accrued.eos)}</td><td className="text-right text-gray-500">{inr(e.accrued.leave)}</td><td className="text-right text-gray-500">{inr(e.accrued.ticket)}</td>
                <td><StatusPill status={e.status} />{e.settlement_amount != null && <p className="text-xs text-gray-400">settled {inr(e.settlement_amount)}</p>}</td>
                <td className="text-right whitespace-nowrap text-xs space-x-2">
                  {!e.settled_on && <button className="text-gray-600 hover:underline" onClick={() => setForm({ ...e, left_on: e.left_on ? String(e.left_on).slice(0, 10) : '', joined_on: String(e.joined_on).slice(0, 10) })}>Edit</button>}
                  {!e.settled_on && <button className="text-purple-700 hover:underline" onClick={() => openSettle(e)}>Settle & leave</button>}
                  {!e.settled_on && <button className="text-red-500 hover:underline" onClick={() => setDel(e)}>Delete</button>}</td></tr>
            ))}</tbody>
          </table></div>
        )}
      </div>
      {form && (
        <Modal open onClose={() => setForm(null)} size="lg" title={form.id ? 'Edit employee' : 'Add employee'} footer={<><Button variant="secondary" onClick={() => setForm(null)}>Cancel</Button><Button onClick={save} loading={busy}>Save</Button></>}>
          <div className="grid sm:grid-cols-2 gap-4">
            {form.user_id && (() => { const hr = d.rows.find((x: any) => String(x.user_id) === String(form.user_id) && x.id !== form.id); return hr ? <p className="sm:col-span-2 text-xs text-red-600">This staff member already has an employee record ({hr.name}). Each person should have one.</p> : null })()}
            <Select label="Linked staff member (one record for HR and payroll)" value={form.user_id ?? ''} onChange={e => set('user_id', e.target.value)}
              options={[{ value: '', label: '— not linked —' }, ...staff.map(x => ({ value: String(x.id), label: x.name }))]} />
            {form.user_id && <p className="sm:col-span-2 text-xs text-blue-700 bg-blue-50 rounded-lg px-3 py-2">💡 The salary, PF, ESI and professional tax of a linked person come from their <b>HR pay record</b> (Staff → edit → Pay) — one salary for HR and Accounts payroll. {form.salary_from_hr ? 'Those fields are read-only here.' : 'If they have a monthly salary in HR it replaces what is typed below when you save.'}</p>}
            <Input label="Name" value={form.name} onChange={e => set('name', e.target.value)} />
            <Input label="Employee code" value={form.code || ''} onChange={e => set('code', e.target.value)} />
            <Input label="Designation" value={form.designation || ''} onChange={e => set('designation', e.target.value)} />
            <Input label="Joining date" type="date" value={form.joined_on} onChange={e => set('joined_on', e.target.value)} />
            <Input label="Monthly basic" type="number" min="0" disabled={!!form.salary_from_hr} value={form.basic} onChange={e => set('basic', e.target.value)} />
            <Input label="Monthly allowances" type="number" min="0" disabled={!!form.salary_from_hr} value={form.allowance} onChange={e => set('allowance', e.target.value)} />
            <Input label="Annual ticket allowance" type="number" min="0" value={form.annual_ticket} onChange={e => set('annual_ticket', e.target.value)} />
            <Input label="Paid leave days per year" type="number" min="0" value={form.leave_days_per_year} onChange={e => set('leave_days_per_year', e.target.value)} />
            <Input label="End-of-service days of basic per year" type="number" min="0" value={form.eos_days_per_year} onChange={e => set('eos_days_per_year', e.target.value)} />
            <Input label="Leave days already taken" type="number" min="0" value={form.leave_taken_days} onChange={e => set('leave_taken_days', e.target.value)} />
            <Input label="Last working day (set before the final payroll)" type="date" value={form.left_on || ''} onChange={e => set('left_on', e.target.value)} />
            <div className="sm:col-span-2 rounded-lg border border-gray-200 p-3 space-y-3">
              <p className="text-sm font-semibold text-gray-800">Statutory deductions (India)</p>
              <div className="grid sm:grid-cols-2 gap-3 text-sm">
                <label className="flex items-center gap-2"><input type="checkbox" disabled={!!form.salary_from_hr} checked={!!form.pf_applicable} onChange={e => set('pf_applicable', e.target.checked)} /> Provident fund (PF) — 12% employee + 12% employer</label>
                <label className="flex items-center gap-2"><input type="checkbox" disabled={!form.pf_applicable} checked={!!form.pf_cap_wage} onChange={e => set('pf_cap_wage', e.target.checked)} /> PF on wages up to ₹15,000 only</label>
                <label className="flex items-center gap-2"><input type="checkbox" disabled={!!form.salary_from_hr} checked={!!form.esi_applicable} onChange={e => set('esi_applicable', e.target.checked)} /> ESI — applies while monthly wages are ₹21,000 or less</label>
                <label className="flex items-center gap-2"><input type="checkbox" checked={!!form.gratuity_applicable} onChange={e => set('gratuity_applicable', e.target.checked)} /> Gratuity provision (15 days' basic per year, payable after 5 years)</label>
              </div>
              <div className="grid sm:grid-cols-2 gap-3">
                <Input label="Professional tax per month (your state's slab)" type="number" min="0" disabled={!!form.salary_from_hr} value={form.professional_tax ?? ''} onChange={e => set('professional_tax', e.target.value)} />
                <div className="flex items-end gap-2"><div className="flex-1"><Input label="TDS on salary per month" type="number" min="0" value={form.tds_monthly ?? ''} onChange={e => set('tds_monthly', e.target.value)} /></div>
                  <Button variant="secondary" onClick={estimateTds}>Estimate</Button></div>
                <Input label="UAN" value={form.uan || ''} onChange={e => set('uan', e.target.value)} />
                <Input label="ESIC number" value={form.esic_no || ''} onChange={e => set('esic_no', e.target.value)} />
                <Input label="PAN" value={form.pan || ''} onChange={e => set('pan', e.target.value.toUpperCase())} />
              </div>
            </div>
            <p className="text-xs text-gray-500 sm:col-span-2">Each month the system accrues leave salary, annual ticket and end-of-service provisions on top of the salary. On settlement the provisions are paid out and any difference is trued up through expense.</p>
          </div>
        </Modal>
      )}
      {pick && (
        <Modal open onClose={() => setPick(null)} title="Add employees from staff"
          footer={<><Button variant="secondary" onClick={() => setPick(null)}>Cancel</Button><Button onClick={importPicked} loading={busy} disabled={pick.chosen.size === 0}>Add {pick.chosen.size || ''} employee{pick.chosen.size === 1 ? '' : 's'}</Button></>}>
          <div className="space-y-2 text-sm">
            <p className="text-xs text-gray-500">Each person is added once, linked to their staff login, with the name, joining date and monthly salary already in HR. Staff with no monthly salary in HR can't be added yet.</p>
            {pick.rows.length === 0 ? <p className="py-6 text-center text-gray-400">Everyone on your staff already has a payroll record.</p> : (
              <div className="max-h-80 overflow-auto rounded-lg border border-gray-200 divide-y divide-gray-100">
                {pick.rows.map((r: any) => (
                  <label key={r.user_id} className={`flex items-center gap-3 px-3 py-2 ${r.ready ? 'cursor-pointer hover:bg-gray-50' : 'opacity-50'}`}>
                    <input type="checkbox" disabled={!r.ready} checked={pick.chosen.has(r.user_id)}
                      onChange={() => setPick((p: any) => { const c = new Set(p.chosen); c.has(r.user_id) ? c.delete(r.user_id) : c.add(r.user_id); return { ...p, chosen: c } })} />
                    <span className="flex-1"><span className="font-medium">{r.name}</span><span className="block text-xs text-gray-400">{[r.designation, r.joined_on && `joined ${r.joined_on}`].filter(Boolean).join(' · ')}</span></span>
                    <span className="text-xs text-gray-500">{r.ready ? inr(r.monthly_salary) : 'no salary in HR'}</span>
                  </label>
                ))}
              </div>
            )}
          </div>
        </Modal>
      )}
      {adv && (
        <Modal open onClose={() => setAdv(null)} size="lg" title={`Advances & loans — ${inr(adv.outstanding)} outstanding`}
          footer={<><Button variant="secondary" onClick={() => setAdv(null)}>Close</Button><Button onClick={saveAdv} loading={busy} disabled={!adv.f.employee_id || !adv.f.amount || !adv.f.monthly_recovery || !adv.f.account_ledger_id}>Give advance</Button></>}>
          <div className="space-y-4 text-sm">
            <div className="grid sm:grid-cols-3 gap-3">
              <Select label="Employee" value={adv.f.employee_id} onChange={e => setAdv({ ...adv, f: { ...adv.f, employee_id: e.target.value } })} options={[{ value: '', label: 'Select…' }, ...d.rows.filter((x: any) => x.status === 'active').map((x: any) => ({ value: x.id, label: x.name }))]} />
              <Select label="Type" value={adv.f.kind} onChange={e => setAdv({ ...adv, f: { ...adv.f, kind: e.target.value } })} options={[{ value: 'advance', label: 'Salary advance' }, { value: 'loan', label: 'Loan' }]} />
              <Input label="Date given" type="date" value={adv.f.given_on} onChange={e => setAdv({ ...adv, f: { ...adv.f, given_on: e.target.value } })} />
              <Input label="Amount" type="number" min="0" value={adv.f.amount} onChange={e => setAdv({ ...adv, f: { ...adv.f, amount: e.target.value } })} />
              <Input label="Recovered per month" type="number" min="0" value={adv.f.monthly_recovery} onChange={e => setAdv({ ...adv, f: { ...adv.f, monthly_recovery: e.target.value } })} />
              <Select label="Paid from" value={adv.f.account_ledger_id} onChange={e => setAdv({ ...adv, f: { ...adv.f, account_ledger_id: e.target.value } })} options={[{ value: '', label: 'Bank / cash…' }, ...banks.map(b => ({ value: b.id, label: b.name }))]} />
            </div>
            <p className="text-xs text-gray-500">The amount is taken from the employee's salary a little each month, automatically, when you post payroll — and any balance is set off in their final settlement.</p>
            {adv.rows.length > 0 && (
              <table className="table"><thead><tr><th>Employee</th><th>Given</th><th className="text-right">Amount</th><th className="text-right">Per month</th><th className="text-right">Outstanding</th><th /></tr></thead>
                <tbody>{adv.rows.map((a: any) => (
                  <tr key={a.id}><td>{a.employee?.name}<p className="text-xs text-gray-400">{a.kind}{a.status === 'closed' ? ' · recovered' : ''}</p></td><td className="text-xs">{String(a.given_on).slice(0, 10)}</td>
                    <td className="text-right">{inr(a.amount)}</td><td className="text-right">{inr(a.monthly_recovery)}</td><td className="text-right font-medium">{inr(a.outstanding)}</td>
                    <td className="text-right">{a.recovered <= 0 && <button className="text-xs text-red-600 hover:underline" onClick={async () => { try { await accountsApi.deleteAdvance(a.id); setAdv({ ...(await accountsApi.employeeAdvances()).data, f: adv.f }) } catch (e) { toast.error(getError(e)) } }}>Delete</button>}</td></tr>))}</tbody></table>
            )}
          </div>
        </Modal>
      )}
      {settle && (
        <Modal open onClose={() => setSettle(null)} title={`Final settlement — ${settle.emp.name}`}
          footer={<><Button variant="secondary" onClick={() => setSettle(null)}>Cancel</Button><Button onClick={doSettle} loading={busy} disabled={!settle.q.can_settle || ((settle.q.net_payable ?? settle.q.total_due) > 0 && !settle.account_ledger_id)}>Settle & mark as left</Button></>}>
          <div className="space-y-3 text-sm">
            <p>Last working day <b>{settle.q.date}</b> · {settle.q.years_of_service} years of service</p>
            {settle.q.problems.map((p: string) => <p key={p} className="text-red-600 bg-red-50 rounded p-2">{p}</p>)}
            <table className="table"><thead><tr><th /><th className="text-right">Due</th><th className="text-right">Provision held</th></tr></thead><tbody>
              <tr><td>End-of-service gratuity</td><td className="text-right">{inr(settle.q.due.eos)}</td><td className="text-right text-gray-500">{inr(settle.q.provision_held.eos)}</td></tr>
              <tr><td>Leave salary ({settle.q.leave_days_balance} days)</td><td className="text-right">{inr(settle.q.due.leave)}</td><td className="text-right text-gray-500">{inr(settle.q.provision_held.leave)}</td></tr>
              <tr><td>Annual ticket</td><td className="text-right">{inr(settle.q.due.ticket)}</td><td className="text-right text-gray-500">{inr(settle.q.provision_held.ticket)}</td></tr>
              {(settle.q.due.gratuity > 0 || settle.q.provision_held.gratuity > 0) && <tr><td>Gratuity</td><td className="text-right">{inr(settle.q.due.gratuity)}</td><td className="text-right text-gray-500">{inr(settle.q.provision_held.gratuity)}</td></tr>}
              {settle.q.advance_recovered > 0 && <tr><td>Less: advance / loan still owed</td><td className="text-right text-red-600">− {inr(settle.q.advance_recovered)}</td><td /></tr>}
              <tr className="font-semibold"><td>Total to pay</td><td className="text-right">{inr(settle.q.net_payable ?? settle.q.total_due)}</td><td /></tr></tbody></table>
            {(settle.q.net_payable ?? settle.q.total_due) > 0 && <Select label="Pay from" value={settle.account_ledger_id} onChange={e => setSettle({ ...settle, account_ledger_id: e.target.value })} options={[{ value: '', label: 'Select bank / cash…' }, ...banks.map(b => ({ value: b.id, label: b.name }))]} />}
          </div>
        </Modal>
      )}
      <ConfirmModal open={!!del} title="Delete employee?" message={`Delete ${del?.name}?`} onConfirm={async () => { try { await accountsApi.deleteEmployee(del.id); toast.success('Deleted.'); load() } catch (e) { toast.error(getError(e)) } setDel(null) }} onCancel={() => setDel(null)} />
    </div>
  )
}

/** /accounts/payroll/employees */
export default function EmployeesPage() {
  return (
    <AccountsPageFrame path="payroll/employees">
      <EmployeesView />
    </AccountsPageFrame>
  )
}
