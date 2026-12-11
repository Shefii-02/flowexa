import { useCallback, useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt } from '@/utils'
import { useStaffOptions, inputCls } from './hrPeople'

type P = {
  id: number; name: string; email: string; designation: string | null; department: string | null; joined_on: string | null; is_active: boolean
  manager: { id: number; name: string } | null; probation_ends_on: string | null; probation_is_default?: boolean; work_location: string | null; uan?: string | null; esi_ip_number?: string | null
  work: { work_mode: string; duty_start: string | null; duty_end: string | null; weekly_off: number[] | null } | null
  personal: { dob: string | null; address: string | null; city: string | null; state: string | null; emergency_name: string | null; emergency_phone: string | null; emergency_relation: string | null }
  bank: { name: string | null; account_masked: string | null; ifsc: string | null }
  documents: { id: number; title: string; category: string; expires_on: string | null }[]
  salary: { monthly: number | null; history: { id: number; effective_from: string; monthly_salary: number | null; prev_monthly_salary: number | null; note: string | null }[] } | null
  can_edit: boolean
}
const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
const Row = ({ k, v }: { k: string; v?: React.ReactNode }) => <div className="flex justify-between gap-3 py-1 text-sm border-b border-gray-50 last:border-0"><span className="text-gray-500">{k}</span><span className="text-gray-900 text-right">{v || '—'}</span></div>
const Card = ({ title, children }: { title: string; children: React.ReactNode }) => <div className="bg-white border border-gray-200 rounded-xl p-4"><h3 className="text-sm font-semibold text-gray-800 mb-2">{title}</h3>{children}</div>

