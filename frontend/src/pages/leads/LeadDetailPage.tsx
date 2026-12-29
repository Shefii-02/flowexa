// One lead, on its own page — pipeline progress, activity feed, and a full edit form.
import { confirmDialog } from '@/lib/confirmDialog'
import { usePermission, useCurrentUser, useModule } from '@/store'
import { useCallback, useEffect, useState, type ReactNode } from 'react'
import LeadCallLog from './components/LeadCallLog'
import LeadFollowUps from './components/LeadFollowUps'
import LeadTimeline, { ViewToggle, useTimelineMode } from './components/LeadTimeline'
import ConversionModal from './components/ConversionModal'
import ContactMergePanel from './components/ContactMergePanel'
import LeadSourceChats from './components/LeadSourceChats'
import LeadReferrer from './components/LeadReferrer'
import LeadHandoverCard from './components/LeadHandoverCard'
import LeadReviewCard from '@/pages/reviews/LeadReviewCard'
import StaffRolesCard from './components/StaffRolesCard'
import LeadJourneyCard from './components/LeadJourneyCard'
import { useStageNote } from './components/StageReason'
import { CheckInButton, QuickMessageButton, QuotationButton } from './components/LeadFieldTools'
import { VoicePlayer, VoiceRecorder } from './components/VoiceNote'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { useDecodedParams as useParams } from '@/lib/publicId'
import { leadApi, leadCategoryApi, staffApi, contactApi, labelApi, leadActivityApi } from '@/api'
import { catalogApi } from '@/pages/wa-agent/catalog/api'
import { LeadChatCard, LeadChatDrawer } from './components/LeadChat'
import LeadInstallments from './components/LeadInstallments'
import LeadCampaigns from './components/LeadCampaigns'
import LeadCalendar from './components/LeadCalendar'
import SideDrawer from './components/SideDrawer'
import AssignStaffDrawer from './components/AssignStaffDrawer'
import { Button, ConfirmModal, Badge, Spinner, Modal } from '@/components/ui'
import { fmt, formatPhone, phoneLabel, getError, stageConfig, priorityConfig } from '@/utils'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import type { Lead, LeadStage } from '@/types'


const PALETTE = ['#2563eb', '#16a34a', '#f59e0b', '#dc2626', '#9333ea', '#0891b2', '#db2777', '#64748b']

const Field = ({ label, children, wide }: { label: string; children: ReactNode; wide?: boolean }) => (
  <div className={wide ? 'sm:col-span-2' : ''}><p className="text-[11px] uppercase tracking-wide text-gray-400">{label}</p><div className="mt-0.5 text-sm text-gray-800">{children}</div></div>
)
const Swatches = ({ value, onChange }: { value: string; onChange: (c: string) => void }) => (
  <div className="flex flex-wrap items-center gap-2 mt-1">
    {PALETTE.map((c) => (
      <button key={c} type="button" aria-label={c} onClick={() => onChange(c)}
        className={`h-7 w-7 rounded-full border-2 ${value === c ? 'border-gray-900' : 'border-transparent'}`} style={{ background: c }} />))}
    <input type="color" value={value} onChange={(e) => onChange(e.target.value)} className="h-7 w-9 cursor-pointer rounded border border-gray-200 bg-white p-0.5" title="Custom colour" />
  </div>
)


import { useLeadStages } from '@/hooks/useLeadStages'
import { CallIcon, WhatsAppIcon } from '@/components/ui/BrandIcons'
import WaLabelsCard from './components/WaLabelsCard'
import { useLeadRules } from '@/lib/useLeadRules'

const moveLine = (p: any) => `${p?.from_name ?? (p?.from ? `#${p.from}` : '—')} → ${p?.to_name ?? (p?.to ? `#${p.to}` : '—')}${p?.reason ? ` — ${String(p.reason).replace(/_/g, ' ')}` : ''}${p?.by_name ? ` (by ${p.by_name})` : ''}`

