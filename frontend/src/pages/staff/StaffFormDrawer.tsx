// src/pages/staff/StaffFormDrawer.tsx
// The Add / Edit staff form — one drawer used by the Staff page and by Settings → Staff, so both always look and behave the same.
import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { staffApi, staffAccessApi, staffExtrasApi } from '@/api'
import { type AccessSection } from './AccessSectionPicker'
import { Button, Input, PasswordInput, Select, Drawer } from '@/components/ui'
import { getError, thisMonth } from '@/utils'
import toast from 'react-hot-toast'
import { pid } from '@/lib/publicId'
import { api } from '@/api/client'
import StaffPersonalFields, { blankPersonal, personalFromApi, type PersonalForm } from './StaffPersonalFields'

interface Role { id: number; name: string; label: string; access_main?: string | null; access_subs?: string[] }

interface Props {
  open: boolean
  onClose: () => void
  /** null / undefined = add a new member */
  editUser?: any
  /** can this person open Staff Access afterwards? (decides the hint and the link) */
  canManageAccess?: boolean
  /** called after a successful save — the parent closes the drawer, reloads its list and (for a new member) may go to Staff Access */
  onSaved: (r: { created: boolean; id?: number }) => void
}

const langList = (v: string) => v.split(',').map((x) => x.trim()).filter(Boolean)