/** One employee's HR profile: job, manager, emergency contact, bank (masked), documents and — for HR managers — salary and revisions. */
export default function EmployeeProfilePage() {
  const { id } = useParams()
  const people = useStaffOptions()
  const [p, setP] = useState<P | null>(null)
  const [err, setErr] = useState(false)
  const [edit, setEdit] = useState({ bank_name: '', bank_account: '', bank_ifsc: '', reporting_manager_id: '', probation_ends_on: '', work_location: '', uan: '', esi_ip_number: '' })
  const load = useCallback(() => {
    api.get(`/hr/employees/${id}`).then(r => { const d: P = r.data.data; setP(d); setEdit({ bank_name: d.bank.name ?? '', bank_account: '', bank_ifsc: d.bank.ifsc ?? '', reporting_manager_id: d.manager ? String(d.manager.id) : '', probation_ends_on: d.probation_is_default ? '' : (d.probation_ends_on?.slice(0, 10) ?? ''), work_location: d.work_location ?? '', uan: d.uan ?? '', esi_ip_number: d.esi_ip_number ?? '' }) }).catch(() => setErr(true))
  }, [id])
  useEffect(() => { load() }, [load])
  const save = async () => {
    try { await api.patch(`/hr/employees/${id}`, { bank_name: edit.bank_name || null, bank_account: edit.bank_account || undefined, bank_ifsc: edit.bank_ifsc || null, reporting_manager_id: edit.reporting_manager_id ? Number(edit.reporting_manager_id) : null, probation_ends_on: edit.probation_ends_on || null, work_location: edit.work_location || null, uan: edit.uan || null, esi_ip_number: edit.esi_ip_number || null }); toast.success('Saved'); load() }
    catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not save.') }
  }
  if (err) return <div className="p-8 text-sm text-gray-500">This profile isn't available to you.</div>
  if (!p) return <div className="flex justify-center py-20"><Spinner /></div>
  const d = (x: string | null) => x ? new Date(x).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : null
  return (
    <div className="space-y-4">
      <div><h1 className="text-lg font-semibold text-gray-900">{p.name}</h1><p className="text-xs text-gray-500">{[p.designation, p.department].filter(Boolean).join(' · ')} {p.is_active ? '' : '· inactive'}</p></div>
      <div className="grid lg:grid-cols-2 gap-3">
        <Card title="Job"><Row k="Email" v={p.email} /><Row k="Joined" v={d(p.joined_on)} /><Row k="Reports to" v={p.manager?.name} /><Row k="Location" v={p.work_location} /><Row k="Probation ends" v={p.probation_ends_on ? `${d(p.probation_ends_on)}${p.probation_is_default ? ' (company default)' : ''}` : null} />
          <Row k="Work mode" v={p.work?.work_mode?.toUpperCase()} /><Row k="Duty hours" v={p.work?.duty_start && p.work?.duty_end ? `${p.work.duty_start.slice(0, 5)}–${p.work.duty_end.slice(0, 5)}` : null} /><Row k="Weekly off" v={(p.work?.weekly_off ?? []).map(n => DAYS[n]).join(', ')} /></Card>
        <Card title="Personal & emergency"><Row k="Date of birth" v={d(p.personal.dob)} /><Row k="Address" v={[p.personal.address, p.personal.city, p.personal.state].filter(Boolean).join(', ')} />
          <Row k="Emergency contact" v={[p.personal.emergency_name, p.personal.emergency_relation && `(${p.personal.emergency_relation})`].filter(Boolean).join(' ')} /><Row k="Emergency phone" v={p.personal.emergency_phone} /></Card>
        <Card title="Bank & statutory"><Row k="Bank" v={p.bank.name} /><Row k="UAN (PF)" v={p.uan} /><Row k="ESI IP number" v={p.esi_ip_number} /><Row k="Account" v={p.bank.account_masked} /><Row k="IFSC" v={p.bank.ifsc} /></Card>
        <Card title="Documents">{p.documents.length === 0 ? <p className="text-sm text-gray-400">No documents uploaded.</p> : p.documents.map(x => <Row key={x.id} k={`${x.title} · ${x.category}`} v={x.expires_on ? `expires ${d(x.expires_on)}` : null} />)}</Card>
        {p.salary && <Card title="Salary & revisions"><Row k="Monthly salary" v={p.salary.monthly != null ? `₹${fmt.number(p.salary.monthly)}` : null} />
          {p.salary.history.map(h => <Row key={h.id} k={`${d(h.effective_from)}${h.note ? ` · ${h.note}` : ''}`} v={`${h.prev_monthly_salary != null ? `₹${fmt.number(h.prev_monthly_salary)} → ` : ''}₹${fmt.number(h.monthly_salary ?? 0)}`} />)}</Card>}
        {p.can_edit && (
          <Card title="Edit (HR)">
            <div className="grid grid-cols-2 gap-2 text-sm">
              <select className={inputCls} value={edit.reporting_manager_id} onChange={e => setEdit({ ...edit, reporting_manager_id: e.target.value })}><option value="">Reports to…</option>{people.filter(x => x.id !== p.id).map(x => <option key={x.id} value={x.id}>{x.name}</option>)}</select>
              <input type="date" className={inputCls} title="Probation ends" value={edit.probation_ends_on} onChange={e => setEdit({ ...edit, probation_ends_on: e.target.value })} />
              <input className={inputCls} placeholder="Bank name" value={edit.bank_name} onChange={e => setEdit({ ...edit, bank_name: e.target.value })} />
              <input className={inputCls} placeholder="IFSC" value={edit.bank_ifsc} onChange={e => setEdit({ ...edit, bank_ifsc: e.target.value })} />
              <input className={inputCls} placeholder="UAN (PF)" value={edit.uan} onChange={e => setEdit({ ...edit, uan: e.target.value })} />
              <input className={inputCls} placeholder="ESI IP number" value={edit.esi_ip_number} onChange={e => setEdit({ ...edit, esi_ip_number: e.target.value })} />
              <input className={`${inputCls} col-span-2`} placeholder="Work location / branch" value={edit.work_location} onChange={e => setEdit({ ...edit, work_location: e.target.value })} />
              <input className={`${inputCls} col-span-2`} placeholder={p.bank.account_masked ? `Account number (saved ${p.bank.account_masked}) — leave empty to keep` : 'Account number'} value={edit.bank_account} onChange={e => setEdit({ ...edit, bank_account: e.target.value })} />
            </div>
            <button onClick={save} className="mt-3 px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm">Save</button>
          </Card>)}
      </div>
    </div>
  )
}