export default function LeadDetailPage() {
  const { keys: STAGES, stages: STAGE_ROWS } = useLeadStages()
  // stages of the "lost" kind (the built-in Lost plus any custom one) sit outside the forward pipeline
  const LOST_KEYS = ['lost', ...(STAGE_ROWS ?? []).filter((r) => r.type === 'lost').map((r) => r.key)]
  const { id } = useParams<{ id: string }>()
  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()   // the open tab lives in the URL (?tab=activity) so refresh, links and Back all work

  const canManage = usePermission('leads.manage')
  const me = useCurrentUser() as any
  const isAdminUser = canManage || ['owner', 'company_admin'].includes(me?.role?.name) || (me?.access_sections ?? []).includes('company_admin')   // may still change a CONFIRMED admission
  const [lead, setLead] = useState<Lead | null>(null)
  const [purchaseAmount, setPurchaseAmount] = useState<number | null>(null)   // what the customer paid at purchase (the first payment for installments)
  const [loading, setLoading] = useState(true)
  const [editing, setEditing] = useState(false)
  const [saving, setSaving] = useState(false)
  const [editForm, setEditForm] = useState({ priority: 'medium', category: '', notes: '', listing_id: '', sale_value: '' })
  const [stageUpdating, setStageUpdating] = useState(false)
  const [actionOn, setActionOn] = useState<Record<string, boolean>>({})   // Leads Settings → which Contact details buttons show (missing = on)
  useEffect(() => { api.get('/leads/contact-actions').then((r) => setActionOn(r.data.data ?? {})).catch(() => { }) }, [])
  const on = (k: string) => actionOn[k] !== false

  const [categories, setCategories] = useState<string[]>([])
  // Manage card: every category / label as a tappable chip, plus editable contact details
  const [catList, setCatList] = useState<{ id: number; name: string; color?: string }[]>([])
  const [labelList, setLabelList] = useState<{ id: number; name: string; color?: string }[]>([])
  const [chipBusy, setChipBusy] = useState(false)
  // "new category" / "new label" each open in their own drawer
  const [catDrawer, setCatDrawer] = useState(false)
  const [newCat, setNewCat] = useState({ name: '', color: PALETTE[0], description: '' })
  const [labelDrawer, setLabelDrawer] = useState(false)
  const [newLabel, setNewLabel] = useState({ name: '', color: PALETTE[1] })
  const [contactEditing, setContactEditing] = useState(false)
  const [chatMode, setChatMode] = useState<null | 'auto' | 'wachat' | 'inbox'>(null)   // which chat drawer is open (null = closed)
  const [assignOpen, setAssignOpen] = useState(false) // drawer with the staff list
  const [needsApproval, setNeedsApproval] = useState(false)   // does this company count only approved admissions? (the Approved / Awaiting chip only means something then)
  useEffect(() => { api.get('/leads/rules').then((r) => setNeedsApproval(!!r.data?.data?.count_approved_only)).catch(() => undefined) }, [])
  const [contactForm, setContactForm] = useState({ name: '', email: '', phone: '' })
  // the form starts with the contact's current number (a WhatsApp private id is not a number, so that one starts empty)
  const contactFormFor = (c?: Lead['contact'] | null) => ({ name: c?.name ?? '', email: c?.email ?? '', phone: c?.phone && c.phone_is_real !== false ? formatPhone(c.phone) : '' })
  const digits = (v?: string | null) => String(v ?? '').replace(/\D+/g, '')
  /** the typed number, only when it differs from the saved one — an untouched number is never re-sent */
  const phoneEdit = (c?: Lead['contact'] | null) => (digits(contactForm.phone) && digits(contactForm.phone) !== digits(c?.phone) ? contactForm.phone.trim() : '')
  const [contactSaving, setContactSaving] = useState(false)
  const [mergeOther, setMergeOther] = useState<number | null>(null)   // the existing contact that already has the number being entered
  const [listings, setListings] = useState<any[]>([])
  const [counsellors, setCounsellors] = useState<any[]>([])
  const canSeeStaff = usePermission('staff.view')   // the staff list is closed to people without it — asking anyway showed \"Access denied\"

  const [activityText, setActivityText] = useState('')
  const [actMode, setActMode] = useTimelineMode('activities')
  const [postingActivity, setPostingActivity] = useState(false)

  const [showAssign, setShowAssign] = useState(false)
  const [assignTo, setAssignTo] = useState('')
  const [assigning, setAssigning] = useState(false)

  const [showDelete, setShowDelete] = useState(false)
  const [deleteReason, setDeleteReason] = useState('')   // asked before a lead is deleted; kept and shown under Deleted Leads
  const [deleting, setDeleting] = useState(false)

  const load = () => {
    if (!id) return
    setLoading(true)
    leadApi.show(+id)
      .then((r) => {
        setLead(r.data.lead)
        setPurchaseAmount(r.data.purchase_amount ?? null)
        setEditForm({
          priority: r.data.lead.priority, category: r.data.lead.category ?? '', notes: r.data.lead.notes ?? '',
          listing_id: r.data.lead.listing_id ? String(r.data.lead.listing_id) : '',
          sale_value: r.data.lead.sale_value != null ? String(r.data.lead.sale_value) : '',
        })
      })
      .catch((e) => toast.error(getError(e)))
      .finally(() => setLoading(false))
  }

  useEffect(() => { load() }, [id]) // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    leadCategoryApi.list({ names_only: true, active_only: true }).then((r) => setCategories(r.data.categories ?? [])).catch(() => { })
    leadCategoryApi.list({ active_only: true }).then((r) => setCatList(r.data.categories ?? [])).catch(() => { })
    labelApi.list().then((r) => setLabelList(r.data?.labels ?? r.data?.data ?? r.data ?? [])).catch(() => { })
    catalogApi.list({ status: 'active', per_page: 100 }).then((r) => setListings(r.data.data ?? r.data ?? [])).catch(() => { })
    if (canSeeStaff) staffApi.performance().then((r) => setCounsellors(r.data.performance ?? [])).catch(() => { })
  }, [])

  const { askNote, noteModal } = useStageNote()
  // "Conversion details" step after a lead is marked converted: deal value, lead cost, and (optionally) straight on to the installment plan.
  // Edit drawer: categories are multi-select, and a converted lead also carries its lead cost
  const [editCats, setEditCats] = useState<string[]>([])
  const [editCost, setEditCost] = useState('')
  const rules = useLeadRules()
  const confirmedLock = !!lead && lead.stage === 'enrolled' && !!lead.verified_at && !isAdminUser   // confirmed: only an admin edits the conversion details
  const canEditConversion = !!lead && lead.stage === 'enrolled' && !confirmedLock
  const [fuTick, setFuTick] = useState(0)   // bumps when a call is logged, so the follow-up list re-reads
  const [moveTo, setMoveTo] = useState<LeadStage | null>(null)   // a tapped pipeline step: opens the popup to log the move
  const user = useCurrentUser()
  const hasFinance = useModule('finance')
  const canQuote = usePermission('accounts.manage') && hasFinance   // raising a quotation needs Accounts, and the Finance service in the plan
  const hasInstallments = useModule('installments')
  const hasWaCloud = useModule('wa_cloud')   // the shared inbox composer loads templates and numbers, which are WA Cloud
  const [callSignal, setCallSignal] = useState(0)   // bumps when "Phone call" is tapped, so the call log opens ready to fill
  const [conv, setConv] = useState<{ sale_value: string; cost: string } | null>(null)
  const handleStageChange = async (stage: LeadStage) => {
    if (!lead || lead.stage === stage) return
    const note = await askNote(lead.stage, stage)   // closing as lost / reopening asks for a note first
    if (note === null) return
    setStageUpdating(true)
    try {
      const { data } = await leadApi.update(lead.id, { stage, reason: note || undefined })
      setLead(data.lead)
      toast.success(`Stage → ${stageConfig[stage].label}`)
      if (stage === 'enrolled') {   // converted: capture what it was worth and what it cost while it's fresh
        setConv({ sale_value: data.lead.sale_value != null ? String(data.lead.sale_value) : '', cost: (data.lead as any).cost != null ? String((data.lead as any).cost) : '' })
      }
    } catch (e) { toast.error(getError(e)) }
    finally { setStageUpdating(false) }
  }

  useEffect(() => {
    if (editing && lead) { setContactForm(contactFormFor(lead.contact)); setEditCats(myCategories(lead)); setEditCost((lead as any).cost != null ? String((lead as any).cost) : '') }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [editing])

  const handleSave = async (thenInstallments = false) => {
    if (!lead) return
    if (lead.stage === 'enrolled' && rules.require_item_on_enroll && !editForm.listing_id) { toast.error('Choose the product / service for this converted lead.'); return }
    setSaving(true)
    try {
      // contact information (name / email / phone) is saved first — a phone already used by another contact opens the merge panel instead
      const c = lead.contact
      const contactChanged = !!c && (contactForm.name.trim() !== (c.name ?? '') || contactForm.email.trim() !== (c.email ?? '') || phoneEdit(c) !== '')
      if (c && contactChanged) {
        try {
          const phone = phoneEdit(c)
          await contactApi.update(c.id, { name: contactForm.name.trim() || null, email: contactForm.email.trim() || null, ...(phone ? { phone } : {}) })
        } catch (e) {
          const d = (e as { response?: { data?: { error_code?: string; other_contact_id?: number; other_deleted?: boolean } } })?.response?.data
          if (d?.error_code === 'phone_taken' && d.other_contact_id && !d.other_deleted) setMergeOther(d.other_contact_id)
          toast.error(getError(e)); setSaving(false); return
        }
      }
      const { category: _unused, ...rest } = editForm   // categories are saved below (several, first = primary)
      const { data } = await leadApi.update(lead.id, { ...rest, listing_id: editForm.listing_id || null, sale_value: editForm.sale_value || null })
      let next = data.lead as Lead
      const before = myCategories(lead)
      if (editCats.join('|') !== before.join('|')) {
        const r2 = await leadApi.setCategories(lead.id, editCats)
        next = { ...next, category: r2.data.category ?? editCats[0] ?? null, categories: r2.data.categories ?? editCats } as Lead
      }
      if (lead.stage === 'enrolled' && editCost !== (((lead as any).cost ?? '') === '' ? '' : String((lead as any).cost))) {
        await leadActivityApi.setCost(lead.id, editCost === '' ? null : Number(editCost))
        next = { ...next, cost: editCost === '' ? null : editCost } as any
      }
      setLead(next)
      toast.success('Lead updated.')
      setEditing(false)
      if (contactChanged) load()   // the phone may have changed (and with it "is this a real number")
      if (thenInstallments) setParams({ tab: 'installments' }, { replace: true })
    } catch (e) { toast.error(getError(e)) }
    finally { setSaving(false) }
  }

  const handleAddActivity = async () => {
    if (!lead || !activityText.trim()) return
    setPostingActivity(true)
    try {
      await leadApi.addNote(lead.id, activityText.trim())
      setActivityText('')
      toast.success('Activity added.')
      load()
    } catch (e) { toast.error(getError(e)) }
    finally { setPostingActivity(false) }
  }

  // Tap a staff member in the Assign drawer → the lead goes to them (a switch, if it already had someone)
  const handleAssign = async (staffId: number | string) => {
    if (!lead) return
    setAssigning(true); setAssignTo(String(staffId))
    try {
      await leadApi.assign(lead.id, +staffId)
      const who = counsellors.find((c) => String(c.id) === String(staffId))?.name
      toast.success(lead.assigned_to?.name ? `Switched to ${who ?? 'the new staff member'}.` : `Assigned to ${who ?? 'staff member'}.`)
      setAssignOpen(false); setAssignTo(''); load()
    } catch (e) { toast.error(getError(e)) }
    finally { setAssigning(false); setAssignTo('') }
  }

  // Lead categories: a lead can have several — tap one to add it, tap it again to remove it (the first one is the primary)
  const myCategories = (l: Lead): string[] => (l.categories?.length ? l.categories : l.category ? [l.category] : [])
  const saveCategories = async (names: string[]) => {
    if (!lead) return
    setChipBusy(true)
    try {
      const r = await leadApi.setCategories(lead.id, names)
      setLead({ ...lead, category: r.data.category ?? null, categories: r.data.categories ?? names } as Lead)
      setEditForm((f) => ({ ...f, category: r.data.category ?? '' }))
    } catch (e) { toast.error(getError(e)) }
    finally { setChipBusy(false) }
  }
  const toggleCategory = (name: string) => {
    if (!lead) return
    const cur = myCategories(lead)
    void saveCategories(cur.includes(name) ? cur.filter((c) => c !== name) : [...cur, name])
  }
  const createCategory = async () => {
    const name = newCat.name.trim()
    if (!name || !lead) return
    setChipBusy(true)
    try {
      const r = await leadCategoryApi.create({ name, color: newCat.color, description: newCat.description.trim() || undefined })
      if (r.data?.category) setCatList((cs) => [...cs, r.data.category])
      setCategories((cs) => [...cs, name])
      const r2 = await leadApi.setCategories(lead.id, [...myCategories(lead), name])
      setLead({ ...lead, category: r2.data.category ?? name, categories: r2.data.categories ?? [name] } as Lead)
      setEditForm((f) => ({ ...f, category: r2.data.category ?? name }))
      setNewCat({ name: '', color: PALETTE[0], description: '' }); setCatDrawer(false)
      toast.success(`Category “${name}” created and added to this lead.`)
    } catch (e) { toast.error(getError(e)) }
    finally { setChipBusy(false) }
  }
  const createLabel = async () => {
    const name = newLabel.name.trim()
    if (!name || !lead?.contact) return
    setChipBusy(true)
    try {
      const r = await labelApi.create({ name, color: newLabel.color })
      const created = r.data?.label ?? r.data?.data ?? r.data
      const full = created?.id ? created : (await labelApi.list().then((x) => (x.data?.labels ?? x.data?.data ?? x.data ?? []) as any[])).find((l) => l.name === name)
      if (full?.id) {
        setLabelList((ls) => (ls.some((l) => l.id === full.id) ? ls : [...ls, full]))
        const next = [...(lead.contact.labels ?? []).map((l) => l.id), full.id]
        const sync = await contactApi.syncLabels(lead.contact.id, next)
        setLead({ ...lead, contact: { ...lead.contact, labels: sync.data?.contact?.labels ?? [...(lead.contact.labels ?? []), full] } } as Lead)
      }
      setNewLabel({ name: '', color: PALETTE[1] }); setLabelDrawer(false)
      toast.success(`Label “${name}” created and added.`)
    } catch (e) { toast.error(getError(e)) }
    finally { setChipBusy(false) }
  }
  // Labels belong to the contact: tap to add, tap again to remove
  const toggleLabel = async (labelId: number) => {
    if (!lead?.contact) return
    const current = (lead.contact.labels ?? []).map((l) => l.id)
    const next = current.includes(labelId) ? current.filter((x) => x !== labelId) : [...current, labelId]
    setChipBusy(true)
    try {
      const r = await contactApi.syncLabels(lead.contact.id, next)
      const fresh = r.data?.contact?.labels ?? labelList.filter((l) => next.includes(l.id))
      setLead({ ...lead, contact: { ...lead.contact, labels: fresh } } as Lead)
    } catch (e) { toast.error(getError(e)) }
    finally { setChipBusy(false) }
  }
  // WhatsApp Chat leads (or a contact with no real number) read their chat live from the chat gateway by chat id
  const waFirst = !!lead && (lead.source === 'wa_chat' || lead.contact?.phone_is_real === false)
  // The server already saved the number (at lead creation, hourly, or just now on opening) — this only announces it and refreshes the page.
  const fillRealNumber = useCallback((phone: string, merged?: boolean) => {
    if (!merged) toast.success(`Real number found: ${formatPhone(phone)} — saved on the contact.`)   // a merge announces itself in the chat hook
    load()
  }, []) // eslint-disable-line react-hooks/exhaustive-deps

  const saveContact = async () => {
    if (!lead?.contact) return
    setContactSaving(true)
    try {
      const phone = phoneEdit(lead.contact)
      await contactApi.update(lead.contact.id, { name: contactForm.name.trim() || null, email: contactForm.email.trim() || null, ...(phone ? { phone } : {}) })
      setContactEditing(false); toast.success('Contact updated.')
      load()   // the phone may have changed (and with it "is this a real number")
    } catch (e) {
      // that number belongs to another contact → show both side by side so staff choose (merge, or write a different number)
      const d = (e as { response?: { data?: { error_code?: string; other_contact_id?: number; other_deleted?: boolean } } })?.response?.data
      if (d?.error_code === 'phone_taken' && d.other_contact_id && !d.other_deleted) setMergeOther(d.other_contact_id)
      else toast.error(getError(e))
    }
    finally { setContactSaving(false) }
  }

  const handleDelete = async () => {
    if (!lead) return
    setDeleting(true)
    try {
      try { await leadApi.delete(lead.id, deleteReason.trim()) }
      catch (e: any) {
        // money still owed: the server asks first; only an explicit yes deletes it
        if (e?.response?.data?.error_code !== 'unpaid_installments' || !(await confirmDialog(e.response.data.message))) throw e
        await leadApi.delete(lead.id, deleteReason.trim(), true)
      }
      toast.success('Lead deleted.')
      navigate('/crm/leads')
    } catch (e) { if ((e as any)?.response?.data?.error_code !== 'unpaid_installments') toast.error(getError(e)) }
    finally { setDeleting(false) }
  }

  const eventLine = (e: NonNullable<Lead['events']>[number]): React.ReactNode => {
    switch (e.event) {
      case 'voice_note': return <VoicePlayer leadId={lead!.id} eventId={e.id} seconds={Number(e.payload?.seconds) || undefined} />
      case 'note_added': return String(e.payload?.content ?? '')
      case 'stage_changed': return `Stage: ${stageConfig[e.payload?.from as LeadStage]?.label ?? e.payload?.from} → ${stageConfig[e.payload?.to as LeadStage]?.label ?? e.payload?.to}`
      case 'assigned': return e.payload?.to ? `Assigned ${moveLine(e.payload)}` : 'Assigned (unassigned)'
      case 'switch_requested': return `Switch requested ${moveLine(e.payload)}`
      case 'switch_approved': return `Switched ${moveLine(e.payload)}${e.payload?.note ? ` · note: ${e.payload.note}` : ''}`
      case 'switch_rejected': return `Switch rejected ${moveLine(e.payload)}${e.payload?.note ? ` · note: ${e.payload.note}` : ''}`
      case 'switch_withdrawn': return `Switch request withdrawn ${moveLine(e.payload)}`
      case 'handover_rolled_back': return `Transfer rolled back ${moveLine(e.payload)}`
      case 'repeat_enquiry': return `New request from the same customer via ${e.payload?.where ?? e.payload?.channel ?? 'another channel'}${e.payload?.first_source ? ` (first came via ${String(e.payload.first_source).replace(/_/g, ' ')})` : ''} — kept on this lead`
      case 'reassigned_bulk': return 'Switched to another employee (bulk)'
      case 'handover_temporary': return `Covered temporarily until ${e.payload?.until ?? '—'}${e.payload?.tasks ? ` · ${e.payload.tasks} follow-up(s) handed over` : ''}`
      case 'handover_permanent': return `Transferred ${moveLine(e.payload)}${e.payload?.tasks ? ` · ${e.payload.tasks} follow-up(s) handed over` : ''}`
      case 'handover_recalled': return `Cover ended — handed back ${moveLine(e.payload)}${e.payload?.auto ? ' (automatically)' : ''}`
      case 'handover_extended': return `Cover extended until ${e.payload?.until ?? '—'}`
      case 'handover_ended': return `Cover ended — ${e.payload?.result ?? 'nothing to hand back'}`
      // Assignment engine — routing, accept/decline, timeout, transfer, AI hand-off.
      case 'lead_assigned': return `Routed to ${e.payload?.staff_name ?? 'a staff member'} for a response`
      case 'lead_assignment_accepted': return `${e.payload?.staff_name ?? 'Staff'} accepted this lead`
      case 'lead_assignment_declined': return `${e.payload?.staff_name ?? 'Staff'} declined — offering it to another team member`
      case 'lead_assignment_timeout': return `${e.payload?.staff_name ?? 'Staff'} didn't respond in time (${e.payload?.timeout_seconds ?? '?'}s) — offering it to another team member`
      case 'lead_assignment_transferred': return `Transferred from ${e.payload?.from_staff_name ?? '—'} to ${e.payload?.to_staff_name ?? '—'}${e.payload?.reason ? ` — ${e.payload.reason}` : ''}`
      case 'lead_assignment_completed': return 'Marked as completed/converted'
      case 'lead_assignment_restored': return e.payload?.from === 'transfer' ? `Transfer undone — back to ${e.payload?.to_staff_name ?? 'the previous staff member'}` : 'Completion undone — lead is open again'
      case 'lead_recalled': return e.payload?.reason === 'auto_reassign' ? 'Taken back and re-assigned by auto assign' : 'Recalled — unassigned again'
      case 'call_logged': case 'message_logged': case 'whatsapp_logged': case 'email_logged': case 'note_logged': case 'meeting_logged': case 'visit_logged': case 'other_logged': {
        const kind = e.event.replace('_logged', '')
        return `${kind[0].toUpperCase()}${kind.slice(1)} logged${e.payload?.first ? ' (new-lead call)' : ''}${e.payload?.outcome ? ` — ${String(e.payload.outcome).replace('_', ' ')}` : ''}${e.payload?.notes ? `: ${e.payload.notes}` : ''}`
      }
      case 'category_changed': { const f = [e.payload?.from].flat().filter(Boolean).join(', '); const t = [e.payload?.to].flat().filter(Boolean).join(', '); return t ? `Categories: ${f || 'none'} → ${t}` : `Categories removed${f ? ` (was ${f})` : ''}` }
      case 'lead_verified': return 'Verified (approved)'
      case 'lead_verification_revoked': return 'Verification removed'
      case 'lead_ai_handoff': return `Handed to the AI agent${e.payload?.reason ? ` — ${e.payload.reason}` : ''}`
      case 'lead_sla_breached': return `Reply SLA breached (${e.payload?.sla_minutes ?? '?'} min) — AI agent engaged`
      default: return null
    }
  }

  if (loading) return <div className="flex justify-center py-12"><Spinner size="lg" /></div>
  if (!lead) return <p className="text-sm text-gray-400">Lead not found.</p>

  const selectedLabels = lead.contact?.labels ?? []
  const availableLabels = labelList.filter((l) => !selectedLabels.some((x) => x.id === l.id))
  const initial = (lead.contact?.name || lead.contact?.phone || '?').trim().charAt(0).toUpperCase()
  const showInstallments = lead.stage === 'enrolled' || !!lead.sale_value
  const detailTabs = [
    { id: 'pipeline', icon: '👤', label: 'Contact & pipeline' },
    // { id: 'info', icon: '📋', label: 'Lead information' },
    { id: 'chat', icon: '💬', label: 'Chat' },
    { id: 'referred', icon: '🤝', label: 'Referred by' },
    { id: 'staff', icon: '🧑‍💼', label: 'Assigned staff' },
    { id: 'organize', icon: '🏷️', label: 'Category & labels' },
    { id: 'calendar', icon: '📅', label: 'Calendar' },
    { id: 'campaigns', icon: '📣', label: 'Campaigns' },
    ...(showInstallments ? [{ id: 'installments', icon: '💳', label: 'Installments' }] : []),
  ]
  const tab = detailTabs.find((t) => t.id === params.get('tab'))?.id ?? 'pipeline'
  const sub = (['main', 'activity'] as const).find((k) => k === params.get('sub')) ?? 'main'
  const setSub = (k: 'main' | 'activity') => { const next = new URLSearchParams(params); if (k === 'main') next.delete('sub'); else next.set('sub', k); setParams(next, { replace: true }) }
  const setTab = (id: string) => setParams(id === 'pipeline' ? {} : { tab: id }, { replace: true })
  return (
    <div className="space-y-5 ">
      <Link to="/crm/leads" className="text-xs text-gray-400 hover:underline">← All leads</Link>

      {/* Header */}
      <div className="card p-5 flex flex-wrap items-center gap-4">
        <span className="w-14 h-14 rounded-2xl bg-brand-100 text-brand-700 flex items-center justify-center text-xl font-bold">{initial}</span>
        <div className="min-w-0 flex-1">
          <h1 className="text-xl font-semibold text-gray-900 truncate">
            <button type="button" aria-label={(lead as any).starred ? 'Unstar lead' : 'Star lead'} aria-pressed={!!(lead as any).starred} title={(lead as any).starred ? 'Starred — click to unstar' : 'Click to star this lead'}
              onClick={async () => { const next = !(lead as any).starred; setLead({ ...lead, starred: next } as Lead); try { await leadApi.star(lead.id, next) } catch (e) { setLead({ ...lead, starred: !next } as Lead); toast.error(getError(e)) } }}
              className={`mr-1.5 text-2xl leading-none align-middle transition-transform hover:scale-125 ${(lead as any).starred ? 'text-amber-500' : 'text-gray-300 hover:text-amber-400'}`}>{(lead as any).starred ? '★' : '☆'}</button>
            {lead.contact?.name || 'Unnamed contact'}
          </h1>
          <p className="text-sm text-gray-500 font-mono">{phoneLabel(lead.contact)}{lead.contact?.email ? ` · ${lead.contact.email}` : ''}</p>
          <div className="mt-2 flex flex-wrap items-center gap-1.5">
            <span className={`badge ${stageConfig[lead.stage].badge}`}>{stageConfig[lead.stage].label}</span>
            {lead.stage === 'enrolled' && needsApproval && (lead.verified_at
              ? <span className="badge badge-green" title="Approved — counts toward the target and incentive">✔ Approved</span>
              : <span className="badge badge-yellow" title="Counts toward the target and incentive once it is approved">⏳ Awaiting approval</span>)}
            {lead.verification_rejected_at && !lead.verified_at && lead.stage !== 'enrolled' && (
              <span className="badge badge-red" title={lead.verification_reject_reason ?? ''}>↩ Sent back{lead.verification_reject_reason ? `: ${lead.verification_reject_reason}` : ''}</span>)}
            <span className={`badge ${priorityConfig[lead.priority].badge}`}>{priorityConfig[lead.priority].label} priority</span>
            {lead.listing?.title ? <span className="badge bg-indigo-50 text-indigo-700" title="Product / service enquired">🎓 {lead.listing.title}</span> : <button type="button" onClick={() => setEditing(true)} className="badge bg-amber-50 text-amber-700 hover:bg-amber-100">+ Add product / service</button>}
            {myCategories(lead).map((c) => <Badge key={c} variant="gray">{c}</Badge>)}
            {lead.source && <Badge variant="gray">{lead.source_label ?? lead.source}</Badge>}
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant="secondary" onClick={() => setAssignOpen(true)}>{lead.assigned_to?.name ? '👤 Switch staff' : '👤 Assign'}</Button>
          <Button onClick={() => setEditing(true)}>✎ Edit lead</Button>
          <Button variant="danger" onClick={() => setShowDelete(true)}>Delete</Button>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex gap-1 overflow-x-auto border-b border-gray-200" role="tablist">
        {detailTabs.map((t) => (
          <button key={t.id} role="tab" aria-selected={tab === t.id} onClick={() => setTab(t.id)}
            className={`px-4 py-2.5 text-sm -mb-px border-b-2 whitespace-nowrap ${tab === t.id ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>
            <span className="mr-1.5">{t.icon}</span>{t.label}
          </button>
        ))}
      </div>

      {/* Contact details & Pipeline: who they are, where the lead is, and everything logged on it */}
      {tab === 'pipeline' && (
        <div className="space-y-5">
          {/* inner tabs — the first tab held too much at once */}
          {/* <div className="flex flex-wrap gap-2" role="tablist" aria-label="Contact and pipeline">
            {([['main', '👤 Contact, pipeline & follow-ups'], ['activity', `📝 Lead activities${(lead.events?.length ?? 0) > 0 ? ` (${lead.events!.filter((e) => eventLine(e) !== null).length})` : ''}`]] as const).map(([k, label]) => (
              <button key={k} role="tab" aria-selected={sub === k} onClick={() => setSub(k)}
                className={`rounded-full border px-3.5 py-1.5 text-sm transition-colors ${sub === k ? 'border-brand-600 font-semibold text-gray-900' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}
                style={sub === k ? { borderWidth: 1.5 } : undefined}>{label}</button>
            ))}
          </div> */}
          {/* {sub === 'main' && (<> */}
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
            <div className="card p-5">
              <div className="max-w-3xl">
                {/* Lead information (read-only — "Edit lead" opens the drawer) */}
                <div className="card p-5">
                  <div className="flex items-center justify-between mb-3">
                    <p className="text-sm font-semibold text-gray-800">Lead information</p>
                    <button className="text-xs text-brand-600 hover:underline" onClick={() => setEditing(true)}>Edit</button>
                  </div>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3">
                    {lead.contact && (
                      <div className="sm:col-span-2 rounded-lg bg-gray-50 p-3">
                        <div className="flex items-center justify-between mb-2">
                          <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">Contact information</p>
                          <button className="text-xs text-brand-600 hover:underline"
                            onClick={() => { setContactForm(contactFormFor(lead.contact)); setContactEditing(true) }}>Edit</button>
                        </div>
                        <div className="grid1 grid-cols-1 sm:grid-cols-3 gap-3">
                          <Field label="Name">{lead.contact.name || '—'}</Field>
                          <Field label="Phone"><span className="font-mono">{phoneLabel(lead.contact)}</span></Field>
                          <Field label="Email">{lead.contact.email || '—'}</Field>
                        </div>
                      </div>
                    )}
                    <Field label="Source">{lead.source ? (lead.source_label ?? lead.source) : '—'}</Field>
                    <Field label="Origin">{lead.origin_label ?? '—'}</Field>
                    <Field label="Priority"><span className={`badge ${priorityConfig[lead.priority].badge}`}>{priorityConfig[lead.priority].label}</span></Field>
                    <Field label="Categories">{myCategories(lead).join(', ') || '—'}</Field>
                    <Field label="Assigned to">{lead.assigned_to?.name || 'Unassigned'}</Field>
                    <Field label="Created">{fmt.date(lead.created_at)}</Field>
                    <Field label="Product / service">{lead.listing?.title || '—'}</Field>
                    {rules.show_deal_value && <Field label="Deal value (product cost)">{lead.sale_value != null ? fmt.currency(lead.sale_value) : '—'}</Field>}
                    {lead.stage === 'enrolled' && rules.show_purchase_amount && <Field label="Purchase amount (paid at purchase)">{purchaseAmount != null ? fmt.currency(purchaseAmount) : <span className="text-gray-400">nothing paid yet</span>}</Field>}
                    {lead.stage === 'enrolled' && (
                      <Field label="Conversion" wide>
                        {canEditConversion
                          ? <button type="button" className="text-sm text-brand-600 hover:underline" onClick={() => setConv({ sale_value: lead.sale_value != null ? String(lead.sale_value) : '', cost: (lead as any).cost != null ? String((lead as any).cost) : '' })}>✏️ Edit conversion details{lead.verified_at ? ' (admin)' : ' — while confirmation is pending'}</button>
                          : <span className="text-xs text-gray-500">🔒 Confirmed — only an admin can edit the product, deal value or lead cost.</span>}
                      </Field>
                    )}
                    {lead.sale && <Field label="Sale recorded" wide><span className="text-green-600">✓ {fmt.currency(lead.sale.amount)} on {lead.sale.sold_at ? fmt.date(lead.sale.sold_at) : '—'}</span></Field>}
                    {lead.notes && <Field label="Notes" wide><span className="text-gray-600 whitespace-pre-wrap">{lead.notes}</span></Field>}
                  </div>
                </div>

              </div>
              {/* <div className="flex items-center justify-between mb-3">
                  <p className="text-sm font-semibold text-gray-800">Contact details</p>
                  {lead.contact && (
                    <button className="text-xs text-brand-600 hover:underline"
                      onClick={() => { setContactForm(contactFormFor(lead.contact)); setContactEditing(true) }}>Edit</button>
                  )}
                </div>
                <div className="space-y-2.5">
                  <Field label="Name">{lead.contact?.name || '—'}</Field>
                  <Field label="Phone"><span className="font-mono">{phoneLabel(lead.contact)}</span></Field>
                  <Field label="Email">{lead.contact?.email || '—'}</Field>
                </div> */}
              {lead.contact?.phone && (() => {
                const hidden = lead.contact?.phone_is_real === false   // a WhatsApp privacy id, not a dialable number
                const off = 'flex cursor-not-allowed items-center justify-center gap-1.5 rounded-lg border border-gray-100 bg-gray-50 px-2 py-2 text-xs font-medium text-gray-300'
                return (
                  <div className="mt-4 border-t border-gray-100 pt-4">
                    {hidden && (
                      <p className="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        WhatsApp is hiding this customer's real number, so calling and the shared inbox can't work yet. Chat with them in <b>WA Chat</b>, or{' '}
                        <button type="button" className="font-medium underline" onClick={() => { setContactForm(contactFormFor(lead.contact)); setContactEditing(true) }}>add their real number</button>.
                      </p>
                    )}
                    <div className="grid grid-cols-2 gap-2 [&>*:last-child:nth-child(odd)]:col-span-2">
                      {on('phone_call') && (hidden
                        ? <button type="button" disabled title="Needs the customer's real number" className={off}><CallIcon size={16} className="opacity-50" /> Phone call</button>
                        : <a href={`tel:+${String(lead.contact.phone).replace(/\D+/g, '')}`} className="flex items-center justify-center gap-1.5 rounded-lg border border-gray-200 px-2 py-2 text-xs font-medium text-gray-700 hover:bg-gray-50"><CallIcon size={16} /> Phone call</a>)}
                      {on('ivr_call') && <button type="button" disabled title="IVR calling is not available yet" className={off}>☎️ IVR call</button>}
                      {on('quick_message') && !hidden && <QuickMessageButton leadId={lead.id} phone={String(lead.contact.phone)} name={lead.contact.name || ''} staff={user?.name} company={user?.company?.name} onDone={() => void load()} />}
                      {on('check_in') && <CheckInButton leadId={lead.id} onDone={() => void load()} />}
                      {on('quotation') && canQuote && <QuotationButton leadId={lead.id} />}
                      {on('wa_chat') && <button type="button" onClick={() => setChatMode('wachat')} className="flex items-center justify-center gap-1.5 rounded-lg border border-green-200 bg-green-50 px-2 py-2 text-xs font-medium text-green-800 hover:bg-green-100"><WhatsAppIcon size={16} /> WA Chat</button>}
                      {on('wa_inbox') && hasWaCloud && (hidden
                        ? <button type="button" disabled title="Needs the customer's real number" className={off}>📥 WA shared inbox</button>
                        : <button type="button" onClick={() => setChatMode('inbox')} className="flex items-center justify-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-2 py-2 text-xs font-medium text-blue-800 hover:bg-blue-100">📥 WA shared inbox</button>)}
                    </div>
                  </div>
                )
              })()}
            </div>
            <div className="space-y-5 min-w-0">   {/* right column: Pipeline, then Log a call — fills the space beside the tall Contact card */}
              <div className="card p-5">
                <p className="text-sm font-semibold text-gray-800 mb-4">Pipeline</p>
                {LOST_KEYS.includes(lead.stage) ? (
                  <div className="space-y-2">
                    <div className="flex items-center gap-3">
                      <Badge variant="red" className="text-sm px-3 py-1">{stageConfig[lead.stage]?.label ?? 'Lost'}</Badge>
                      {lead.lost_at && <span className="text-xs text-gray-400">{fmt.date(lead.lost_at)}</span>}
                      <button disabled={stageUpdating} onClick={() => handleStageChange('new')} className="text-xs text-brand-600 hover:underline">Reopen as New</button>
                    </div>
                    {/* why it was closed: the reason type picked, then the note written when it was marked lost */}
                    <div className="rounded-lg border border-red-100 bg-red-50 px-3 py-2 text-sm text-red-900" data-testid="lost-reason">
                      <p className="text-[11px] font-semibold uppercase tracking-wide text-red-400">Reason</p>
                      {lead.lost_reason_category && <span className="mr-2 inline-block rounded-full bg-white px-2 py-0.5 text-xs font-medium text-red-700 border border-red-200 capitalize">{String(lead.lost_reason_category).replace(/_/g, ' ')}</span>}
                      <span className="whitespace-pre-wrap">{lead.close_reason || (lead.lost_reason_category ? '' : 'No reason was recorded.')}</span>
                    </div>
                  </div>
                ) : (
                  <div className="flex items-center">
                    {(() => {
                      const open = STAGES.filter((s) => !LOST_KEYS.includes(s)); const forward = open.includes(lead.stage) ? open : [...open, lead.stage]; /* a stage not in the list yet (still loading) is shown as the active step, never "no step" */ const currentIdx = forward.indexOf(lead.stage); return forward.map((s, i) => {
                        const done = i < currentIdx
                        const current = s === lead.stage
                        return (
                          <div key={s} className="flex items-center flex-1 last:flex-none">
                            <button disabled={stageUpdating} onClick={() => !current && setMoveTo(s)} className="flex flex-col items-center gap-1.5 group">
                              <span className={`w-8 h-8 rounded-full flex items-center justify-center text-xs font-semibold transition-colors ${current ? 'bg-brand-500 text-white' : done ? 'bg-brand-100 text-brand-600' : 'bg-gray-100 text-gray-400 group-hover:bg-gray-200'
                                }`}>{done ? '✓' : i + 1}</span>
                              <span className={`text-xs whitespace-nowrap ${current ? 'font-semibold text-gray-900' : 'text-gray-400'}`}>{stageConfig[s]?.label ?? s}</span>
                            </button>
                            {i < forward.length - 1 && <div className={`h-0.5 flex-1 mx-2 ${done ? 'bg-brand-200' : 'bg-gray-100'}`} />}
                          </div>
                        )
                      })
                    })()}
                    <button disabled={stageUpdating} onClick={() => setMoveTo('lost')}
                      className="ml-4 text-xs text-red-400 hover:text-red-600 hover:underline whitespace-nowrap">Mark as Lost</button>
                  </div>
                )}
              </div>
              <LeadCallLog leadId={lead.id} cost={(lead as any).cost} onChanged={() => { void load(); setFuTick((n) => n + 1) }} callSignal={callSignal} />
            </div>
            {/* //activity */}
            <div className="card p-5">
              <div className="flex items-center justify-between mb-3">
                <p className="text-sm font-semibold text-gray-800">Lead activities</p>
                <ViewToggle mode={actMode} onChange={setActMode} />
              </div>
              <div className="flex gap-2 mb-4">
                <input className="input flex-1" placeholder="Log a call, meeting, or note…" value={activityText}
                  onChange={(e) => setActivityText(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && handleAddActivity()} />
                <VoiceRecorder leadId={lead.id} onSaved={() => void load()} />
                <Button onClick={handleAddActivity} loading={postingActivity} disabled={!activityText.trim()}>Add</Button>
              </div>
              <div className="max-h-[32rem] overflow-y-auto pr-1">
                <LeadTimeline mode={actMode} variant="activity" empty="No activity recorded yet." items={(lead.events ?? []).flatMap((e) => {
                  const line = eventLine(e)
                  return line === null ? [] : [{ id: e.id, at: e.created_at, who: e.user, title: line }]
                })} />
              </div>
            </div>
          </div>
          {/* the lead's follow-up beneath */}
          <LeadFollowUps leadId={lead.id} assignedTo={(lead as any).assigned_to} closed={['enrolled', 'lost'].includes(lead.stage)} reloadKey={fuTick} onChanged={() => void load()} />
          {/* </>)} */}
          {/* {sub === 'activity' && (
            <div className="max-w-3xl">

            </div>
          )} */}
        </div>
      )}

      {/* {tab === 'info' && (
        <></>
      )} */}

      {tab === 'chat' && (
        <div className="max-w-4xl space-y-5">
          {/* one card per channel, the lead's own source first; each opens its conversation in a drawer (WhatsApp → the WhatsApp chat drawer below) */}
          <LeadSourceChats leadId={lead.id} source={lead.source} nodes={lead.contact?.phone ? {
            wa_chat: <LeadChatCard mode="wachat" primary={lead.source === 'wa_chat'} contactId={lead.contact.id} phone={lead.contact.phone} name={lead.contact.name} onOpen={() => setChatMode('wachat')} leadId={lead.id} waFirst={waFirst} onNumberFound={fillRealNumber} onReviewConflict={(id) => setMergeOther(id)} />,
            wa_cloud: hasWaCloud ? <LeadChatCard mode="inbox" primary={lead.source === 'whatsapp_cloud'} contactId={lead.contact.id} phone={lead.contact.phone} name={lead.contact.name} onOpen={() => setChatMode('inbox')} leadId={lead.id} waFirst={false} /> : undefined,
          } : {}} />
        </div>
      )}

      {tab === 'referred' && (
        <div className="max-w-3xl">
          <LeadReferrer lead={lead} canEdit={canManage} onChanged={load} />

        </div>
      )}

      {tab === 'staff' && (
        <div className="max-w-5xl">
          <div className="grid grid-cols-1 md:grid-cols-2 gap-3 items-start">
            {/* left column: Assigned staff · review · hand-over */}
            <div className="space-y-3 min-w-0">
              <div className="card p-5">
                <p className="text-sm font-semibold text-gray-800 mb-3">Assigned staff</p>
                {lead.assigned_to?.name ? (
                  <div className="flex items-center gap-3 mb-3">
                    <span className="w-9 h-9 rounded-full bg-brand-100 text-brand-700 flex items-center justify-center text-sm font-semibold">{lead.assigned_to.name.trim().charAt(0).toUpperCase()}</span>
                    <span className="min-w-0">
                      <span className="block text-sm font-medium text-gray-900 truncate">{lead.assigned_to.name}</span>
                      {lead.assigned_at && <span className="block text-[11px] text-gray-400">since {fmt.date(lead.assigned_at as any)}</span>}
                    </span>
                  </div>
                ) : <p className="text-sm text-gray-400 mb-3">Not assigned to anyone yet</p>}
                <Button variant="secondary" className="w-full justify-center" onClick={() => setAssignOpen(true)}>{lead.assigned_to?.name ? 'Switch to another staff' : 'Assign staff'}</Button>
              </div>
              {lead.stage === 'enrolled' && <LeadReviewCard leadId={lead.id} />}
              <LeadHandoverCard leadId={lead.id} closed={['enrolled', 'lost'].includes(lead.stage)} canManage={canManage && canSeeStaff} staff={counsellors} onChanged={load} />
            </div>

            {/* right column: the journey · staff & roles */}
            <div className="space-y-3 min-w-0">
              {/* Who owned it, who has it now, and every cover / transfer */}
              <LeadJourneyCard leadId={lead.id} canManage={canManage && canSeeStaff} refreshKey={lead.assigned_to?.id} onChanged={load} />
              <StaffRolesCard leadId={lead.id} canManage={canManage && canSeeStaff} staff={counsellors} onChanged={load} />
            </div>
          </div>
        </div>
      )}

      {tab === 'organize' && (
        <div className="grid grid-cols-1 md:grid-cols-3 xl:grid-cols-3 gap-5 items-start">
          {/* Lead category — pick one */}
          <div className="card p-5">
            <div className="flex items-center justify-between mb-1">
              <p className="text-sm font-semibold text-gray-800">Lead category</p>
              <button className="text-xs text-brand-600 hover:underline" onClick={() => setCatDrawer(true)}>+ New category</button>
            </div>
            <p className="text-[11px] text-gray-400 mb-3">Choose as many as fit. Tap one again to take it off. The first is the primary category.</p>
            <div className="flex flex-wrap gap-1.5">
              {catList.map((c) => {
                const on = myCategories(lead).includes(c.name)
                const col = c.color ?? '#6b7280'
                return (
                  <button key={c.id} disabled={chipBusy} onClick={() => toggleCategory(c.name)}
                    title={on ? 'Tap to remove this category' : 'Tap to add this category'}
                    className="text-xs px-2.5 py-1 rounded-full border transition-colors"
                    style={{ borderColor: col, background: on ? col : 'transparent', color: on ? '#fff' : col, fontWeight: on ? 700 : 500 }}>
                    {on ? '✓ ' : ''}{c.name}
                  </button>
                )
              })}
              {catList.length === 0 && <span className="text-xs text-gray-400">No categories yet.</span>}
            </div>
          </div>

          {/* Labels — selected / available */}
          <div className="card p-5">
            <div className="flex items-center justify-between mb-3">
              <p className="text-sm font-semibold text-gray-800">Contact labels</p>
              <button className="text-xs text-brand-600 hover:underline" onClick={() => setLabelDrawer(true)} disabled={!lead.contact}>+ New label</button>
            </div>
            {!lead.contact ? <p className="text-xs text-gray-400">No contact on this lead.</p> : (
              <>
                <p className="text-[11px] uppercase tracking-wide text-gray-400 mb-1.5">Selected ({selectedLabels.length})</p>
                <div className="flex flex-wrap gap-1.5 mb-4">
                  {selectedLabels.map((l) => {
                    const col = (l as any).color ?? '#6b7280'
                    return (
                      <button key={l.id} disabled={chipBusy} onClick={() => toggleLabel(l.id)} title="Tap to remove"
                        className="text-xs px-2.5 py-1 rounded-full border font-semibold" style={{ borderColor: col, background: col, color: '#fff' }}>
                        {l.name} ×
                      </button>)
                  })}
                  {selectedLabels.length === 0 && <span className="text-xs text-gray-400">None selected.</span>}
                </div>
                <p className="text-[11px] uppercase tracking-wide text-gray-400 mb-1.5">Available</p>
                <div className="flex flex-wrap gap-1.5">
                  {availableLabels.map((l) => {
                    const col = l.color ?? '#6b7280'
                    return (
                      <button key={l.id} disabled={chipBusy} onClick={() => toggleLabel(l.id)} title="Tap to add"
                        className="text-xs px-2.5 py-1 rounded-full border" style={{ borderColor: col, color: col }}>
                        + {l.name}
                      </button>)
                  })}
                  {availableLabels.length === 0 && <span className="text-xs text-gray-400">{labelList.length === 0 ? 'No labels yet.' : 'All labels are selected.'}</span>}
                </div>
              </>
            )}
          </div>

          {/* WhatsApp labels — one block per WA Chat number the contact has a chat on; changes go to WhatsApp */}
          {lead.contact && <WaLabelsCard contactId={lead.contact.id} />}
        </div>
      )}

      {tab === 'calendar' && <LeadCalendar leadId={lead.id} reloadKey={fuTick} />}

      {tab === 'campaigns' && <LeadCampaigns leadId={lead.id} />}

      {tab === 'installments' && showInstallments && (
        <div className="max-w-4xl">
          {hasInstallments && (lead.stage === 'enrolled' || lead.sale_value) ? <LeadInstallments leadId={lead.id} saleValue={lead.sale_value} /> : null}

        </div>
      )}

      {lead.contact?.phone && (
        <LeadChatDrawer open={chatMode !== null} mode={chatMode ?? 'auto'} contactId={lead.contact.id} phone={lead.contact.phone} name={lead.contact.name} leadId={lead.id} waFirst={waFirst} onClose={() => setChatMode(null)} />
      )}

      <AssignStaffDrawer open={assignOpen} staff={counsellors} currentId={lead.assigned_to?.id} currentName={lead.assigned_to?.name}
        busyId={assigning ? assignTo : null} onAssign={handleAssign} onClose={() => setAssignOpen(false)} />

      {/* Conversion details — shown right after a lead is marked converted */}
      {/* Tap a pipeline step → a popup shaped for that stage; saving moves the lead there (no separate stage pick).
          Enrolled = conversion & payment details · Follow up = needs the next date · Lost = why · back from a closed stage = why it goes back · otherwise = log the contact */}
      <ConversionModal open={moveTo === 'enrolled'} lead={lead} listings={listings} moveToStage onClose={() => setMoveTo(null)}
        onSaved={({ installments }) => { setMoveTo(null); void load(); setFuTick((n) => n + 1); if (installments) setParams({ tab: 'installments' }, { replace: true }) }} />
      <Modal open={moveTo !== null && moveTo !== 'enrolled'} onClose={() => setMoveTo(null)} size="lg" title={moveTo ? `Move to ${stageConfig[moveTo].label}` : ''}>
        {moveTo && moveTo !== 'enrolled' && (() => {
          const closed = ['enrolled', 'lost']
          const order = STAGES.filter((x) => x !== 'lost')
          const mode = moveTo === 'lost' ? 'lost'
            : closed.includes(lead.stage) ? 'reopen'                               // back out of Enrolled / Lost
              : moveTo === 'follow_up' ? 'followup'
                : order.indexOf(moveTo) < order.indexOf(lead.stage) ? 'reopen'         // any step backwards
                  : 'contact'
          return (
            <>
              {lead.stage === 'enrolled' && <p className="mb-3 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800">This lead is Enrolled. Sending it back does not undo its recorded sale, incentive or installment plan — check those afterwards.</p>}
              <LeadCallLog leadId={lead.id} compact mode={mode} stage={moveTo} stageLabel={stageConfig[moveTo].label} cost={(lead as any).cost}
                onChanged={() => { void load(); setFuTick((n) => n + 1) }} onSaved={() => setMoveTo(null)} />
            </>
          )
        })()}
      </Modal>

      <ConversionModal open={conv !== null} lead={lead} listings={listings} onClose={() => setConv(null)}
        onSaved={({ installments }) => { setConv(null); void load(); setFuTick((n) => n + 1); if (installments) setParams({ tab: 'installments' }, { replace: true }) }} />

      {/* Edit lead */}
      <SideDrawer open={editing} onClose={() => setEditing(false)} title="Edit lead" subtitle={lead.contact?.name || formatPhone(lead.contact?.phone || '')} width="max-w-lg"
        footer={<><Button variant="secondary" onClick={() => setEditing(false)}>Cancel</Button>
          {lead.stage === 'enrolled' && <Button variant="secondary" onClick={() => handleSave(true)} loading={saving} disabled={!editForm.sale_value}>Save &amp; installments</Button>}
          <Button onClick={() => handleSave()} loading={saving}>Save changes</Button></>}>
        <div className="p-5 space-y-4 text-sm">
          {lead.contact && (
            <div className="rounded-lg border border-gray-200 p-3 space-y-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">Contact information</p>
              <div><span className="label">Name</span><input className="input w-full mt-1" value={contactForm.name} maxLength={100} onChange={(e) => setContactForm((f) => ({ ...f, name: e.target.value }))} /></div>
              <div><span className="label">Email</span><input type="email" className="input w-full mt-1" value={contactForm.email} maxLength={150} onChange={(e) => setContactForm((f) => ({ ...f, email: e.target.value }))} /></div>
              <div>
                <span className="label">Phone</span>
                <input type="tel" inputMode="tel" className="input w-full mt-1 font-mono" value={contactForm.phone} maxLength={20}
                  placeholder="e.g. 919876543210 (country code first)"
                  onChange={(e) => setContactForm((f) => ({ ...f, phone: e.target.value }))} />
                <p className="text-xs text-gray-400 mt-1">Change it only if the number is wrong.</p>
              </div>
            </div>
          )}
          <div>
            <span className="label">Priority</span>
            <div className="mt-2 flex flex-wrap gap-2" role="radiogroup" aria-label="Priority">
              {([['low', 'Low', '#16a34a'], ['medium', 'Medium', '#f59e0b'], ['high', 'High', '#dc2626']] as const).map(([v, l, col]) => {
                const on = editForm.priority === v
                return (
                  <button key={v} type="button" role="radio" aria-checked={on} onClick={() => setEditForm((f) => ({ ...f, priority: v }))}
                    className={`flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm transition-colors ${on ? 'bg-gray-50 font-medium text-gray-900' : 'text-gray-600 hover:bg-gray-50'}`}
                    style={{ borderColor: on ? col : '#e5e7eb' }}>
                    <span className="flex h-4 w-4 items-center justify-center rounded-full border-2" style={{ borderColor: col }}>{on && <span className="h-2 w-2 rounded-full" style={{ background: col }} />}</span>
                    {l}
                  </button>
                )
              })}
            </div>
          </div>
          <div>
            <div className="flex items-center justify-between"><span className="label">Categories</span><span className="text-[11px] text-gray-400">Pick one or more · the first is primary</span></div>
            <div className="mt-2 flex flex-wrap gap-2" role="group" aria-label="Categories">
              {catList.map((c) => {
                const on = editCats.includes(c.name); const col = c.color ?? '#6b7280'
                return (
                  <button key={c.id} type="button" role="checkbox" aria-checked={on}
                    onClick={() => setEditCats((cs) => (cs.includes(c.name) ? cs.filter((x) => x !== c.name) : [...cs, c.name]))}
                    className={`flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm transition-colors ${on ? 'bg-gray-50 font-medium text-gray-900' : 'text-gray-600 hover:bg-gray-50'}`}
                    style={{ borderColor: on ? col : '#e5e7eb' }}>
                    <span className="flex h-4 w-4 items-center justify-center rounded-full border-2 text-[9px] leading-none text-white" style={{ borderColor: col, background: on ? col : 'transparent' }}>{on ? '✓' : ''}</span>
                    {c.name}
                  </button>
                )
              })}
              {catList.length === 0 && <span className="text-xs text-gray-400">No categories yet.</span>}
            </div>
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <span className="label">Product / service</span>
              <select className="select w-full mt-1" disabled={confirmedLock} title={confirmedLock ? 'Confirmed — only an admin can change this' : undefined} value={editForm.listing_id} onChange={(e) => setEditForm((f) => ({ ...f, listing_id: e.target.value }))}>
                <option value="">{lead.stage === 'enrolled' && rules.require_item_on_enroll ? '— Select product / service —' : '— None —'}</option>
                {listings.map((it) => <option key={it.id} value={it.id}>{it.title}{it.price ? ` (${fmt.currency(it.price)})` : ''}</option>)}
              </select>
            </div>
            {rules.show_deal_value && <div>
              <span className="label">{lead.stage === 'enrolled' ? 'Deal value (₹)' : 'Expected deal value (₹)'}</span>
              <input type="number" min="0" className="input w-full mt-1" disabled={confirmedLock} title={confirmedLock ? 'Confirmed — only an admin can change this' : undefined} value={editForm.sale_value}
                onChange={(e) => setEditForm((f) => ({ ...f, sale_value: e.target.value }))} placeholder="₹" />
            </div>}
          </div>
          {lead.stage === 'enrolled' && (
            <div className="rounded-xl border border-green-200 bg-green-50/50 p-3 space-y-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-green-800">Converted — deal &amp; payment</p>
              {rules.show_lead_cost && <label className="block"><span className="label">Lead cost (₹)</span>
                <input type="number" min="0" className="input w-full mt-1" disabled={confirmedLock} value={editCost} onChange={(e) => setEditCost(e.target.value)} placeholder="What this lead cost to get — optional" /></label>}
              <div className="flex items-center justify-between gap-3 text-xs text-gray-600">
                <span>Collecting in parts? Set the dates and amounts on the Installments tab.</span>
                <button type="button" className="whitespace-nowrap font-medium text-brand-600 hover:underline disabled:opacity-40" disabled={!editForm.sale_value}
                  onClick={() => handleSave(true)}>Save &amp; set up →</button>
              </div>
            </div>
          )}
          <div>
            <span className="label">Notes</span>
            <textarea className="textarea w-full mt-1" rows={5} value={editForm.notes} onChange={(e) => setEditForm((f) => ({ ...f, notes: e.target.value }))} />
          </div>
        </div>
      </SideDrawer>

      {/* New category */}
      <SideDrawer open={catDrawer} onClose={() => setCatDrawer(false)} title="New lead category" subtitle="It will be set on this lead"
        footer={<><Button variant="secondary" onClick={() => setCatDrawer(false)}>Cancel</Button><Button onClick={createCategory} loading={chipBusy} disabled={!newCat.name.trim()}>Create &amp; set</Button></>}>
        <div className="p-5 space-y-4 text-sm">
          <div><span className="label">Name</span><input className="input w-full mt-1" maxLength={100} autoFocus value={newCat.name} onChange={(e) => setNewCat((f) => ({ ...f, name: e.target.value }))} onKeyDown={(e) => e.key === 'Enter' && createCategory()} /></div>
          <div><span className="label">Colour</span><Swatches value={newCat.color} onChange={(c) => setNewCat((f) => ({ ...f, color: c }))} /></div>
          <div><span className="label">Description <span className="text-gray-400">(optional)</span></span><textarea className="textarea w-full mt-1" rows={3} maxLength={500} value={newCat.description} onChange={(e) => setNewCat((f) => ({ ...f, description: e.target.value }))} /></div>
          <p className="text-xs text-gray-400">Preview: <span className="ml-1 rounded-full border px-2.5 py-1 text-xs font-semibold text-white" style={{ background: newCat.color, borderColor: newCat.color }}>{newCat.name || 'Category'}</span></p>
        </div>
      </SideDrawer>

      {/* New label */}
      <SideDrawer open={labelDrawer} onClose={() => setLabelDrawer(false)} title="New label" subtitle="It will be added to this contact"
        footer={<><Button variant="secondary" onClick={() => setLabelDrawer(false)}>Cancel</Button><Button onClick={createLabel} loading={chipBusy} disabled={!newLabel.name.trim()}>Create &amp; add</Button></>}>
        <div className="p-5 space-y-4 text-sm">
          <div><span className="label">Name</span><input className="input w-full mt-1" maxLength={50} autoFocus value={newLabel.name} onChange={(e) => setNewLabel((f) => ({ ...f, name: e.target.value }))} onKeyDown={(e) => e.key === 'Enter' && createLabel()} /></div>
          <div><span className="label">Colour</span><Swatches value={newLabel.color} onChange={(c) => setNewLabel((f) => ({ ...f, color: c }))} /></div>
          <p className="text-xs text-gray-400">Preview: <span className="ml-1 rounded-full border px-2.5 py-1 text-xs font-semibold text-white" style={{ background: newLabel.color, borderColor: newLabel.color }}>{newLabel.name || 'Label'}</span></p>
        </div>
      </SideDrawer>

      {/* Edit contact */}
      <SideDrawer open={contactEditing} onClose={() => setContactEditing(false)} title="Edit contact" subtitle={lead.contact?.phone ? phoneLabel(lead.contact) : undefined}
        footer={<><Button variant="secondary" onClick={() => setContactEditing(false)}>Cancel</Button><Button onClick={saveContact} loading={contactSaving}>Save</Button></>}>
        <div className="p-5 space-y-4 text-sm">
          <div><span className="label">Name</span><input className="input w-full mt-1" value={contactForm.name} maxLength={100} autoFocus onChange={(e) => setContactForm((f) => ({ ...f, name: e.target.value }))} /></div>
          <div><span className="label">Email</span><input type="email" className="input w-full mt-1" value={contactForm.email} maxLength={150} onChange={(e) => setContactForm((f) => ({ ...f, email: e.target.value }))} /></div>
          <div>
            <span className="label">Phone</span>
            {lead.contact?.phone_is_real === false && (
              <p className="mt-1 mb-1 rounded-md bg-amber-50 border border-amber-200 px-2 py-1.5 text-xs text-amber-800">
                This contact came from WhatsApp with a private ID, not a phone number ({phoneLabel(lead.contact)}). Enter their real number below — their chat stays linked.
              </p>
            )}
            <input type="tel" inputMode="tel" className="input w-full mt-1 font-mono" value={contactForm.phone} maxLength={20}
              placeholder="e.g. 919876543210 (country code first)"
              onChange={(e) => setContactForm((f) => ({ ...f, phone: e.target.value }))} />
            <p className="text-xs text-gray-400 mt-1">{lead.contact?.phone_is_real === false ? 'Digits with the country code, 7–15 digits.' : 'Change the number only if it is wrong — the new number replaces the one this contact is reached on.'}</p>
          </div>
        </div>
      </SideDrawer>

      {noteModal}
      {lead.contact && <ContactMergePanel contactId={lead.contact.id} otherId={mergeOther} onClose={() => setMergeOther(null)} onRewrite={() => setContactEditing(true)}
        onMerged={() => { setMergeOther(null); setContactEditing(false); load() }} />}
      <Modal open={showDelete} onClose={() => { setShowDelete(false); setDeleteReason('') }} size="md" title="Delete this lead?"
        footer={<div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={() => { setShowDelete(false); setDeleteReason('') }}>Cancel</Button>
          <Button variant="danger" loading={deleting} disabled={!deleteReason.trim()} onClick={handleDelete}>Delete lead</Button>
        </div>}>
        <div className="space-y-3 text-sm">
          <p className="text-gray-600">The lead for <b>{lead.contact?.name || 'this contact'}</b> is removed from the list. The contact itself is kept, and you can roll it back from <b>Deleted Leads</b>.</p>
          <label className="block"><span className="label">Why is it being deleted? (required)</span>
            <textarea className="textarea w-full mt-1" rows={3} autoFocus value={deleteReason} onChange={(e) => setDeleteReason(e.target.value)} placeholder="e.g. duplicate of another lead, wrong number, test entry…" /></label>
        </div>
      </Modal>
    </div>
  )
}