export default function StaffFormDrawer({ open, onClose, editUser = null, canManageAccess = false, onSaved }: Props) {
  const [roles, setRoles] = useState<Role[]>([])
  const [depts, setDepts] = useState<string[]>([])   // the company's department list (Admin → Departments & branches); anything can still be typed
  useEffect(() => { api.get('/admin/org-units').then(r => setDepts((r.data.data ?? []).filter((u: any) => u.kind === 'department').map((u: any) => u.name))).catch(() => {}) }, [])
  const [sections, setSections] = useState<AccessSection[]>([])
  const [saving, setSaving] = useState(false)
  const [photo, setPhoto] = useState<File | null>(null)   // optional profile photo, uploaded right after the member is saved
  const photoUrl = useMemo(() => (photo ? URL.createObjectURL(photo) : null), [photo])
  useEffect(() => { if (!open) setPhoto(null) }, [open])
  const sectionLabel = (k?: string) => sections.find((s) => s.key === k)

  const [form, setForm] = useState({
    name: '', email: '', password: '', password_confirmation: '',
    role_id: '', department: '', max_leads: '50', lead_weight: '1',
  })

  const INVITE_ENABLED = false   // invite-by-email is hidden for now (also off on the server: FEATURE_STAFF_INVITE)
  const [invite, setInvite] = useState(INVITE_ENABLED)   // new staff: email an invitation so they set their own password
  const leadWeightValue = Math.max(1, Math.min(10, Math.floor(+form.lead_weight) || 1))
  const pickedRole = roles.find((r) => String(r.id) === String(form.role_id))
  // never save 0 by accident: 0 means "takes no leads", and a new person must be able to receive them
  const maxLeadsValue = Math.max(1, Math.floor(+form.max_leads) || 50)

  useEffect(() => {
    // Only this company's own roles — the platform's built-in system roles
    // (owner / admin / counsellor …) aren't assignable to company staff here.
    staffAccessApi.sections().then((r) => setSections(r.data.sections ?? [])).catch(() => {})
    staffApi.roles().then((r) => setRoles((r.data.roles ?? []).filter((x: any) => !x.is_system)))
  }, [])


  // Profile extras: designation (a list the company grows), joining date, accessible users, documents
  const [extras, setExtras] = useState<{ designation: string; joined_on: string; accessible: number[]; languages: string }>({ designation: '', joined_on: '', accessible: [], languages: '' })
  const [designations, setDesignations] = useState<{ id: number; name: string }[]>([])
  const [docTypes, setDocTypes] = useState<{ id: number; name: string }[]>([])
  const [allStaff, setAllStaff] = useState<{ id: number; name: string }[]>([])
  const [personal, setPersonal] = useState<PersonalForm>(blankPersonal())
  // Salary — every change is logged with the month it starts from (see the staff's Salary tab)
  const thisMonthStr = thisMonth()
  const blankPay = { monthly_salary: '', hourly_rate: '', effective_from: thisMonthStr, note: '', pf_applicable: false, pf_cap_wage: true, esi_applicable: false, professional_tax: '', basic_percent: '50' }
  const [pay, setPay] = useState(blankPay)
  const [payLoaded, setPayLoaded] = useState(false)   // never send a blank salary just because the real one has not arrived yet
  const [docs, setDocs] = useState<any[]>([])
  const [docType, setDocType] = useState('')
  const [docFile, setDocFile] = useState<File | null>(null)
  const [docBusy, setDocBusy] = useState(false)
  useEffect(() => {
    if (!open) return
    staffExtrasApi.designations().then((r) => setDesignations(r.data.data ?? [])).catch(() => {})
    staffExtrasApi.documentTypes().then((r) => { setDocTypes(r.data.data ?? []); setDocType((t) => t || r.data.data?.[0]?.name || '') }).catch(() => {})
    staffApi.list({ per_page: 200 }).then((r) => setAllStaff((r.data.data ?? r.data.staff ?? []).map((x: any) => ({ id: x.id, name: x.name })))).catch(() => {})
  }, [open])
  const loadExtras = (id: number) => {
    staffExtrasApi.show(id).then((r) => setExtras({ designation: r.data.designation ?? '', joined_on: r.data.joined_on ?? '', accessible: r.data.accessible_user_ids ?? [], languages: (r.data.languages ?? []).join(', ') })).catch(() => {})
    staffExtrasApi.documents(id).then((r) => setDocs(r.data.data ?? [])).catch(() => {})
    staffExtrasApi.salary(id).then((r) => { setPay({ ...blankPay, monthly_salary: r.data.current?.monthly_salary ?? '', hourly_rate: r.data.current?.hourly_rate ?? '', pf_applicable: !!r.data.statutory?.pf_applicable, pf_cap_wage: r.data.statutory?.pf_cap_wage !== false, esi_applicable: !!r.data.statutory?.esi_applicable, professional_tax: r.data.statutory?.professional_tax ? String(r.data.statutory.professional_tax) : '', basic_percent: String(r.data.statutory?.basic_percent ?? 50) }); setPayLoaded(true) }).catch(() => {})
    staffExtrasApi.personal(id).then((r) => setPersonal(personalFromApi(r.data))).catch(() => { toast.error('Could not load personal details — try again.') })
  }
  const addDocument = async () => {
    if (!editUser || !docFile || !docType) return
    setDocBusy(true)
    try { const r = await staffExtrasApi.upload(editUser.id, docType, docFile); setDocs(r.data.data ?? []); setDocFile(null) }
    catch (e) { toast.error(getError(e)) } finally { setDocBusy(false) }
  }
  const addDesignation = async () => {
    const name = window.prompt('New designation')?.trim()
    if (!name) return
    try { const r = await staffExtrasApi.addDesignation(name); setDesignations(r.data.data ?? []); setExtras((x) => ({ ...x, designation: name })) } catch (e) { toast.error(getError(e)) }
  }
  const addDocType = async () => {
    const name = window.prompt('New document type (max 30 characters)')?.trim()
    if (!name) return
    try { const r = await staffExtrasApi.addDocumentType(name); setDocTypes(r.data.data ?? []); setDocType(name) } catch (e) { toast.error(getError(e)) }
  }

  const blankForm = () => ({ name: '', email: '', password: '', password_confirmation: '', role_id: '', department: '', max_leads: '50', lead_weight: '1' })   // the role is chosen on purpose — it decides the person's login dashboard and menu

  // each time the drawer opens: a blank form for a new member, or the person's own details
  useEffect(() => {
    if (!open) return
    if (editUser) {
      setPayLoaded(false)
      setPersonal({ ...blankPersonal(), phone: editUser.phone ?? '' })   // the list row already has the phone; the full details load on top
      loadExtras(editUser.id)
      setForm({ name: editUser.name, email: editUser.email, password: '', password_confirmation: '', role_id: editUser.role?.id?.toString() || '', department: editUser.department || '', max_leads: editUser.max_leads?.toString() || '50', lead_weight: String(editUser.lead_weight ?? 1) })
    } else {
      setExtras({ designation: '', joined_on: '', accessible: [], languages: '' }); setDocs([]); setPersonal(blankPersonal()); setPay(blankPay); setPayLoaded(true)
      setForm(blankForm())
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, editUser?.id])

  const payBody = () => ({
    monthly_salary: pay.monthly_salary === '' ? null : Number(pay.monthly_salary),
    hourly_rate: pay.hourly_rate === '' ? null : Number(pay.hourly_rate),
    effective_from: pay.effective_from || thisMonthStr,
    note: pay.note || undefined,
    pf_applicable: pay.pf_applicable, pf_cap_wage: pay.pf_cap_wage, esi_applicable: pay.esi_applicable,
    professional_tax: pay.professional_tax === '' ? 0 : Number(pay.professional_tax), basic_percent: Math.max(1, Math.min(100, Math.floor(Number(pay.basic_percent)) || 50)),
  })

  const [roleMissing, setRoleMissing] = useState(false)
  const handleSave = async () => {
    if (!form.role_id) { setRoleMissing(true); toast.error('Choose a role first'); return }
    setRoleMissing(false)
    setSaving(true)
    try {
      if (editUser) {
        const payload: any = { name: form.name, email: form.email.trim(), role_id: +form.role_id, phone: personal.phone || null, department: form.department, max_leads: maxLeadsValue, lead_weight: leadWeightValue }
        if (form.password) { payload.password = form.password; payload.password_confirmation = form.password_confirmation }
        await staffApi.update(editUser.id, payload)
        await staffExtrasApi.update(editUser.id, { designation: extras.designation || null, joined_on: extras.joined_on || null, accessible_user_ids: extras.accessible, languages: langList(extras.languages) })
        await staffExtrasApi.updatePersonal(editUser.id, personal)
        if (payLoaded) await staffExtrasApi.updateSalary(editUser.id, payBody())
        if (photo) await staffApi.avatar(editUser.id, photo).catch((e) => toast.error(getError(e)))
        toast.success('Staff updated.')
      } else {
        const { data } = await staffApi.create({ ...form, ...(invite ? { send_invite: true, password: undefined, password_confirmation: undefined } : {}), phone: personal.phone || undefined, role_id: +form.role_id, max_leads: maxLeadsValue, lead_weight: leadWeightValue })
        const newId = data?.staff?.id ?? data?.data?.id
        if (newId) await staffExtrasApi.update(newId, { designation: extras.designation || null, joined_on: extras.joined_on || null, accessible_user_ids: extras.accessible, languages: langList(extras.languages) }).catch(() => {})
        if (newId) await staffExtrasApi.updatePersonal(newId, personal).catch(() => {})
        if (newId && (pay.monthly_salary !== '' || pay.hourly_rate !== '')) await staffExtrasApi.updateSalary(newId, payBody()).catch(() => {})
        if (newId && photo) await staffApi.avatar(newId, photo).catch((e) => toast.error(getError(e)))
        toast.success(data?.message ?? 'Staff created — set their access next.', { duration: data?.invite_link ? 12000 : 4000 })
        if (data?.invite_link) { try { await navigator.clipboard.writeText(data.invite_link); toast('Invitation link copied — send it to them.', { icon: '🔗', duration: 8000 }) } catch { prompt('Invitation link — send this to the new staff member:', data.invite_link) } }
        onSaved({ created: true, id: newId })
        return
      }
      onSaved({ created: false, id: editUser.id })
    } catch (e) { toast.error(getError(e)) }
    finally     { setSaving(false) }
  }

  const set = (k: string, v: string) => setForm((f) => ({ ...f, [k]: v }))
  const roleOptions = [{ value: '', label: '— Select role —' }, ...roles.map((r) => ({ value: r.id, label: r.label }))]

  return (
    <>
    <Drawer open={open} onClose={onClose} title={editUser ? 'Edit staff' : 'Add staff'} size="xl"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button onClick={handleSave} loading={saving}>{editUser ? 'Save changes' : 'Create staff'}</Button>
        </>
      }
    >
      <div className="mb-4 flex items-center gap-3" data-testid="staff-photo">
        <div className="h-14 w-14 shrink-0 overflow-hidden rounded-full bg-brand-100 flex items-center justify-center text-lg font-semibold text-brand-700">
          {photoUrl || editUser?.avatar ? <img src={photoUrl ?? editUser.avatar} alt="" className="h-full w-full object-cover" onError={(e) => { (e.currentTarget as HTMLImageElement).style.display = 'none' }} /> : (form.name || '?').charAt(0).toUpperCase()}
        </div>
        <label className="text-xs text-gray-600">Profile photo <span className="text-gray-400">(optional)</span>
          <input type="file" accept="image/*" className="mt-1 block text-xs" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} />
        </label>
      </div>

      <div className="grid grid-cols-2 gap-4">
        <Input label="Full name" value={form.name} onChange={(e) => set('name', e.target.value)} required />
        <Input label="Email" type="email" value={form.email} onChange={(e) => set('email', e.target.value)} required />
        {INVITE_ENABLED && !editUser && <label className="col-span-2 flex items-start gap-2 text-sm text-gray-700"><input type="checkbox" className="mt-0.5" checked={invite} onChange={(e) => setInvite(e.target.checked)} /><span><b>Email an invitation</b> — they choose their own password; nobody else needs to know it.<span className="block text-xs text-gray-400">Untick to type a password yourself.</span></span></label>}
        {(editUser || !invite) && <>
        <PasswordInput label={editUser ? 'New password (optional)' : 'Password'} autoComplete="new-password" value={form.password} onChange={(e) => set('password', e.target.value)} required={!editUser} />
        <PasswordInput label="Confirm password" autoComplete="new-password" value={form.password_confirmation} onChange={(e) => set('password_confirmation', e.target.value)} required={!editUser} /></>}
        <Select label="Role *" value={form.role_id} onChange={(e) => set('role_id', e.target.value)} options={roleOptions} error={roleMissing ? 'Choose a role — it sets this person’s login dashboard and menu.' : undefined} />
        <Input label="Department" placeholder="Sales, Support..." list="company-departments" value={form.department} onChange={(e) => set('department', e.target.value)} />
        <datalist id="company-departments">{depts.map(d => <option key={d} value={d} />)}</datalist>
        <Input label="Max leads (open at a time)" type="number" min={1} value={form.max_leads} onChange={(e) => set('max_leads', e.target.value)} />
        <Input label="Lead weight (1–10)" type="number" min={1} max={10} value={form.lead_weight} onChange={(e) => set('lead_weight', e.target.value)} />
      </div>

      <div className="mt-5 grid grid-cols-2 gap-4" data-testid="staff-extras">
        <div>
          <label className="block text-xs font-medium text-gray-600 mb-1">Designation</label>
          <div className="flex gap-2">
            <select className="input flex-1" value={extras.designation} onChange={(e) => setExtras({ ...extras, designation: e.target.value })}>
              <option value="">Select</option>
              {extras.designation && !designations.some((d) => d.name === extras.designation) && <option value={extras.designation}>{extras.designation}</option>}
              {designations.map((d) => <option key={d.id} value={d.name}>{d.name}</option>)}
            </select>
            <button type="button" onClick={addDesignation} className="px-3 rounded-lg bg-brand-600 text-white text-sm" title="Add a designation">+</button>
          </div>
        </div>
        <Input label="Languages spoken (comma separated)" placeholder="e.g. English, Malayalam" value={extras.languages} onChange={(e) => setExtras({ ...extras, languages: e.target.value })} />
        <Input label="Joining date" type="date" value={extras.joined_on} onChange={(e) => setExtras({ ...extras, joined_on: e.target.value })} />
        <div className="col-span-2">
          <label className="block text-xs font-medium text-gray-600 mb-1">Accessible users <span className="font-normal text-gray-400">— whose leads {editUser?.name ?? 'this person'} can also see (besides their own)</span></label>
          <div className="max-h-32 overflow-y-auto border border-gray-200 rounded-lg p-2 grid grid-cols-2 gap-x-3">
            {allStaff.filter((p) => p.id !== editUser?.id).map((p) => (
              <label key={p.id} className="flex items-center gap-1.5 text-sm py-0.5">
                <input type="checkbox" checked={extras.accessible.includes(p.id)} onChange={(e) => setExtras({ ...extras, accessible: e.target.checked ? [...extras.accessible, p.id] : extras.accessible.filter((x) => x !== p.id) })} /> {p.name}
              </label>
            ))}
            {allStaff.length === 0 && <span className="text-xs text-gray-400">No other staff yet.</span>}
          </div>
        </div>
      </div>

      <div className="mt-5"><StaffPersonalFields value={personal} onChange={setPersonal} /></div>

      <div className="mt-5" data-testid="staff-salary">
        <p className="text-sm font-semibold text-gray-800 mb-2">Salary</p>
        <div className="grid grid-cols-2 gap-4">
          <Input label="Monthly salary (₹)" type="number" min={0} value={pay.monthly_salary as any} onChange={(e) => setPay({ ...pay, monthly_salary: e.target.value })} />
          <Input label="Hourly rate (₹)" type="number" min={0} value={pay.hourly_rate as any} onChange={(e) => setPay({ ...pay, hourly_rate: e.target.value })} />
          <Input label="Applies from month" type="month" value={pay.effective_from} onChange={(e) => setPay({ ...pay, effective_from: e.target.value })} />
          <Input label="Note (optional)" placeholder="Increment, probation over…" value={pay.note} onChange={(e) => setPay({ ...pay, note: e.target.value })} />
          <div className="col-span-2 rounded-lg border border-gray-200 p-3 space-y-2">
            <p className="text-xs font-medium text-gray-600">Statutory deductions <span className="font-normal text-gray-400">— used by HR payroll and by Accounts payroll for this person</span></p>
            <div className="grid grid-cols-2 gap-3">
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={pay.pf_applicable} onChange={(e) => setPay({ ...pay, pf_applicable: e.target.checked })} /> Provident fund (PF)</label>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={pay.esi_applicable} onChange={(e) => setPay({ ...pay, esi_applicable: e.target.checked })} /> ESI</label>
              {pay.pf_applicable && <label className="flex items-center gap-2 text-sm col-span-2"><input type="checkbox" checked={pay.pf_cap_wage} onChange={(e) => setPay({ ...pay, pf_cap_wage: e.target.checked })} /> PF on wages up to the ₹15,000 ceiling only</label>}
              <Input label="Professional tax per month (₹)" type="number" min={0} value={pay.professional_tax as any} onChange={(e) => setPay({ ...pay, professional_tax: e.target.value })} />
              <Input label="Basic is … % of salary" type="number" min={1} max={100} value={pay.basic_percent as any} onChange={(e) => setPay({ ...pay, basic_percent: e.target.value })} />
            </div>
          </div>
        </div>
        <p className="text-[11px] text-gray-400 mt-1">Payroll for a month uses the salary that applies from that month. Every change is saved in the staff's Salary history.</p>
      </div>

      <div className="mt-5" data-testid="staff-documents">
        <p className="text-sm font-semibold text-gray-800 mb-2">Documents</p>
        {!editUser ? <p className="text-xs text-gray-400">Save the staff member first, then edit them to upload documents.</p> : (
          <>
            <div className="flex flex-wrap items-end gap-2">
              <div className="flex gap-1">
                <select className="input" value={docType} onChange={(e) => setDocType(e.target.value)}>{docTypes.map((t) => <option key={t.id} value={t.name}>{t.name}</option>)}</select>
                <button type="button" onClick={addDocType} className="px-2.5 rounded-lg bg-gray-100 text-sm" title="Add a document type">+</button>
              </div>
              <input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" onChange={(e) => setDocFile(e.target.files?.[0] ?? null)} className="text-xs" />
              <Button size="sm" onClick={addDocument} loading={docBusy} disabled={!docFile || !docType}>Upload</Button>
            </div>
            <ul className="mt-2 divide-y divide-gray-100 border border-gray-100 rounded-lg">
              {docs.length === 0 ? <li className="p-2 text-xs text-gray-400">No documents uploaded.</li> : docs.map((d) => (
                <li key={d.id} className="flex items-center gap-2 px-2 py-1.5 text-sm">
                  <span className="text-[10px] px-1.5 py-0.5 rounded bg-gray-100">{d.type}</span>
                  <a href={d.url} target="_blank" rel="noreferrer" className="flex-1 truncate text-brand-600 hover:underline">{d.title}</a>
                  <button type="button" className="text-xs text-red-500" onClick={async () => { try { const r = await staffExtrasApi.removeDocument(editUser.id, d.id); setDocs(r.data.data ?? []) } catch (e) { toast.error(getError(e)) } }}>Remove</button>
                </li>
              ))}
            </ul>
          </>
        )}
      </div>

      <div className="mt-5 rounded-lg bg-gray-50 border border-gray-200 p-3 text-xs text-gray-600" data-testid="access-moved">
        <p>
          <b>Access sections</b> follow the role
          {pickedRole?.access_main || (pickedRole?.access_subs ?? []).length
            ? <> ({[pickedRole?.access_main, ...(pickedRole?.access_subs ?? [])].filter(Boolean).map((k) => sectionLabel(k as string)?.label ?? k).join(', ')})</>
            : null}
          {' '}and change automatically when the role changes.
          {canManageAccess && editUser && <> To customise them, or set web / app access and screens, use <Link to={`/staff/access?staff=${pid(editUser.id)}`} className="text-brand-600 underline">Staff Access</Link>.</>}
          {canManageAccess && !editUser && ' After you create the account you land on Staff Access to set web / app access and screens.'}
        </p>
      </div>
    </Drawer>
    </>
  )
}
