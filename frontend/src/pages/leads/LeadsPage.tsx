// src/pages/leads/LeadsPage.tsx
import { startCall } from '@/lib/callOutcome'
import { confirmDialog } from '@/lib/confirmDialog'
import { useLimit } from '@/lib/planUsage'
import LimitBadge from '@/components/plan/LimitBadge'
import { useEffect, useState, useCallback, useMemo } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { DndContext, useDraggable, useDroppable, PointerSensor, useSensor, useSensors, type DragEndEvent } from '@dnd-kit/core'
import { useAppDispatch, useAppSelector, usePermission, usePermissionAny } from '@/store'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { fetchLeadsThunk, fetchLeadAnalyticsThunk, updateLeadInList } from '@/store/slices'
import { leadApi, leadSwitchApi, staffApi, leadImportExportApi, contactApi, leadCategoryApi, labelApi } from '@/api'
import { catalogApi } from '@/pages/wa-agent/catalog/api'
import StaffPicker from './components/StaffPicker'
import { useWorkspace } from '@/lib/workspace'
import { useStageNote, stageNoteRule } from './components/StageReason'
import StaffScopePicker, { needsStaff, type StaffScope } from './components/StaffScopePicker'
import TransferredLeadsCard from './components/TransferredLeadsCard'
import { Button, Modal, Drawer, ConfirmModal, Badge, EmptyState, Pagination, TableSkeleton, StatCard } from '@/components/ui'
import DateRangePicker from '@/components/ui/DateRangePicker'
import { useAssignMethods } from '@/store'
import { fmt, formatPhone, phoneLabel, getError, downloadBlob, stageConfig, priorityConfig } from '@/utils'
import toast from 'react-hot-toast'
import type { Lead, LeadStage } from '@/types'
import { pid } from '@/lib/publicId'
import DuplicateLeadPrompt, { type ExistingLead } from './components/DuplicateLeadPrompt'


import { useLeadStages } from '@/hooks/useLeadStages'
import { useLeadPriorities } from '@/hooks/useLeadPriorities'
import { CallIcon, WhatsAppIcon } from '@/components/ui/BrandIcons'
import { ListSkeleton } from '@/components/ui'

const shortWhen = (iso: string) => new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

export default function LeadsPage() {
  const { keys: STAGES } = useLeadStages()
  const { keys: PRIORITIES } = useLeadPriorities()
  const planLim = useLimit('leads')
  const dispatch   = useAppDispatch()
  const navigate   = useNavigate()
  const { list, total, analytics, loading } = useAppSelector((s) => s.leads)
  const me = useAppSelector((s) => s.auth.user)
  // Sidebar shortcuts (My Leads, New Leads, Transfer Leads …) arrive as ?stage= / ?mine=1 / ?transferred=1
  const [urlParams, setParams] = useSearchParams()
  const urlStage = urlParams.get('stage') ?? ''
  const urlMine = urlParams.get('mine') === '1'
  const urlTransferred = urlParams.get('transferred') === '1'
  // In the Sales workspace the list is only the leads assigned to you — everywhere, not just from My Leads
  const { active: workspace } = useWorkspace()
  // The Sales workspace shows the person's own leads (My Leads, ?mine=1). "Team Leads" (the same page with no ?mine) is for people who may see the team:
  // they get the whole team's list, with the server deciding exactly which leads that is. Everyone else stays on their own.
  const { counts: navCounts } = useNotificationCounts(true)
  const teamPerm = usePermissionAny(['hr.manage', 'leads.view_all', 'staff.view'])
  const teamView = workspace === 'sales' && !urlMine && (teamPerm || !!navCounts.team_day)
  const onlyMine = workspace === 'sales' && !teamView
  useEffect(() => { if (urlParams.get('add') === '1') { setShowCreate(true); const p = new URLSearchParams(urlParams); p.delete('add'); setParams(p, { replace: true }) } }, [urlParams.get('add')])   // "+ Add lead" (Home / top bar) opens the form, even when already on this page   // the Home button "+ Add lead" opens the new-lead form straight away
  const canManageLeads = usePermission('leads.manage')
  const adminTools = !onlyMine && (!teamView || canManageLeads)   // the Sales view is the person's own list: no import, auto-assign, recall, switch. Team Leads gets them only with manage rights
  const showAssignee = !onlyMine   // who holds each lead: the team list needs it even without manage rights

  const [page,    setPage]    = useState(1)
  const [view,    setView]    = useState<'table'|'kanban'>('table')
  const [stage,   setStage]   = useState(urlStage)
  const [sourceFilter, setSourceFilter] = useState(new URLSearchParams(window.location.search).get('source') ?? '')   // arrives from the Lead Sources page
  const [sources, setSources] = useState<Record<string, { label: string; icon: string }>>({})
  const urlStaff = urlParams.get('assigned_to') ?? ''   // a Leads-dashboard card opened for one staff member
  const [assignedFilter, setAssignedFilter] = useState((urlMine || onlyMine) && me ? String(me.id) : urlStaff)
  useEffect(() => { setStage(urlStage); setAssignedFilter((urlMine || onlyMine) && me ? String(me.id) : urlStaff); setPage(1) }, [urlStage, urlMine, urlTransferred, urlStaff, onlyMine, me?.id]) // eslint-disable-line react-hooks/exhaustive-deps
  const [search,  setSearch]  = useState('')
  // the Leads-dashboard cards open this list with their dates (and a few extra filters) in the address
  const [createdFrom, setCreatedFrom] = useState(urlParams.get('created_from') ?? '')
  const [createdTo,   setCreatedTo]   = useState(urlParams.get('created_to') ?? '')
  const [closedFrom,  setClosedFrom]  = useState(urlParams.get('closed_from') ?? '')
  const [closedTo,    setClosedTo]    = useState(urlParams.get('closed_to') ?? '')
  const urlExtra = useMemo(() => {
    const o: Record<string, string | number> = {}
    for (const k of ['unassigned', 'open', 'contacted', 'contact_from', 'contact_to', 'due_from', 'due_to']) { const v = urlParams.get(k); if (v !== null && v !== '') o[k] = v }
    return o
  }, [urlParams])
  const [showAssign,setShowAssign] = useState<Lead | null>(null)
  const [assignUserId, setAssignUserId] = useState('')
  const [counsellors,  setCounsellors]  = useState<any[]>([])
  const canSeeStaff = usePermission('staff.view')   // the staff list is closed to people without it — asking anyway showed \"Access denied\"
  const [assigning,   setAssigning]     = useState(false)
  const [stageUpdating, setStageUpdating] = useState<number|null>(null)

  const [showImport, setShowImport] = useState(false)
  // import options (the wizard): number format and the defaults applied to every imported row
  const [impMode, setImpMode] = useState<'with' | 'without'>('without')
  const [impCountry, setImpCountry] = useState('91')
  const [imp, setImp] = useState({ stage: 'new', priority: 'medium', category: '', source: 'import', assign_to: '' })
  const [csvFile, setCsvFile] = useState<File | null>(null)
  const [importing, setImporting] = useState(false)
  const [exporting, setExporting] = useState(false)
  const canExport = usePermission('leads.view_all')   // the export covers every lead, so it is for people who may see them all

  // Manual create
  const [showCreate, setShowCreate] = useState(false)
  const [crmLabels, setCrmLabels] = useState<{ id: number; name: string; color?: string }[]>([])   // the form's "Labels" — added to the customer, new or existing
  const [labelIds, setLabelIds] = useState<number[]>([])
  const [creating, setCreating] = useState(false)
  const [contactQuery, setContactQuery] = useState('')
  const [contactResults, setContactResults] = useState<any[]>([])
  const [selectedContact, setSelectedContact] = useState<any>(null)
  const [newContact, setNewContact] = useState(false)
  const [newContactPhone, setNewContactPhone] = useState('')
  const [newContactName, setNewContactName] = useState('')
  const [newContactEmail, setNewContactEmail] = useState('')
  const [phoneCheck, setPhoneCheck] = useState<'idle' | 'checking' | 'pick' | 'none' | 'existing' | 'new'>('idle')
  const [addToMine, setAddToMine] = useState(true)   // new leads go to "My leads" unless another staff member is picked
  const [dup, setDup] = useState<{ lead: ExistingLead; customer: string; note: string } | null>(null)   // the customer already has an open lead
  const [createForm, setCreateForm] = useState({ category: '', language: '', priority: 'medium', notes: '', assigned_to: '', source: 'manual', origin_label: '' })
  // Lead origin = which number / account / campaign the lead came from (picked from what is connected; "not listed" = typed)
  // Item = what the customer enquired about. The same customer on a different item is a new lead; the same item is a duplicate.
  const [items, setItems] = useState<any[]>([])
  const [itemId, setItemId] = useState('')
  const [itemType, setItemType] = useState('')   // filter the list: product / service / course …
  const [itemQ, setItemQ] = useState('')
  const [origins, setOrigins] = useState<any[]>([])
  const [origin, setOrigin] = useState<any | null>(null)
  const [originOther, setOriginOther] = useState(false)
  const canCatalog = usePermission('catalog.view')   // the item picker is optional — a role without the catalog must still be able to add a lead
  useEffect(() => { if (showCreate && canCatalog && items.length === 0) catalogApi.list({ status: 'active', per_page: 100 }).then((r) => setItems(r.data?.data ?? r.data ?? [])).catch(() => {}) }, [showCreate]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (showCreate && crmLabels.length === 0) labelApi.list().then((r) => setCrmLabels(r.data?.labels ?? [])).catch(() => {}) }, [showCreate]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (showCreate && origins.length === 0) leadApi.origins().then((r) => setOrigins(r.data?.data ?? r.data?.origins ?? [])).catch(() => {}) }, [showCreate]) // eslint-disable-line react-hooks/exhaustive-deps
  const [categories, setCategories] = useState<string[]>([])
  const [categoryFilter, setCategoryFilter] = useState(new URLSearchParams(window.location.search).get('category') ?? '')   // arrives from the Lead Categories page

  // Switch leads: pick a "from" employee, list their leads, check the ones to move, pick "to"
  const [showReassign, setShowReassign] = useState(false)
  const [reassignFrom, setReassignFrom] = useState('')
  const [reassignTo, setReassignTo] = useState('')
  const [reassignIncludeClosed, setReassignIncludeClosed] = useState(false)
  const [reassigning, setReassigning] = useState(false)
  const [reassignLeads, setReassignLeads] = useState<Lead[]>([])
  const [reassignLoadingLeads, setReassignLoadingLeads] = useState(false)
  const [reassignSelected, setReassignSelected] = useState<Set<number>>(new Set())

  // Row selection — pick specific leads (any stage, any assignee) and switch them to someone else
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set())
  // how many leads per page, and the stage / priority to apply to the ticked leads
  const [perPage, setPerPage] = useState(20)
  const [bulkStage, setBulkStage] = useState('')
  const [bulkPriority, setBulkPriority] = useState('')
  const [bulkCats, setBulkCats] = useState<string[]>([])            // categories to apply to every selected lead
  const [bulkCatMode, setBulkCatMode] = useState<'add' | 'replace' | 'remove' | 'clear'>('add')
  const [catMenu, setCatMenu] = useState(false)
  const [catSearch, setCatSearch] = useState('')
  const [bulkUpdating, setBulkUpdating] = useState(false)
  const [switchTarget, setSwitchTarget] = useState('')
  const [switching, setSwitching] = useState(false)
  const [showBulkDelete, setShowBulkDelete] = useState(false)
  // "Auto assign" — ask which method to use, then route the ticked leads (or every unassigned one)
  const allowedMethods = useAssignMethods()
  const canRecall = usePermission('leads.recall')
  const canAssignAll = usePermission('leads.manage')
  const [showAutoAssign, setShowAutoAssign] = useState(false)
  const [autoStrategy, setAutoStrategy] = useState<'algorithm' | 'round_robin'>('algorithm')
  const [autoAssigning, setAutoAssigning] = useState(false)
  const [autoNotify, setAutoNotify] = useState(true)   // tell the staff member (push / WhatsApp) — untick to hand the leads over silently
  const [poolRules, setPoolRules] = useState(true)                    // true = follow the routing rules; false = choose who gets them now
  const [poolScope, setPoolScope] = useState<StaffScope>('all')
  const [poolIds, setPoolIds] = useState<number[]>([])
  // Recall — take assigned-but-pending leads back from staff (many at once)
  const [showRecall, setShowRecall] = useState(false)
  const [recallStaff, setRecallStaff] = useState('')
  const [recallUntouched, setRecallUntouched] = useState(true)
  const [recallHours, setRecallHours] = useState('')
  const [recallPreview, setRecallPreview] = useState<{ count: number; sample: { id: number; name: string; staff: string; assigned_at: string }[] } | null>(null)
  const [recalling, setRecalling] = useState(false)
  const [showRecallSelected, setShowRecallSelected] = useState(false)
  const [bulkDeleting, setBulkDeleting] = useState(false)

  const [onlyStarred, setOnlyStarred] = useState(false)   // show only the leads I starred
  // The summary cards: tapping a number lists exactly those leads ('' = no card picked).
  //   all · unassigned · new[_assigned|_unassigned] · contacts[_pending|_done] (today's new leads) · fu_today[_pending|_done] · fu_missed[_pending|_done]
  const [reasonFor, setReasonFor] = useState<Lead | null>(null)   // the ⓘ on an Enrolled / Lost row: opens the reason it was closed with
  const [card, setCard] = useState(() => new URLSearchParams(window.location.search).get('card') ?? '')   // sidebar links: ?card=unassigned · new_assigned · fu_today_pending
  const urlCard = urlParams.get('card')
  const urlSource = urlParams.get('source')
  useEffect(() => { setSourceFilter(urlSource ?? ''); setPage(1) }, [urlSource])   // the sidebar's channel "Leads" links change ?source= while this page stays open
  useEffect(() => { if (urlCard !== null) { setCard(urlCard); setStage(''); setPage(1) } }, [urlCard])
  const day = new Date(); const todayStr = `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`
  const viewFilters: Record<string, unknown> = (() => {
    const t = { created_from: todayStr, created_to: todayStr }
    switch (card) {
      case 'unassigned': return { unassigned: 1 }
      case 'lost_unowned': return { stage: 'lost', no_owner: 1 }
      case 'assigned': return { assigned: 1 }
      case 'new_pending': return { stage: 'new', assigned: 1 }   // sidebar: assigned leads still in the New stage
      case 'new': return t
      case 'new_assigned': return { ...t, assigned: 1 }
      case 'new_unassigned': return { ...t, unassigned: 1 }
      case 'new_stage_new': return { ...t, stage: 'new' }                 // today's new leads by where they stand now
      case 'new_stage_follow_up': return { ...t, stages: 'contacted,follow_up' }   // worked on, not yet converted
      case 'new_stage_enrolled': return { ...t, stage: 'enrolled' }
      case 'contacts': return t
      case 'contacts_pending': return { ...t, contacted: 0 }
      case 'contacts_done': return { ...t, contacted: 1 }
      case 'fu_today': return { followup: 'today_all' }
      case 'fu_today_pending': return { followup: 'today_pending' }
      case 'fu_today_done': return { followup: 'today_done' }
      case 'fu_missed': return { followup: 'missed_all' }
      case 'fu_missed_pending': return { followup: 'missed_pending' }
      case 'fu_missed_done': return { followup: 'missed_done' }
      default: return {}
    }
  })()
  const filters = {
    stage: stage || undefined,
    source: sourceFilter || undefined,
    assigned_to: assignedFilter || undefined,
    category: categoryFilter || undefined,
    search: search || undefined,
    created_from: createdFrom || undefined,
    created_to: createdTo || undefined,
    closed_from: closedFrom || undefined,
    closed_to: closedTo || undefined,
    transferred: urlTransferred ? 1 : undefined,
    starred: onlyStarred ? 1 : undefined,
    ...urlExtra,
    ...viewFilters,   // a card narrows the list further; a staff pick in the filter row works with it (the server ignores Unassigned / Assigned once a staff member is picked)
  }

  const load = useCallback(() => {
    if (onlyMine && !assignedFilter) return   // the Sales view waits for who "me" is — an unfiltered first request used to arrive last and show everyone's leads
    dispatch(fetchLeadsThunk({ page, per_page: perPage, ...filters }))
    dispatch(fetchLeadAnalyticsThunk(assignedFilter || undefined))   // the cards follow every assignment, delete or import — and the staff member picked in the filter
  }, [dispatch, onlyMine, page, perPage, stage, sourceFilter, assignedFilter, categoryFilter, search, createdFrom, createdTo, closedFrom, closedTo, urlTransferred, onlyStarred, card, urlExtra]) // eslint-disable-line react-hooks/exhaustive-deps

  // Kanban: every column loads its own leads (own count, own "load more") instead of slicing the table's single page
  type Col = { items: Lead[]; total: number; page: number; loading: boolean }
  const EMPTY_COL: Col = { items: [], total: 0, page: 0, loading: false }
  const emptyCols = () => Object.fromEntries(STAGES.map((st) => [st, { items: [] as Lead[], total: 0, page: 0, loading: false }])) as Record<LeadStage, Col>
  const [cols, setCols] = useState<Record<LeadStage, Col>>(emptyCols)
  const [kanbanPer, setKanbanPer] = useState(20)
  // The stage list loads after the first render (the company's own stages replace the defaults), so a stage can exist before its column does:
  // always read a column through colOf() and the board never crashes on a stage it has not loaded yet.
  const colOf = (st: string): Col => cols[st as LeadStage] ?? EMPTY_COL
  const kanbanStages = STAGES.filter((st) => !stage || st === stage)   // a stage filter narrows the board to that column

  const fetchColumn = useCallback(async (st: LeadStage, pg: number) => {
    setCols((c) => ({ ...c, [st]: { ...(c[st] ?? EMPTY_COL), loading: true } }))
    try {
      const { data } = await leadApi.list({ ...filters, stage: st, page: pg, per_page: kanbanPer })
      setCols((c) => ({ ...c, [st]: {
        items: pg === 1 ? data.data : [...(c[st]?.items ?? []), ...data.data.filter((n: Lead) => !(c[st]?.items ?? []).some((o) => o.id === n.id))],
        total: data.total, page: data.current_page, loading: false } }))
    } catch (e) { toast.error(getError(e)); setCols((c) => ({ ...c, [st]: { ...(c[st] ?? EMPTY_COL), loading: false } })) }
  }, [stage, sourceFilter, assignedFilter, categoryFilter, search, createdFrom, createdTo, closedFrom, closedTo, kanbanPer, onlyStarred, card, urlExtra]) // eslint-disable-line react-hooks/exhaustive-deps

  const loadKanban = useCallback(() => { kanbanStages.forEach((st) => void fetchColumn(st, 1)) }, [fetchColumn, stage, STAGES.join(',')]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (view === 'kanban') loadKanban() }, [view, loadKanban])

  useEffect(() => { load() }, [load])
  useEffect(() => { setSelectedIds(new Set()) }, [list])

  useEffect(() => {
    if (canSeeStaff) staffApi.performance().then((r) => setCounsellors(r.data.performance || [])).catch(() => {})
    else leadSwitchApi.targets().then((r) => setCounsellors(r.data.data || [])).catch(() => {})   // no staff-list right: still list the colleagues leads can be switched to
    leadCategoryApi.list({ names_only: true, active_only: true }).then((r) => setCategories(r.data.categories ?? [])).catch(() => {})
    leadApi.sources().then((r) => setSources(r.data.sources ?? {})).catch(() => {})
  }, [])

  const { askNote, noteModal } = useStageNote()
  const handleStageUpdate = async (lead: Lead, newStage: LeadStage) => {
    if (lead.stage === newStage) return
    const note = await askNote(lead.stage, newStage)
    if (note === null) return
    setStageUpdating(lead.id)
    try {
      const { data } = await leadApi.update(lead.id, { stage: newStage, reason: note || undefined })
      dispatch(updateLeadInList(data.lead))
      toast.success(`Stage → ${stageConfig[newStage].label}`)
    } catch (e) { toast.error(getError(e)) }
    finally     { setStageUpdating(null) }
  }

  const handleAssign = async () => {
    if (!showAssign || !assignUserId) return
    setAssigning(true)
    try {
      await leadApi.assign(showAssign.id, +assignUserId)
      toast.success('Lead assigned.'); setShowAssign(null); load()
    } catch (e) { toast.error(getError(e)) }
    finally     { setAssigning(false) }
  }

  const handleExport = async (onlySelected = false) => {
    setExporting(true)
    try {
      const { data } = await leadImportExportApi.export(onlySelected ? { ids: [...selectedIds] } : filters)
      downloadBlob(new Blob([data]), `leads-${new Date().toISOString().slice(0, 10)}.csv`)
      toast.success('Export downloaded.')
    } catch (e) { toast.error(getError(e)) }
    finally { setExporting(false) }
  }

  const handleImport = async () => {
    if (!csvFile) return
    setImporting(true)
    try {
      const { data } = await leadImportExportApi.import(csvFile, {
        country_code_mode: impMode, default_country_code: impMode === 'without' ? impCountry : undefined,
        stage: imp.stage, priority: imp.priority, category: imp.category.trim(), source: imp.source.trim(), assign_to: imp.assign_to,
      })
      const s = data.import
      toast.success(s ? `Imported ${s.imported}, skipped ${s.skipped}, failed ${s.failed}.` : (data.message ?? 'Imported.'))
      setShowImport(false); setCsvFile(null)
      load()
    } catch (e) { toast.error(getError(e)) }
    finally { setImporting(false) }
  }

  // Debounced contact search for the "+ Add lead" contact picker
  useEffect(() => {
    // Phone-first: type the number, we check whether that contact already exists and fill their details in
    const digits = contactQuery.replace(/\D/g, '')
    // search starts from the 5th digit — the full number isn't needed
    if (!showCreate || digits.length < 5) { setContactResults([]); setSelectedContact(null); setPhoneCheck('idle'); return }
    setPhoneCheck('checking')
    let stale = false
    const t = setTimeout(() => {
      contactApi.list({ search: digits, per_page: 8 })
        .then((r) => {
          if (stale) return
          const rows: any[] = r.data.data ?? []
          const num = (c: any) => String(c.phone ?? '').replace(/\D/g, '')
          // the same number with or without the country code / a leading 0 (9876543210 = 919876543210 = 09876543210)
          const same = (a: string, b: string) => !!a && !!b && (a === b || (Math.min(a.length, b.length) >= 8 && (a.length < b.length ? b.endsWith(a) : a.endsWith(b))))
          const exact = rows.filter((c) => same(num(c), digits))
          const partial = rows.filter((c) => num(c).includes(digits))   // still typing: the start / middle of a stored number
          if (exact.length === 1) { const hit = exact[0]; setContactResults([]); setSelectedContact(hit); setNewContactName(hit.name ?? ''); setNewContactEmail(hit.email ?? ''); setPhoneCheck('existing') }
          else if (exact.length > 1 || partial.length > 0) { setContactResults((exact.length ? exact : partial).slice(0, 5)); setSelectedContact(null); setPhoneCheck('pick') }
          else { setContactResults([]); setSelectedContact(null); setPhoneCheck(digits.length >= 7 ? 'new' : 'none') }   // still short: no match yet, keep typing
        })
        .catch(() => { if (!stale) { setContactResults([]); setPhoneCheck('new') } })
    }, 350)
    return () => { stale = true; clearTimeout(t) }
  }, [contactQuery, showCreate])

  const resetCreate = () => {
    setShowCreate(false); setContactQuery(''); setContactResults([]); setSelectedContact(null)
    setNewContact(false); setNewContactPhone(''); setNewContactName(''); setNewContactEmail(''); setPhoneCheck('idle')
    setCreateForm({ category: '', language: '', priority: 'medium', notes: '', assigned_to: '', source: 'manual', origin_label: '' })
    setLabelIds([])
    setAddToMine(true)
    setAddToMine(true); setOrigin(null); setOriginOther(false); setItemId(''); setItemType(''); setItemQ('')
  }

  const handleCreate = async () => {
    setCreating(true)
    try {
      let contactId = selectedContact?.id
      if (contactId) {
        // existing contact — save any manual edits to their name / email before the lead is created
        const name = newContactName.trim(), email = newContactEmail.trim()
        if (name !== (selectedContact.name ?? '') || email !== (selectedContact.email ?? '')) {
          await contactApi.update(contactId, { name: name || undefined, email: email || undefined })
        }
      } else {
        if (contactQuery.replace(/\D/g, '').length < 7) { toast.error('Enter the customer\'s phone number.'); setCreating(false); return }
        try {
          const { data } = await contactApi.create({ phone: contactQuery.trim(), name: newContactName.trim() || undefined, email: newContactEmail.trim() || undefined })
          contactId = data.contact?.id ?? data.id
        } catch (ce) {
          // the number already belongs to a contact (the live check had not answered yet, or listed several): reuse that contact — only the lead is added
          const digits = contactQuery.replace(/\D/g, '')
          const rows: any[] = (await contactApi.list({ search: digits, per_page: 20 }).catch(() => null))?.data?.data ?? []
          const num = (c: any) => String(c.phone ?? '').replace(/\D/g, '')
          const hit = rows.find((c) => { const n = num(c); return !!n && (n === digits || (Math.min(n.length, digits.length) >= 8 && (n.length < digits.length ? digits.endsWith(n) : n.endsWith(digits)))) })
          if (!hit) throw ce
          contactId = hit.id
          const name = newContactName.trim(), email = newContactEmail.trim()
          if ((name && !hit.name) || (email && !hit.email)) await contactApi.update(hit.id, { name: hit.name ? undefined : name || undefined, email: hit.email ? undefined : email || undefined }).catch(() => undefined)   // fill only what was empty
        }
      }
      if (!contactId) { toast.error('Could not save the contact.'); setCreating(false); return }

      const { data: made } = await leadApi.create({
        contact_id: contactId,
        category: createForm.category || undefined,
        language: createForm.language.trim() || undefined,
        priority: createForm.priority,
        notes: createForm.notes || undefined,
        label_ids: labelIds.length ? labelIds : undefined,
        listing_id: itemId ? +itemId : undefined,
        assigned_to: addToMine ? (me?.id || undefined) : (createForm.assigned_to || undefined),   // ticked = mine; unticked = the person picked, or nobody (the assignment rules decide)
        ...(origin ? { origin_type: origin.type, origin_id: origin.id } : { source: createForm.source || undefined, origin_label: createForm.origin_label || undefined }),
      })
      toast.success('Lead created.')
      if (made?.assign_note) toast(`Not assigned yet: ${made.assign_note}`, { icon: 'ℹ️', duration: 7000 })
      resetCreate(); load()
    } catch (e: any) {
      const d = e?.response?.data
      if (d?.error_code === 'duplicate_lead' && d.existing_lead) {
        setDup({ lead: d.existing_lead, customer: newContactName || selectedContact?.name || contactQuery, note: createForm.notes })
        resetCreate()                       // the add form is done with; the prompt takes over
      } else toast.error(getError(e))
    }
    finally { setCreating(false) }
  }

  // Once a "from" employee is picked, list every lead assigned to them so specific ones can be checked.
  useEffect(() => {
    if (!showReassign || !reassignFrom) { setReassignLeads([]); setReassignSelected(new Set()); return }
    setReassignLoadingLeads(true)
    // the API caps a page at 100 — walk the pages (up to 2,000 leads) instead of asking for one big page
    let cancelled = false
    ;(async () => {
      try {
        const all: Lead[] = []
        for (let pg = 1; pg <= 20; pg++) {
          const { data } = await leadApi.list({ assigned_to: reassignFrom, per_page: 100, page: pg })
          all.push(...(data.data ?? []))
          if (pg >= (data.last_page ?? 1)) break
        }
        if (!cancelled) setReassignLeads(all)
      } catch (e) { if (!cancelled) toast.error(getError(e)) }
      finally { if (!cancelled) setReassignLoadingLeads(false) }
    })()
    return () => { cancelled = true }
  }, [showReassign, reassignFrom])

  const reassignVisible = reassignIncludeClosed ? reassignLeads : reassignLeads.filter((l) => !['enrolled', 'lost'].includes(l.stage))

  const toggleReassignLead = (id: number) => setReassignSelected((s) => {
    const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n
  })
  const toggleReassignSelectAll = () => setReassignSelected((s) =>
    s.size === reassignVisible.length ? new Set() : new Set(reassignVisible.map((l) => l.id)))

  const resetReassign = () => {
    setShowReassign(false); setReassignFrom(''); setReassignTo(''); setReassignIncludeClosed(false)
    setReassignLeads([]); setReassignSelected(new Set())
  }

  const handleBulkReassign = async () => {
    if (!reassignTo) { toast.error('Pick who to move them to.'); return }
    if (reassignSelected.size === 0) { toast.error('Check at least one lead to move.'); return }
    setReassigning(true)
    try {
      const { data } = await leadApi.bulkAssign([...reassignSelected], [+reassignTo])
      toast.success(data.message ?? `${reassignSelected.size} lead(s) moved.`)
      resetReassign(); load()
    } catch (e) { toast.error(getError(e)) }
    finally { setReassigning(false) }
  }

  // Star / unstar for me: flips at once everywhere the lead is shown (table + board), undone if the server refuses
  const toggleStar = async (l: Lead) => {
    const next = !l.starred
    const apply = (v: boolean) => {
      dispatch(updateLeadInList({ ...l, starred: v } as Lead))
      setCols((c) => Object.fromEntries(Object.entries(c).map(([k, col]) => [k, { ...col, items: col.items.map((x) => (x.id === l.id ? { ...x, starred: v } : x)) }])) as typeof c)
    }
    apply(next)
    try { await leadApi.star(l.id, next); dispatch(fetchLeadAnalyticsThunk(assignedFilter || undefined)) } catch (e) { apply(!next); toast.error(getError(e)) }   // the Starred count follows
  }
  const toggleSelect = (id: number) => setSelectedIds((s) => {
    const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n
  })
  const toggleSelectAll = () => setSelectedIds((s) => s.size === list.length ? new Set() : new Set(list.map((l) => l.id)))

  const handleBulkStatus = async () => {
    const catChange = bulkCatMode === 'clear' || bulkCats.length > 0
    if (!bulkStage && !bulkPriority && !catChange) { toast.error('Pick a stage, priority or categories to apply.'); return }
    // one note for the whole selection when it closes or reopens leads: ask with the first lead that needs one
    let note: string | null | undefined
    if (bulkStage) {
      const picked = list.filter((l) => selectedIds.has(l.id))
      const trigger = picked.find((l) => stageNoteRule(l.stage, bulkStage) === 'required') ?? picked.find((l) => stageNoteRule(l.stage, bulkStage) === 'optional')
      if (trigger) { note = await askNote(trigger.stage, bulkStage, picked.length); if (note === null) return }
    }
    setBulkUpdating(true)
    try {
      const { data } = await leadApi.bulkStatus([...selectedIds], {
        stage: bulkStage || undefined, reason: note || undefined, priority: bulkPriority || undefined,
        categories: bulkCatMode !== 'clear' && bulkCats.length ? bulkCats : undefined,
        category_mode: bulkCatMode !== 'clear' && bulkCats.length ? bulkCatMode : undefined,
        clear_category: bulkCatMode === 'clear' ? true : undefined,
      })
      toast.success(data.message ?? 'Leads updated.')
      setBulkStage(''); setBulkPriority(''); setBulkCats([]); setBulkCatMode('add'); setCatMenu(false); setSelectedIds(new Set()); load()
    } catch (e) { toast.error(getError(e)) }
    finally { setBulkUpdating(false) }
  }

  const [switchReason, setSwitchReason] = useState<string | null>(null)   // non-null = asking for the reason of a switch request
  const handleBulkSwitch = async () => {
    if (!switchTarget) { toast.error('Pick an employee to move them to.'); return }
    if (!canAssignAll) { setSwitchReason(''); return }   // no right to move leads: it goes to a manager for approval
    setSwitching(true)
    try {
      const { data } = await leadApi.bulkAssign([...selectedIds], [+switchTarget])
      toast.success(data.message ?? `${selectedIds.size} lead(s) moved.`)
      setSwitchTarget(''); setSelectedIds(new Set()); load()
    } catch (e) { toast.error(getError(e)) }
    finally { setSwitching(false) }
  }

  const sendSwitchRequest = async () => {
    if (!switchReason?.trim()) { toast.error('Say why the leads should move.'); return }
    setSwitching(true)
    try {
      const { data } = await leadSwitchApi.request({ lead_ids: [...selectedIds], to_user_id: +switchTarget, reason: switchReason.trim() })
      toast.success(data.message ?? 'Sent for approval.')
      setSwitchReason(null); setSwitchTarget(''); setSelectedIds(new Set())
    } catch (e) { toast.error(getError(e)) }
    finally { setSwitching(false) }
  }

  const [autoReport, setAutoReport] = useState<{ assigned: number; skipped: number; reasons: string[] } | null>(null)
  const handleAutoAssign = async () => {
    setAutoAssigning(true)
    try {
      if (!poolRules && needsStaff(poolScope) && poolIds.length === 0) { toast.error('Pick at least one employee.'); setAutoAssigning(false); return }
      const { data } = await leadApi.autoAssign(autoStrategy, [...selectedIds], poolRules ? undefined : { staff_scope: poolScope, staff_ids: needsStaff(poolScope) ? poolIds : [] }, autoNotify)
      // a run that placed nobody is a failure the admin needs to read (the reasons are in the message), not a green tick
      // the full skip-reason report opens whenever something was left over or someone got nothing; a clean run is just a toast
      if (data.assigned === 0 || (data.reasons ?? []).length > 0) setAutoReport({ assigned: data.assigned, skipped: data.skipped, reasons: data.reasons ?? [] })
      if (data.assigned === 0) { toast.error(data.message ?? 'No leads were assigned.', { duration: 6000 }); load() }
      else { toast.success(`${data.assigned} lead(s) auto-assigned.`); setShowAutoAssign(false); setSelectedIds(new Set()); load() }
    } catch (e) { toast.error(getError(e)) }
    finally { setAutoAssigning(false) }
  }

  const recallParams = () => ({ only_untouched: recallUntouched, staff_id: recallStaff ? +recallStaff : null, older_than_hours: recallHours ? +recallHours : null })
  useEffect(() => {
    if (!showRecall) return
    setRecallPreview(null)
    const t = setTimeout(() => { leadApi.recall({ ...recallParams(), preview: true }).then(r => setRecallPreview(r.data)).catch(() => setRecallPreview({ count: 0, sample: [] })) }, 250)
    return () => clearTimeout(t)
  }, [showRecall, recallStaff, recallUntouched, recallHours]) // eslint-disable-line react-hooks/exhaustive-deps

  const doRecall = async (ids?: number[]) => {
    setRecalling(true)
    try {
      const { data } = await leadApi.recall(ids ? { lead_ids: ids, only_untouched: false } : { ...recallParams(), confirm_all: !recallStaff && !recallHours })   // the modal already showed the count and asked
      toast.success(data.message ?? 'Leads recalled.')
      setShowRecall(false); setShowRecallSelected(false); setSelectedIds(new Set()); load()
    } catch (e) { toast.error(getError(e)) }
    finally { setRecalling(false) }
  }

  const handleBulkDeleteSelected = async () => {
    setBulkDeleting(true)
    try {
      let res
      try { res = await leadApi.bulkDelete([...selectedIds]) }
      catch (e: any) {
        if (e?.response?.data?.error_code !== 'unpaid_installments') throw e
        if (!(await confirmDialog(e.response.data.message))) { setBulkDeleting(false); return }
        res = await leadApi.bulkDelete([...selectedIds], true)
      }
      const data = res.data
      toast.success(data.message ?? `${selectedIds.size} lead(s) deleted.`)
      setShowBulkDelete(false); setSelectedIds(new Set()); load()
    } catch (e) { toast.error(getError(e)) }
    finally { setBulkDeleting(false) }
  }

  const downloadSampleCsv = async () => {
    try {
      const r = await leadImportExportApi.sample(impMode === 'with')
      downloadBlob(r.data, impMode === 'with' ? 'leads_sample_with_country_code.csv' : 'leads_sample.csv')
    } catch (e) { toast.error(getError(e)) }
  }

    const sensors = useSensors(useSensor(PointerSensor, { activationConstraint: { distance: 6 } }))

  const handleDragEnd = async (e: DragEndEvent) => {
    const { active, over } = e
    if (!over) return
    const newStage = over.id as LeadStage
    const lead = STAGES.flatMap((st) => colOf(st).items).find((l) => l.id === Number(active.id))
    if (!lead || lead.stage === newStage) return
    const note = await askNote(lead.stage, newStage)   // dropping a card on "Lost" (or out of Won / Lost) asks why first
    if (note === null) return
    setStageUpdating(lead.id)
    try {
      const { data } = await leadApi.update(lead.id, { stage: newStage, reason: note || undefined })
      dispatch(updateLeadInList(data.lead))
      // move the card between columns without reloading the board
      setCols((c) => {
        const from = c[lead.stage] ?? EMPTY_COL, to = c[newStage] ?? EMPTY_COL
        return {
          ...c,
          [lead.stage]: { ...from, items: from.items.filter((l) => l.id !== lead.id), total: Math.max(0, from.total - 1) },
          [newStage]: { ...to, items: [{ ...lead, ...data.lead, contact: lead.contact, assigned_to: data.lead.assigned_to ?? lead.assigned_to }, ...to.items], total: to.total + 1 },
        }
      })
      toast.success(`Stage → ${stageConfig[newStage].label}`)
    } catch (err) { toast.error(getError(err)) }
    finally { setStageUpdating(null) }
  }

  return (
    <div className="space-y-5">
      {onlyMine && (
        <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="My leads by stage">
          {([['', 'All'], ['new', '🆕 New'], ['follow_up', '🔁 Follow-up'], ['enrolled', '🏆 Converted'], ['lost', '❌ Lost']] as const).map(([k, label]) => (
            <button key={k} role="tab" aria-selected={stage === k && !urlTransferred} onClick={() => { setStage(k); setPage(1); setParams(k ? { stage: k } : {}) }}
              className={`px-3.5 py-1.5 rounded-full text-sm border ${stage === k && !urlTransferred ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'}`}>{label}</button>))}
          <button role="tab" aria-selected={urlTransferred} onClick={() => { setStage(''); setPage(1); setParams({ transferred: '1' }) }}
            className={`px-3.5 py-1.5 rounded-full text-sm border ${urlTransferred ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'}`}>🔀 Transferred</button>
        </div>)}

      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="page-title">{onlyMine ? 'My Leads' : teamView ? 'Team Leads' : 'Leads'}</h1><p className="page-sub">{fmt.number(total)} leads</p></div>
        <div className="flex gap-2 flex-wrap">
          <div className="flex border border-gray-200 rounded-lg overflow-hidden">
            <button onClick={() => setView('table')} className={`px-3 py-1.5 text-xs ${view==='table'?'bg-gray-100 font-medium':''}`}>Table</button>
            <button onClick={() => setView('kanban')} className={`px-3 py-1.5 text-xs ${view==='kanban'?'bg-gray-100 font-medium':''}`}>Kanban</button>
          </div>
          {canExport && adminTools && (
            <details className="relative" data-testid="lead-export-menu">
              <summary className="btn btn-secondary list-none cursor-pointer select-none">{exporting ? 'Exporting…' : '↓ Export ▾'}</summary>
              <div className="absolute right-0 z-30 mt-1 w-64 overflow-hidden rounded-lg border border-gray-200 bg-white py-1 text-sm shadow-lg">
                <button className="block w-full px-3 py-2 text-left hover:bg-gray-50" onClick={(e) => { (e.currentTarget.closest('details') as HTMLDetailsElement).open = false; void handleExport(false) }}>
                  All leads matching the filters <span className="text-gray-400">({fmt.number(total)})</span><span className="block text-[11px] text-gray-400">CSV · opens in Excel</span></button>
                <button disabled={selectedIds.size === 0} className="block w-full px-3 py-2 text-left hover:bg-gray-50 disabled:opacity-40" onClick={(e) => { (e.currentTarget.closest('details') as HTMLDetailsElement).open = false; void handleExport(true) }}>
                  Only the ticked leads <span className="text-gray-400">({selectedIds.size})</span><span className="block text-[11px] text-gray-400">Tick rows in the table first</span></button>
              </div>
            </details>
          )}
          <LimitBadge resource="leads" />
          {adminTools && <Button variant="secondary" onClick={() => planLim.guard() && setShowImport(true)}>↑ Import CSV</Button>}
          {canAssignAll && adminTools && <Button variant="secondary" onClick={() => {
            const first = (['algorithm', 'round_robin'] as const).find(m => allowedMethods.includes(m))
            if (!first) { toast.error('Auto-assign is not part of your plan.'); return }
            setAutoStrategy(allowedMethods.includes(autoStrategy) ? autoStrategy : first); setShowAutoAssign(true)
          }}>⚡ Auto assign</Button>}
          {canRecall && adminTools && <Button variant="secondary" onClick={() => setShowRecall(true)}>↩ Recall pending</Button>}
          {adminTools && <Button variant="secondary" onClick={() => setShowReassign(true)}>⇄ Switch leads</Button>}
          <Button onClick={() => planLim.guard() && setShowCreate(true)}>+ Add lead</Button>
        </div>
      </div>

      {/* Summary cards — each has a headline number and the two parts it splits into; tap any number to list exactly those leads */}
      {analytics && (() => {
        const A = analytics as any
        const un = A.unassigned ?? 0, tot = A.total ?? total
        const nt = A.new_today ?? { total: 0, assigned: 0, unassigned: 0, new: 0, follow_up: 0, converted: 0 }
        const ct = A.contacts_today ?? { total: 0, pending: 0, completed: 0 }
        const ft = A.followups_today ?? { total: 0, pending: 0, completed: 0 }
        const fm = A.followups_missed ?? { total: 0, pending: 0, completed: 0 }
        type Part = { key: string; label: string; value: number; tone?: string }
        const cards: { title: string; icon: string; head: Part; parts: Part[]; hidden?: boolean }[] = [
          { title: 'All leads', icon: '🎯', head: { key: 'all', label: 'Total', value: tot }, parts: [{ key: 'unassigned', label: 'Unassigned', value: un, tone: 'amber' }, { key: 'assigned', label: 'Assigned', value: A.assigned ?? Math.max(0, tot - un) }, ...((A.lost_unowned ?? 0) > 0 ? [{ key: 'lost_unowned', label: 'Lost, no owner', value: A.lost_unowned as number }] : [])], hidden: onlyMine },   // so Unassigned + Assigned + this = Total
          { title: onlyMine ? 'Assigned to you today' : 'New today', icon: '🆕', head: { key: 'new', label: 'Total', value: nt.total }, parts: [{ key: 'new_stage_new', label: 'New', value: nt.new ?? 0 }, { key: 'new_stage_follow_up', label: 'Follow-ups', value: nt.follow_up ?? 0, tone: 'amber' }, { key: 'new_stage_enrolled', label: 'Converted', value: nt.converted ?? 0, tone: 'green' }] },
          { title: "Today's contacts", icon: '📞', head: { key: 'contacts', label: 'Total', value: ct.total }, parts: [{ key: 'contacts_pending', label: 'Pending', value: ct.pending, tone: 'amber' }, { key: 'contacts_done', label: 'Completed', value: ct.completed, tone: 'green' }] },
          { title: "Today's follow-ups", icon: '🔁', head: { key: 'fu_today', label: 'Total', value: ft.total }, parts: [{ key: 'fu_today_pending', label: 'Pending', value: ft.pending, tone: 'amber' }, { key: 'fu_today_done', label: 'Completed', value: ft.completed, tone: 'green' }] },
          { title: 'Missed follow-ups', icon: '⏰', head: { key: 'fu_missed', label: 'Total', value: fm.total }, parts: [{ key: 'fu_missed_pending', label: 'Pending', value: fm.pending, tone: 'red' }, { key: 'fu_missed_done', label: 'Completed late', value: fm.completed, tone: 'green' }] },   // missed = not called on its day or within 2 days after
        ]
        const pick = (k: string) => { setCard((v) => (v === k && k !== 'all' ? '' : k === 'all' ? '' : k)); setStage(''); if (k !== 'all') setAssignedFilter((urlMine || onlyMine) && me ? String(me.id) : ''); setPage(1) }   // one card at a time; in My Leads the list stays on ME (clearing it made the Sales view skip the reload — the card did nothing) — it replaces the stage card
        const TONE: Record<string, string> = { amber: 'text-amber-600', green: 'text-green-600', red: 'text-red-600' }
        return (
          <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-5 gap-3" data-testid="lead-summary-cards">
            {cards.filter((c) => !c.hidden).map((c) => {
              const mine = [c.head, ...c.parts].some((x) => x.key === card) || (c.head.key === 'all' && card === '')
              return (
                <div key={c.title} className={`rounded-xl border p-3 ${mine ? 'border-brand-500 ring-1 ring-brand-500 bg-brand-50/40' : 'border-gray-200 bg-white'}`}>
                  <button type="button" onClick={() => pick(c.head.key)} className="w-full text-left">
                    <div className="flex items-center justify-between"><span className="text-[11px] font-medium uppercase tracking-wide text-gray-500">{c.title}</span><span>{c.icon}</span></div>
                    <p className="mt-0.5 text-2xl font-bold text-gray-900">{fmt.number(c.head.value)}</p>
                  </button>
                  <div className="mt-2 grid grid-cols-2 gap-1.5">
                    {c.parts.map((x) => (
                      <button key={x.key} type="button" onClick={() => pick(x.key)} aria-pressed={card === x.key}
                        className={`rounded-lg border px-2 py-1 text-left text-[11px] transition-colors ${card === x.key ? 'border-brand-500 bg-white' : 'border-gray-100 bg-gray-50 hover:bg-gray-100'}`}>
                        <span className="block text-gray-500">{x.label}</span>
                        <span className={`text-sm font-semibold ${x.tone ? TONE[x.tone] : 'text-gray-900'}`}>{fmt.number(x.value)}</span>
                      </button>
                    ))}
                  </div>
                  {/* each person's own missed follow-ups (team heads, when no one is picked) */}
                  {c.title === 'Missed follow-ups' && (fm.by_staff?.length ?? 0) > 0 && (
                    <details className="mt-2 text-[11px]" data-testid="missed-by-staff">
                      <summary className="cursor-pointer text-gray-500 hover:text-gray-700">By staff</summary>
                      <ul className="mt-1 space-y-0.5">
                        {fm.by_staff.map((s: { id: number; name: string; pending: number; completed: number }) => (
                          <li key={s.id}>
                            <button type="button" onClick={() => { setAssignedFilter(String(s.id)); setCard('fu_missed'); setPage(1) }}
                              className="flex w-full items-center justify-between rounded px-1.5 py-0.5 text-left hover:bg-gray-100">
                              <span className="truncate text-gray-700">{s.name}</span>
                              <span><b className="text-red-600">{s.pending}</b> <span className="text-gray-400">/</span> <b className="text-green-600">{s.completed}</b></span>
                            </button>
                          </li>
                        ))}
                      </ul>
                    </details>
                  )}
                </div>
              )
            })}
          </div>
        )
      })()}

      <TransferredLeadsCard />

      <Modal open={reasonFor !== null} onClose={() => setReasonFor(null)} size="sm"
        title={reasonFor?.stage === 'lost' ? 'Why this lead was lost' : 'How this lead was enrolled'}>
        {reasonFor && (
          <div className="space-y-2 text-sm">
            <p className="font-medium text-gray-900">{reasonFor.contact?.name || reasonFor.contact?.phone || `Lead #${reasonFor.id}`}</p>
            <p className="text-xs text-gray-500">
              {reasonFor.stage === 'lost' ? 'Marked lost' : 'Enrolled'}{(reasonFor.stage === 'lost' ? reasonFor.lost_at : reasonFor.enrolled_at) ? ` on ${shortWhen((reasonFor.stage === 'lost' ? reasonFor.lost_at : reasonFor.enrolled_at) as string)}` : ''}
              {(reasonFor.assigned_to as any)?.name ? ` · ${(reasonFor.assigned_to as any).name}` : ''}
            </p>
            <div className={`rounded-lg border px-3 py-2 whitespace-pre-wrap ${reasonFor.close_reason ? 'border-gray-200 bg-gray-50 text-gray-800' : 'border-dashed border-gray-200 text-gray-400'}`}>
              {reasonFor.close_reason || (reasonFor.stage === 'lost' ? 'No reason was noted when this lead was marked lost.' : 'No note was added when this lead was enrolled.')}
            </div>
          </div>
        )}
      </Modal>

      {/* Stages — tap one to list its leads */}
      {analytics && (
        <div className="grid grid-cols-3 lg:grid-cols-5 gap-3">
          {STAGES.map((s) => (
            <button key={s} type="button" onClick={() => { setStage(stage === s ? '' : s); setCard(''); setPage(1) }} aria-pressed={stage === s}
              className={`text-left rounded-xl border p-3 transition-colors ${stage === s ? 'border-brand-500 ring-1 ring-brand-500 bg-brand-50/40' : 'border-gray-200 bg-white hover:bg-gray-50'}`}>
              <span className="block text-[11px] font-medium uppercase tracking-wide text-gray-500">{stageConfig[s].label}</span>
              <span className="text-2xl font-bold text-gray-900">{fmt.number((analytics.by_stage as any)?.[s] ?? 0)}</span>
            </button>
          ))}
        </div>
      )}

      {Object.keys(urlExtra).length > 0 && (
        <div className="flex items-center gap-2 rounded-lg border border-brand-200 bg-brand-50 px-3 py-2 text-xs text-brand-800" data-testid="dashboard-filter-chip">
          <span>🎯 Showing the leads behind a dashboard card</span>
          <button className="ml-auto font-medium hover:underline" onClick={() => navigate('/crm/leads')}>Clear ✕</button>
        </div>
      )}

      {/* Filters */}
      <div className="flex flex-wrap items-end gap-3">
        <input className="input max-w-xs" placeholder="Search name, phone..." value={search}
          onChange={(e) => { setSearch(e.target.value); setPage(1) }} />
        <button type="button" onClick={() => { setOnlyStarred((v) => !v); setPage(1) }} aria-pressed={onlyStarred}
          className={`flex items-center gap-1.5 rounded-lg border px-3 py-2 text-sm transition-colors ${onlyStarred ? 'border-amber-300 bg-amber-50 text-amber-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>
          <span className={onlyStarred ? 'text-amber-500' : 'text-gray-400'}>{onlyStarred ? '★' : '☆'}</span> Starred ({fmt.number((analytics as any)?.starred ?? 0)})
        </button>
        <select className="select max-w-[180px]" value={stage} onChange={(e) => { setStage(e.target.value); setPage(1) }}>
          <option value="">All stages</option>
          {STAGES.map((s) => <option key={s} value={s}>{stageConfig[s].label}</option>)}
        </select>
        <select className="select max-w-[200px]" value={categoryFilter} onChange={(e) => { setCategoryFilter(e.target.value); setPage(1) }} data-testid="lead-category-filter">
          <option value="">All categories</option>
          {categories.map((c) => <option key={c} value={c}>{c}</option>)}
        </select>
        <select className="select max-w-[200px]" value={sourceFilter} onChange={(e) => { setSourceFilter(e.target.value); setPage(1) }}>
          <option value="">All sources</option>
          {Object.entries(sources).map(([k, s]) => <option key={k} value={k}>{s.icon} {s.label}</option>)}
        </select>
        {!onlyMine && <select className="select max-w-[200px]" value={assignedFilter} onChange={(e) => { setAssignedFilter(e.target.value); setPage(1) }}>
          <option value="">Everyone's leads</option>
          {counsellors.map((c) => <option key={c.id} value={c.id}>{c.name} — all stages</option>)}
        </select>}
        {assignedFilter && !onlyMine && (
          <Link to={`/crm/leads/staff/${pid(assignedFilter)}`} className="text-xs text-brand-600 hover:underline mb-1.5">
            Open as page →
          </Link>
        )}
        <DateRangePicker label="Created between" from={createdFrom} to={createdTo}
          onChange={(f, t) => { setCreatedFrom(f); setCreatedTo(t); setPage(1) }} />
        <DateRangePicker label="Closed between" from={closedFrom} to={closedTo}
          onChange={(f, t) => { setClosedFrom(f); setClosedTo(t); setPage(1) }} />
      </div>

      {/* what is filtering the list right now — one badge each, ✕ removes just that one */}
      {(() => {
        const CARD_LABEL: Record<string, string> = {
          unassigned: 'Unassigned', assigned: 'Assigned', lost_unowned: 'Lost, no owner', new: onlyMine ? 'Assigned to you today' : 'New today', new_assigned: 'New today · Assigned', new_unassigned: 'New today · Unassigned', new_stage_new: 'New today · New', new_stage_follow_up: 'New today · Follow-ups', new_stage_enrolled: 'New today · Converted',
          new_pending: 'Pending (New)', contacts: "Today's contacts", contacts_pending: "Contacts · Pending", contacts_done: 'Contacts · Completed',
          fu_today: "Today's follow-ups", fu_today_pending: "Today's follow-ups · Pending", fu_today_done: "Today's follow-ups · Completed",
          fu_missed: 'Missed follow-ups', fu_missed_pending: 'Missed follow-ups · Pending', fu_missed_done: 'Missed follow-ups · Completed late',
        }
        const mineId = (urlMine || onlyMine) && me ? String(me.id) : ''
        const dr = (a: string, b: string) => (a && b ? (a === b ? a : `${a} → ${b}`) : a ? `from ${a}` : `until ${b}`)
        const chips: { k: string; label: string; clear: () => void }[] = []
        if (card) chips.push({ k: 'card', label: CARD_LABEL[card] ?? card, clear: () => setCard('') })
        if (stage) chips.push({ k: 'stage', label: `Stage: ${stageConfig[stage as LeadStage]?.label ?? stage}`, clear: () => setStage('') })
        if (categoryFilter) chips.push({ k: 'cat', label: `Category: ${categoryFilter}`, clear: () => setCategoryFilter('') })
        if (sourceFilter) chips.push({ k: 'src', label: `Source: ${sources[sourceFilter]?.label ?? sourceFilter}`, clear: () => setSourceFilter('') })
        if (assignedFilter && assignedFilter !== mineId) chips.push({ k: 'staff', label: `Staff: ${counsellors.find((c) => String(c.id) === assignedFilter)?.name ?? '#' + assignedFilter}`, clear: () => setAssignedFilter(mineId) })
        if (createdFrom || createdTo) chips.push({ k: 'created', label: `Created ${dr(createdFrom, createdTo)}`, clear: () => { setCreatedFrom(''); setCreatedTo('') } })
        if (closedFrom || closedTo) chips.push({ k: 'closed', label: `Closed ${dr(closedFrom, closedTo)}`, clear: () => { setClosedFrom(''); setClosedTo('') } })
        if (onlyStarred) chips.push({ k: 'star', label: '★ Starred', clear: () => setOnlyStarred(false) })
        if (search.trim()) chips.push({ k: 'q', label: `Search: “${search.trim()}”`, clear: () => setSearch('') })
        if (!chips.length) return null
        return (
          <div className="flex flex-wrap items-center gap-2" data-testid="active-filters">
            <span className="text-xs text-gray-400">Showing:</span>
            {chips.map((c) => (
              <span key={c.k} className="inline-flex items-center gap-1 rounded-full border border-brand-200 bg-brand-50 pl-2.5 pr-1 py-0.5 text-xs font-medium text-brand-700">
                {c.label}
                <button type="button" aria-label={`Remove filter ${c.label}`} onClick={() => { c.clear(); setPage(1) }} className="flex h-4 w-4 items-center justify-center rounded-full text-brand-500 hover:bg-brand-100">✕</button>
              </span>
            ))}
            {chips.length > 1 && <button type="button" className="text-xs text-gray-500 hover:underline" onClick={() => { setCard(''); setStage(''); setCategoryFilter(''); setSourceFilter(''); setAssignedFilter(mineId); setCreatedFrom(''); setCreatedTo(''); setClosedFrom(''); setClosedTo(''); setOnlyStarred(false); setSearch(''); setPage(1) }}>Clear all</button>}
          </div>
        )
      })()}

      <Modal open={showAutoAssign} onClose={() => setShowAutoAssign(false)} title="Auto assign leads">
        <div className="space-y-3">
          <p className="text-sm text-gray-500">
            {selectedIds.size > 0 ? `Assign the ${selectedIds.size} selected lead(s)` : 'Assign every unassigned open lead'} to available staff. Which method should pick the staff member?
          </p>
          {(['algorithm', 'round_robin'] as const).map(s => (
            <label key={s} className={`flex items-start gap-2 text-sm rounded-lg border p-3 ${autoStrategy === s ? 'border-brand-400 bg-brand-50' : 'border-gray-200'} ${allowedMethods.includes(s) ? 'cursor-pointer' : 'cursor-not-allowed opacity-50'}`}>
              <input type="radio" name="auto-strategy" className="mt-0.5" disabled={!allowedMethods.includes(s)} checked={autoStrategy === s} onChange={() => setAutoStrategy(s)} />
              <span>{s === 'algorithm'
                ? <><b>Weighted algorithm</b> — scores every available agent (availability, capacity, performance, workload) and picks the top scorer</>
                : <><b>Simple round robin</b> — the least-loaded, longest-idle available agent</>}</span>
            </label>
          ))}
          <div className="rounded-lg border border-gray-200 p-3 space-y-2">
            <p className="text-sm font-medium text-gray-700">Who can get these leads?</p>
            <label className="flex items-start gap-2 text-sm cursor-pointer"><input type="radio" className="mt-0.5" checked={poolRules} onChange={() => setPoolRules(true)} />
              <span><b>Follow my routing rules</b> — category / campaign rules and the default pool from Assignment Rules</span></label>
            <label className="flex items-start gap-2 text-sm cursor-pointer"><input type="radio" className="mt-0.5" checked={!poolRules} onChange={() => setPoolRules(false)} />
              <span><b>Choose now</b> — all staff, attendance-online staff, or the staff you pick. They get the leads even if they are marked offline (their lead limit still applies); the routing rules are ignored for this run</span></label>
            {!poolRules && <StaffScopePicker scope={poolScope} staffIds={poolIds} staff={counsellors} onChange={(s, ids) => { setPoolScope(s); setPoolIds(ids) }} />}
          </div>
          <label className="flex items-start gap-2 text-sm cursor-pointer rounded-lg border border-gray-200 p-3"><input type="checkbox" className="mt-0.5" checked={autoNotify} onChange={e => setAutoNotify(e.target.checked)} />
            <span><b>Notify the staff</b> — send each person a push / WhatsApp alert for the leads they get. Untick to assign without any notification (the leads just appear in their list).</span></label>
          <div className="flex justify-end gap-2 pt-2">
            <Button variant="secondary" onClick={() => setShowAutoAssign(false)}>Cancel</Button>
            <Button onClick={handleAutoAssign} loading={autoAssigning}>Assign now</Button>
          </div>
        </div>
      </Modal>

      <Modal open={!!autoReport} onClose={() => setAutoReport(null)} title="Auto-assign report">
        {autoReport && (
          <div className="space-y-3">
            <p className="text-sm"><b className="text-green-700">{autoReport.assigned}</b> lead(s) placed{autoReport.skipped > 0 && <> · <b className="text-amber-600">{autoReport.skipped}</b> left unassigned</>}.</p>
            {autoReport.reasons.length > 0 ? <ul className="text-sm text-gray-700 list-disc pl-5 space-y-1">{autoReport.reasons.map((r, i) => <li key={i}>{r}</li>)}</ul> : <p className="text-sm text-gray-500">No reason was found — check the staff pool and their lead limits.</p>}
            <p className="text-xs text-gray-400">This report is also kept under Assignment Rules → Auto-assign report.</p>
            <div className="flex justify-end"><Button onClick={() => setAutoReport(null)}>Close</Button></div>
          </div>)}
      </Modal>

      <Modal open={showRecall} onClose={() => setShowRecall(false)} title="Recall pending leads">
        <div className="space-y-3">
          <p className="text-sm text-gray-500">Take leads back from staff so they become <b>unassigned</b> again. Open assignments are cancelled and each person's open-lead count goes down.</p>
          <label className="flex items-start gap-2 text-sm cursor-pointer"><input type="checkbox" className="mt-0.5" checked={recallUntouched} onChange={e => setRecallUntouched(e.target.checked)} />
            <span><b>Only leads nobody has worked on</b> — still “New”, no follow-up, no call logged. Untick to recall every open assigned lead.</span></label>
          <div className="grid grid-cols-2 gap-3">
            <div><p className="text-xs text-gray-500 mb-1">From staff member</p><StaffPicker staff={counsellors} value={recallStaff} onChange={setRecallStaff} placeholder="Everyone" /></div>
            <label className="text-xs text-gray-500">Assigned more than (hours ago)
              <input type="number" min={1} className="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" placeholder="any time" value={recallHours} onChange={e => setRecallHours(e.target.value)} /></label>
          </div>
          {recallStaff && <button className="text-xs text-gray-400 hover:underline" onClick={() => setRecallStaff('')}>Clear staff filter</button>}
          <div className="rounded-lg bg-gray-50 border border-gray-200 p-3 text-sm">
            {recallPreview === null ? <span className="text-gray-400">Counting…</span> : recallPreview.count === 0 ? <span className="text-gray-500">No leads match.</span> : (
              <>
                <p className="font-medium text-gray-800">{recallPreview.count} lead(s) will be recalled</p>
                <ul className="mt-1 text-xs text-gray-500 space-y-0.5">{recallPreview.sample.slice(0, 5).map(s => <li key={s.id}>{s.name} · with {s.staff}</li>)}{recallPreview.count > 5 && <li>…and {recallPreview.count - 5} more</li>}</ul>
              </>
            )}
          </div>
          <p className="text-xs text-gray-400">If “Auto-assign new leads” is on, unassigned leads are picked up again on the next cron run. Switch it off first to hand-pick who gets them.</p>
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={() => setShowRecall(false)}>Cancel</Button>
            <Button variant="danger" onClick={() => doRecall()} loading={recalling} disabled={!recallPreview || recallPreview.count === 0}>Recall {recallPreview?.count ?? ''} lead(s)</Button>
          </div>
        </div>
      </Modal>
      {noteModal}
      <ConfirmModal open={showRecallSelected} title={`Recall ${selectedIds.size} selected lead(s)?`}
        message="They will be taken back from their staff and become unassigned."
        confirmLabel="Recall" confirmVariant="danger" loading={recalling}
        onConfirm={() => doRecall([...selectedIds])} onCancel={() => setShowRecallSelected(false)} />

      <Modal open={switchReason !== null} onClose={() => setSwitchReason(null)} title="Request to switch leads" size="sm">
        <div className="space-y-3">
          <p className="text-sm text-gray-600">{selectedIds.size} lead(s) will move to the chosen employee once a manager approves.</p>
          <textarea className="input w-full" rows={3} maxLength={500} autoFocus placeholder="Why should these leads move? (e.g. different language, on leave)" value={switchReason ?? ''} onChange={(e) => setSwitchReason(e.target.value)} />
          <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setSwitchReason(null)}>Cancel</Button><Button onClick={sendSwitchRequest} loading={switching}>Send for approval</Button></div>
        </div>
      </Modal>

      {/* Table view */}
      {view === 'table' && (
        <div className="space-y-3">
          {/* Bulk action bar — appears once at least one lead is checked */}
          {selectedIds.size > 0 && (
            <div className="flex flex-wrap items-center gap-3 bg-brand-50 border border-brand-200 rounded-xl px-4 py-2.5">
              <span className="text-sm font-medium text-brand-800 shrink-0">{selectedIds.size} selected</span>
              <div className="w-56"><StaffPicker staff={counsellors} value={switchTarget} onChange={setSwitchTarget} placeholder="Switch to employee…" /></div>
              <Button size="sm" onClick={handleBulkSwitch} loading={switching} disabled={!switchTarget}>{canAssignAll ? 'Move selected' : 'Request switch'}</Button>
              <select className="text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white" value={bulkStage} onChange={(e) => setBulkStage(e.target.value)}>
                <option value="">Set stage…</option>
                {STAGES.map((st) => <option key={st} value={st}>{stageConfig[st].label}</option>)}
              </select>
              <select className="text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white" value={bulkPriority} onChange={(e) => setBulkPriority(e.target.value)}>
                <option value="">Set priority…</option>
                {PRIORITIES.map((k) => <option key={k} value={k}>{priorityConfig[k].label}</option>)}
              </select>
              <div className="relative">
                <button type="button" onClick={() => setCatMenu(o => !o)}
                  className={`text-sm border rounded-lg px-2 py-1.5 bg-white ${bulkCats.length || bulkCatMode === 'clear' ? 'border-brand-400 text-brand-700' : 'border-gray-200'}`}>
                  {bulkCatMode === 'clear' ? '✕ Remove all categories' : bulkCats.length ? `📂 ${bulkCats.length} categor${bulkCats.length > 1 ? 'ies' : 'y'} · ${bulkCatMode}` : '📂 Set categories…'} ▾
                </button>
                {catMenu && (
                  <div className="absolute z-30 mt-1 w-72 rounded-xl border border-gray-200 bg-white shadow-lg p-3 space-y-2">
                    <div className="flex gap-1 text-xs">
                      {([['add', 'Add'], ['replace', 'Replace'], ['remove', 'Remove']] as const).map(([m, l]) => (
                        <button key={m} type="button" onClick={() => setBulkCatMode(m)} className={`flex-1 rounded-md py-1 ${bulkCatMode === m ? 'bg-brand-600 text-white' : 'bg-gray-100 text-gray-600'}`}>{l}</button>
                      ))}
                    </div>
                    <p className="text-[11px] text-gray-400">{bulkCatMode === 'add' ? 'Adds these to what each lead already has.' : bulkCatMode === 'replace' ? 'Each lead keeps exactly these categories.' : bulkCatMode === 'remove' ? 'Takes these off each lead.' : 'Takes every category off each lead.'}</p>
                    <input className="w-full border border-gray-200 rounded-lg px-2 py-1 text-xs" placeholder="Search categories…" value={catSearch} onChange={e => setCatSearch(e.target.value)} />
                    <div className="max-h-48 overflow-y-auto divide-y divide-gray-50">
                      {categories.filter(c => c.toLowerCase().includes(catSearch.toLowerCase())).map(c => (
                        <label key={c} className="flex items-center gap-2 px-1 py-1.5 text-sm cursor-pointer hover:bg-gray-50">
                          <input type="checkbox" checked={bulkCats.includes(c)} onChange={() => { setBulkCatMode(m => m === 'clear' ? 'add' : m); setBulkCats(cs => cs.includes(c) ? cs.filter(x => x !== c) : [...cs, c]) }} />{c}
                        </label>
                      ))}
                      {categories.length === 0 && <p className="text-xs text-gray-400 py-2">No categories yet.</p>}
                    </div>
                    <div className="flex items-center justify-between text-xs">
                      <button type="button" className="text-red-500 hover:underline" onClick={() => { setBulkCats([]); setBulkCatMode('clear') }}>✕ Remove all categories</button>
                      <button type="button" className="text-gray-400 hover:underline" onClick={() => { setBulkCats([]); setBulkCatMode('add') }}>Reset</button>
                      <button type="button" className="text-brand-600 hover:underline" onClick={() => setCatMenu(false)}>Done</button>
                    </div>
                  </div>
                )}
              </div>
              <Button size="sm" onClick={handleBulkStatus} loading={bulkUpdating} disabled={!bulkStage && !bulkPriority && !bulkCats.length && bulkCatMode !== 'clear'}>Apply to {selectedIds.size}</Button>
              {canRecall && <Button size="sm" variant="secondary" onClick={() => setShowRecallSelected(true)}>↩ Recall selected</Button>}
              <Button size="sm" variant="danger" onClick={() => setShowBulkDelete(true)}>Delete selected</Button>
              <button onClick={() => setSelectedIds(new Set())} className="text-xs text-gray-400 hover:underline ml-auto">Clear selection</button>
            </div>
          )}

          <div className="card">
            {loading ? <TableSkeleton rows={8} cols={7} /> : list.length === 0 ? (
              <EmptyState icon="🎯" title="No leads yet" desc="Leads are auto-created when contacts reply to your flow" />
            ) : (
              <>
                <div className="table-wrapper">
                  <table className="table">
                    <thead><tr>
                      <th className="w-8"><input type="checkbox" checked={selectedIds.size === list.length} onChange={toggleSelectAll} /></th>
                      <th>Contact</th><th>Product / service</th><th>Stage</th><th>Priority</th><th>Category</th><th>Source</th>{showAssignee && <th>Original owner</th>}{showAssignee && <th>Current owner</th>}{showAssignee && <th>Follow-up</th>}{showAssignee && <th>Closer</th>}<th>Created</th><th>Last activity</th><th className="sticky right-0 z-10 bg-gray-50 shadow-[-6px_0_6px_-6px_rgba(0,0,0,0.15)]">Actions</th>
                    </tr></thead>
                    <tbody>
                      {list.map((l) => {
                        const pc = priorityConfig[l.priority]
                        return (
                          <tr key={l.id} className={selectedIds.has(l.id) ? 'bg-brand-50/40' : ''}>
                            <td><input type="checkbox" checked={selectedIds.has(l.id)} onChange={() => toggleSelect(l.id)} /></td>
                            <td>
                              <p className="font-medium text-gray-900"><StarButton on={!!l.starred} onClick={() => void toggleStar(l)} /> <Link to={`/crm/leads/${pid(l.id)}`} className="hover:text-brand-700 hover:underline">{l.contact?.name || '—'}</Link></p>
                              <p className="text-xs text-gray-400 font-mono">{phoneLabel(l.contact)}</p>
                              {!!l.repeat_count && l.repeat_count > 0 && (
                                <button type="button" title="Same person enquired again — click to see all their leads"
                                  onClick={() => { setSearch(l.contact?.phone || ''); setPage(1) }}
                                  className="mt-0.5 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-700 hover:bg-amber-100">🔁 {l.repeat_count} more lead{l.repeat_count > 1 ? 's' : ''}</button>)}
                            </td>
                            <td className="text-xs">{l.listing?.title ? <span className="rounded-md bg-indigo-50 px-2 py-0.5 font-medium text-indigo-700" title="Product / service enquired">{l.listing.title}</span> : <span className="text-gray-300">—</span>}</td>
                            <td>
                              {/* the stage is read-only here — it is moved from the lead's own page (tap a pipeline step) */}
                              <span className={`badge ${stageConfig[l.stage].badge}`} data-testid="lead-stage-badge">{stageConfig[l.stage].label}</span>
                              {(l.stage === 'enrolled' || l.stage === 'lost') && (l.verified_at
                                ? <span className="ml-1 rounded-full bg-green-100 px-1.5 py-0.5 text-[10px] font-medium text-green-700" title="Approved">✓ Approved</span>
                                : l.verification_rejected_at
                                  ? <span className="ml-1 rounded-full bg-red-100 px-1.5 py-0.5 text-[10px] font-medium text-red-700" title="Approval rejected">✕ Rejected</span>
                                  : <span className="ml-1 rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700" title="Waiting for review and approval">⏳ Confirmation pending</span>)}
                              {/* when it was last contacted, and when the next follow-up is due (red once it is overdue) */}
                              {l.stage === 'enrolled' || l.stage === 'lost' ? (
                                // closed: when it closed, and an ⓘ that opens the reason it was given
                                <div className="mt-1 flex items-center gap-1 text-[10px] leading-tight" data-testid="lead-closed-info">
                                  <span className={l.stage === 'lost' ? 'text-red-600' : 'text-green-700'}>{l.stage === 'lost' ? '📅 Lost on' : '📅 Enrolled on'} {(l.stage === 'lost' ? l.lost_at : l.enrolled_at) ? shortWhen((l.stage === 'lost' ? l.lost_at : l.enrolled_at) as string) : '—'}</span>
                                  <button type="button" onClick={() => setReasonFor(l)} aria-label={l.stage === 'lost' ? 'Why was this lead lost?' : 'Enrollment note'}
                                    className="inline-flex h-4 w-4 items-center justify-center rounded-full border border-gray-300 text-[9px] font-semibold text-gray-500 hover:bg-gray-100">i</button>
                                </div>
                              ) : (
                                <div className="mt-1 space-y-0.5 text-[10px] leading-tight" data-testid="lead-contact-times">
                                  <p className="text-gray-500" title="Last contacted">📞 {l.last_contact_at ? shortWhen(l.last_contact_at) : l.stage === 'new' ? 'Not contacted yet' : 'No call logged'}</p>
                                  <p className={l.next_follow_up_at && new Date(l.next_follow_up_at).getTime() < Date.now() ? 'text-red-600' : 'text-amber-600'} title="Next follow-up">🔁 {l.next_follow_up_at ? shortWhen(l.next_follow_up_at) : 'No follow-up set'}</p>
                                </div>
                              )}
                            </td>
                            <td><span className={`badge ${pc.badge}`}>{pc.label}</span></td>
                            <td className="text-xs text-gray-600">{(l.categories?.length ? l.categories : l.category ? [l.category] : []).length
                          ? <div className="flex flex-wrap gap-1">{(l.categories?.length ? l.categories : [l.category as string]).map((c) => <span key={c} className="rounded-full bg-gray-100 px-2 py-0.5 text-[11px]">{c}</span>)}</div> : '—'}</td>
                            <td className="text-xs">
                              {l.source ? (
                                <span className="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-gray-700" title={l.origin_label ?? ''}>
                                  {sources[l.source]?.icon ?? '•'} {l.source_label ?? sources[l.source]?.label ?? l.source}
                                </span>
                              ) : <span className="text-gray-300">Unknown</span>}
                              {l.origin_label && <p className="mt-0.5 max-w-[140px] truncate text-[11px] text-gray-400">{l.origin_label}</p>}
                            </td>
                            {showAssignee && <td className="text-xs text-gray-600">{l.original_owner?.name || <span className="text-gray-300">—</span>}</td>}
                            {showAssignee && <td className="text-xs text-gray-600">{l.assigned_to?.name || <span className="text-gray-300">Unassigned</span>}</td>}
                            {showAssignee && <td className="text-xs text-gray-600">{(l.follow_up_user ?? (l as any).roles?.follow_up?.[0] ?? l.assigned_to)?.name || <span className="text-gray-300">—</span>}{(l as any).roles?.follow_up?.length > 1 && <span className="ml-1 text-[10px] text-gray-400">+{(l as any).roles.follow_up.length - 1}</span>}</td>}
                            {showAssignee && <td className="text-xs text-gray-600">{(l as any).roles?.closer?.map((x: any) => x.name).join(', ') || <span className="text-gray-300">—</span>}</td>}
                            <td className="text-xs text-gray-500 whitespace-nowrap">{fmt.datetime(l.created_at)}</td>
                            <td className="text-xs text-gray-500 whitespace-nowrap" title={l.last_activity_at ? new Date(l.last_activity_at).toLocaleString() : ''}>{l.last_activity_at ? fmt.relative(l.last_activity_at) : '—'}</td>
                            <td className="sticky right-0 z-10 bg-white shadow-[-6px_0_6px_-6px_rgba(0,0,0,0.15)]">   {/* stays in view when the table scrolls sideways on narrower screens */}
                              <div className="flex gap-2 whitespace-nowrap">
                                <Link to={`/crm/leads/${pid(l.id)}`} className="text-xs text-blue-600 hover:underline">View</Link>
                                {(l.contact as any)?.phone && (l.contact as any)?.phone_is_real !== false && <>
                                  <button title="Call (the outcome is asked afterwards)" onClick={() => startCall({ leadId: l.id, name: l.contact?.name || l.contact?.phone || `Lead #${l.id}`, phone: `+${String((l.contact as any).phone).replace(/\D+/g, '')}` })} className="leading-none"><CallIcon size={20} /></button>
                                  <a title="WhatsApp" href={`https://wa.me/${String((l.contact as any).phone).replace(/\D+/g, '')}`} target="_blank" rel="noreferrer" className="leading-none"><WhatsAppIcon size={20} /></a>
                                </>}
                                {adminTools && <button onClick={() => { setShowAssign(l); setAssignUserId('') }} className="text-xs text-brand-600 hover:underline">Assign</button>}   {/* a salesperson asks for a transfer instead */}
                              </div>
                            </td>
                          </tr>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <label className="flex items-center gap-2 text-xs text-gray-500">Leads per page
                    <select className="text-sm border border-gray-200 rounded-lg px-2 py-1" value={perPage} onChange={(e) => { setPerPage(+e.target.value); setPage(1) }}>
                      {[10, 20, 50, 100].map((n) => <option key={n} value={n}>{n}</option>)}
                    </select>
                  </label>
                  <div className="flex-1"><Pagination page={page} lastPage={Math.ceil(total / perPage)} total={total} perPage={perPage} onChange={setPage} /></div>
                </div>
              </>
            )}
          </div>
        </div>
      )}

      {/* Kanban view — drag a card to another column to change its stage */}
      {view === 'kanban' && (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500">
            <span>Drag a card to another column to change its stage. Each column loads its own leads.</span>
            <span className="flex items-center gap-3">
              <label className="flex items-center gap-2">Cards per column
                <select className="text-sm border border-gray-200 rounded-lg px-2 py-1" value={kanbanPer} onChange={(e) => setKanbanPer(+e.target.value)}>
                  {[10, 20, 50, 100].map((n) => <option key={n} value={n}>{n}</option>)}
                </select>
              </label>
              <button type="button" onClick={loadKanban} className="text-brand-600 hover:underline">↻ Refresh</button>
            </span>
          </div>
          <DndContext sensors={sensors} onDragEnd={(e) => void handleDragEnd(e)}>
            <div className="flex gap-4 overflow-x-auto pb-4">
              {kanbanStages.map((st) => (
                <KanbanColumn key={st} stage={st} col={colOf(st)} sources={sources} onStar={(l) => void toggleStar(l)}
                  stageUpdating={stageUpdating} onCardClick={(l) => navigate(`/crm/leads/${pid(l.id)}`)}
                  onLoadMore={() => void fetchColumn(st, colOf(st).page + 1)} />
              ))}
            </div>
          </DndContext>
        </div>
      )}

      <ConfirmModal
        open={showBulkDelete}
        title={`Delete ${selectedIds.size} lead(s)?`}
        message="This permanently removes the selected leads. Their contacts are kept."
        confirmLabel="Delete all" confirmVariant="danger"
        loading={bulkDeleting}
        onConfirm={handleBulkDeleteSelected}
        onCancel={() => setShowBulkDelete(false)}
      />

      {/* Assign modal */}
      <Modal open={!!showAssign} onClose={() => setShowAssign(null)} title="Assign lead" size="sm"
        footer={<><Button variant="secondary" onClick={() => setShowAssign(null)}>Cancel</Button><Button onClick={handleAssign} loading={assigning}>Assign</Button></>}>
        <select className="select w-full" value={assignUserId} onChange={(e) => setAssignUserId(e.target.value)}>
          <option value="">— Select staff member —</option>
          {counsellors.map((c) => (
            <option key={c.id} value={c.id}>{c.name} ({c.capacity?.active}/{c.capacity?.max} leads)</option>
          ))}
        </select>
      </Modal>

      {/* Import modal */}
      <Modal open={showImport} onClose={() => setShowImport(false)} title="Import leads (CSV)" size="md"
        footer={
          <>
            <Button variant="secondary" onClick={() => setShowImport(false)}>Cancel</Button>
            <Button onClick={handleImport} loading={importing} disabled={!csvFile}>Import</Button>
          </>
        }
      >
        <div className="space-y-4">
          <div className="flex border-b border-gray-200" role="tablist">
            {([['with', 'With country code'], ['without', 'Without country code']] as const).map(([id, label]) => (
              <button key={id} role="tab" aria-selected={impMode === id} onClick={() => setImpMode(id)}
                className={`px-3 py-2 text-sm -mb-px border-b-2 ${impMode === id ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500'}`}>{label}</button>
            ))}
          </div>
          <p className="text-xs text-gray-500">
            {impMode === 'with'
              ? 'Numbers in the file already start with the country code (e.g. 919812345678).'
              : <>Numbers are local (e.g. 9812345678) — this country code is added: <input value={impCountry} onChange={(e) => setImpCountry(e.target.value.replace(/\D/g, '').slice(0, 4))} className="input !w-16 !py-0.5 !px-2 inline-block mx-1" /></>}
          </p>
          <div className="grid grid-cols-2 gap-3">
            <label className="text-xs text-gray-600">Lead stage
              <select className="input mt-1" value={imp.stage} onChange={(e) => setImp({ ...imp, stage: e.target.value })}>
                {STAGES.map((x) => <option key={x} value={x}>{stageConfig[x]?.label ?? x}</option>)}
              </select></label>
            <label className="text-xs text-gray-600">Priority
              <select className="input mt-1" value={imp.priority} onChange={(e) => setImp({ ...imp, priority: e.target.value })}>
                {PRIORITIES.map((x) => <option key={x} value={x}>{priorityConfig[x].label}</option>)}
              </select></label>
            <label className="text-xs text-gray-600">Lead category
              <input className="input mt-1" placeholder="e.g. Admissions" value={imp.category} onChange={(e) => setImp({ ...imp, category: e.target.value })} /></label>
            <label className="text-xs text-gray-600">Lead source
              <input className="input mt-1" value={imp.source} onChange={(e) => setImp({ ...imp, source: e.target.value })} /></label>
            <label className="text-xs text-gray-600 col-span-2">Assign to staff
              <select className="input mt-1" value={imp.assign_to} onChange={(e) => setImp({ ...imp, assign_to: e.target.value })}>
                <option value="">Leave unassigned</option>
                {counsellors.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select></label>
          </div>
          <div className="flex justify-end">
            <button onClick={downloadSampleCsv} className="text-xs text-brand-600 hover:underline">↓ Download sample CSV</button>
          </div>
          <div className="bg-gray-50 border-2 border-dashed border-gray-200 rounded-xl p-6 text-center">
            <input type="file" accept=".csv,.txt" onChange={(e) => setCsvFile(e.target.files?.[0] || null)} className="hidden" id="lead-csv-input" />
            <label htmlFor="lead-csv-input" className="cursor-pointer">
              <p className="text-2xl mb-2">📂</p>
              <p className="text-sm font-medium text-gray-700">{csvFile ? csvFile.name : 'Click to select CSV file'}</p>
              <p className="text-xs text-gray-400 mt-1">Needs a phone column — <strong>phone</strong>, <strong>contact number</strong> and <strong>mobile</strong> all work. Also read: name / client name, email, address, pincode, state, district, category, stage, priority, cost, remarks.</p>
            </label>
          </div>
          <p className="text-xs text-blue-700">Limit: 1000 rows per file. A contact is matched (or created) by phone; a lead already open for that contact is skipped.</p>
        </div>
      </Modal>

      {/* Create modal */}
      <DuplicateLeadPrompt open={dup !== null} lead={dup?.lead ?? null} customer={dup?.customer} defaultNote={dup?.note} onClose={() => setDup(null)} />

      <Modal open={showCreate} onClose={resetCreate} title="Add lead" size="md"
        footer={
          <>
            <Button variant="secondary" onClick={resetCreate}>Cancel</Button>
            <Button onClick={handleCreate} loading={creating} disabled={phoneCheck === 'idle' || phoneCheck === 'checking' || phoneCheck === 'none' || phoneCheck === 'pick'}>Create lead</Button>
          </>
        }>
        <div className="space-y-3">
          <div>
            <span className="label">Customer phone number *</span>
            <input className="input w-full mt-1 font-mono" inputMode="tel" autoFocus placeholder="e.g. 9876543210 or +91 98765 43210"
              value={contactQuery} onChange={(e) => setContactQuery(e.target.value)} />
            <p className={`text-xs mt-1 ${phoneCheck === 'existing' ? 'text-green-600' : phoneCheck === 'new' ? 'text-amber-600' : 'text-gray-400'}`}>
              {phoneCheck === 'idle' && 'Type at least 5 digits of the number — we look for this customer in your contacts.'}
              {phoneCheck === 'none' && 'No customer matches these digits yet — keep typing.'}
              {phoneCheck === 'checking' && 'Checking contacts…'}
              {phoneCheck === 'pick' && `${contactResults.length} customer${contactResults.length === 1 ? '' : 's'} found — pick one, or keep typing the full number.`}
              {phoneCheck === 'existing' && '✓ Existing contact found — details filled in. You can edit them.'}
              {phoneCheck === 'new' && 'New number — a new contact will be added with the details below.'}
            </p>
            {phoneCheck === 'pick' && (
              <ul className="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                {contactResults.map((c) => (
                  <li key={c.id}>
                    <button type="button" className="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-gray-50"
                      onClick={() => { setSelectedContact(c); setContactQuery(String(c.phone ?? '')); setNewContactName(c.name ?? ''); setNewContactEmail(c.email ?? ''); setContactResults([]); setPhoneCheck('existing') }}>
                      <span className="font-medium text-gray-900">{c.name || 'Unnamed customer'}</span><span className="font-mono text-xs text-gray-500">{c.phone}</span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
            {(phoneCheck === 'existing' || phoneCheck === 'new') && (
              <div className="grid grid-cols-2 gap-2 mt-2">
                <input className="input w-full" placeholder="Customer name" value={newContactName} onChange={(e) => setNewContactName(e.target.value)} />
                <input className="input w-full" placeholder="Email (optional)" value={newContactEmail} onChange={(e) => setNewContactEmail(e.target.value)} />
              </div>
            )}
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <span className="label">Priority</span>
              <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1.5" role="radiogroup" aria-label="Priority">
                {([['low', 'Low', '#16a34a'], ['medium', 'Medium', '#f59e0b'], ['high', 'High', '#dc2626']] as const).map(([v, l, col]) => {
                  const on = createForm.priority === v
                  return (
                    <button key={v} type="button" role="radio" aria-checked={on} onClick={() => setCreateForm((f) => ({ ...f, priority: v }))} className="flex items-center gap-2 text-sm text-gray-700">
                      <span className="flex h-4 w-4 items-center justify-center rounded-full border-2" style={{ borderColor: col }}>{on && <span className="h-2 w-2 rounded-full" style={{ background: col }} />}</span>
                      <span className={on ? 'font-medium text-gray-900' : ''}>{l}</span>
                    </button>
                  )
                })}
              </div>
            </div>
            <div>
              <span className="label">Category</span>
              <select className="select w-full mt-1" value={createForm.category} onChange={(e) => setCreateForm(f => ({ ...f, category: e.target.value }))}>
                <option value="">— None —</option>
                {categories.map((c) => <option key={c} value={c}>{c}</option>)}
              </select>
            </div>
            <div>
              <span className="label">Language</span>
              <input className="input w-full mt-1" maxLength={30} placeholder="Optional — e.g. Malayalam" value={createForm.language} onChange={(e) => setCreateForm(f => ({ ...f, language: e.target.value }))} />
            </div>
          </div>
          <label className="flex items-start gap-2 text-sm text-gray-700">
            <input type="checkbox" className="mt-0.5" checked={addToMine} onChange={(e) => setAddToMine(e.target.checked)} />
            <span><b>Add to my leads</b> <span className="block text-xs text-gray-400">{addToMine ? 'Assigned to you — it appears under My leads.' : 'Not added to your leads. Pick who gets it below, or leave it empty and the assignment rules decide.'}</span></span>
          </label>
          {!addToMine && (
            <div>
              <span className="label">Assign to <span className="text-gray-400 font-normal">(optional)</span></span>
              <select className="select w-full mt-1" value={createForm.assigned_to} onChange={(e) => setCreateForm(f => ({ ...f, assigned_to: e.target.value }))}>
                <option value="">— Let the assignment rules decide —</option>
                {counsellors.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            </div>
          )}
          <div>
            <span className="label">Product / Service <span className="text-gray-400 font-normal">(what the customer enquired about — optional)</span></span>
            {(() => {
              const types = [...new Set(items.map((i) => String(i.type || 'product')))]
              const shown = items.filter((i) => (!itemType || String(i.type || 'product') === itemType) && (!itemQ.trim() || String(i.title).toLowerCase().includes(itemQ.trim().toLowerCase())))
              return (
                <>
                  {types.length > 1 && (
                    <div className="mt-2 flex flex-wrap gap-1.5">
                      {['', ...types].map((t) => (
                        <button key={t || 'all'} type="button" onClick={() => setItemType(t)}
                          className={`rounded-full border px-2.5 py-0.5 text-xs capitalize ${itemType === t ? 'border-brand-600 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>{t || 'All'}</button>
                      ))}
                    </div>
                  )}
                  {items.length > 8 && <input className="input mt-2 w-full" placeholder="Search products / services…" value={itemQ} onChange={(e) => setItemQ(e.target.value)} />}
                  <div className="mt-2 max-h-44 space-y-1.5 overflow-y-auto pr-1" role="radiogroup" aria-label="Product or service">
                    {[{ id: '', title: 'None', price: null as any, type: '' }, ...shown].map((it) => {
                      const val = String(it.id); const on = itemId === val
                      return (
                        <button key={val || 'none'} type="button" role="radio" aria-checked={on} onClick={() => setItemId(val)} className="flex w-full items-center gap-2 text-left text-sm">
                          <span className={`flex h-4 w-4 flex-shrink-0 items-center justify-center rounded-full border-2 ${on ? 'border-brand-600' : 'border-gray-300'}`}>{on && <span className="h-2 w-2 rounded-full bg-brand-600" />}</span>
                          <span className={on ? 'font-medium text-gray-900' : 'text-gray-700'}>{it.title}
                            {it.type && <span className="ml-1.5 rounded bg-gray-100 px-1 text-[10px] uppercase text-gray-500">{it.type}</span>}
                            {it.price ? <span className="text-xs text-gray-400"> · {fmt.currency(it.price)}</span> : null}</span>
                        </button>
                      )
                    })}
                    {shown.length === 0 && items.length > 0 && <p className="text-xs text-gray-400">Nothing matches.</p>}
                  </div>
                </>
              )
            })()}
            <p className="mt-1 text-[11px] text-gray-400">A customer has one open lead at a time — another product / service or channel is added to that lead as a new request, not a second lead.</p>
          </div>
          <div>
            <span className="label">Lead origin <span className="text-gray-400 font-normal">(which number / account / campaign it came from)</span></span>
            <div className="mt-2 space-y-1.5" role="radiogroup" aria-label="Lead origin">
              {origins.map((o) => {
                const on = origin?.type === o.type && origin?.id === o.id
                return (
                  <button key={`${o.type}:${o.id}`} type="button" role="radio" aria-checked={on} onClick={() => { setOrigin(o); setOriginOther(false) }} className="flex w-full items-start gap-2 text-left text-sm">
                    <span className={`mt-0.5 flex h-4 w-4 flex-shrink-0 items-center justify-center rounded-full border-2 ${on ? 'border-brand-600' : 'border-gray-300'}`}>{on && <span className="h-2 w-2 rounded-full bg-brand-600" />}</span>
                    <span><span className={on ? 'font-medium text-gray-900' : 'text-gray-700'}>{o.icon} {o.source_label} · {o.label}</span>{o.sub && <span className="block text-xs text-gray-400">{o.sub}</span>}</span>
                  </button>
                )
              })}
              <button type="button" role="radio" aria-checked={originOther} onClick={() => { setOrigin(null); setOriginOther(true) }} className="flex items-center gap-2 text-sm">
                <span className={`flex h-4 w-4 items-center justify-center rounded-full border-2 ${originOther ? 'border-brand-600' : 'border-gray-300'}`}>{originOther && <span className="h-2 w-2 rounded-full bg-brand-600" />}</span>
                <span className={originOther ? 'font-medium text-gray-900' : 'text-gray-700'}>✏️ Not listed — type it myself</span>
              </button>
            </div>
            {originOther && (
              <div className="mt-2 space-y-2">
                <div className="flex flex-wrap gap-x-4 gap-y-1.5" role="radiogroup" aria-label="Lead source">
                  {Object.entries(sources).map(([k, src]) => {
                    const on = createForm.source === k
                    return (
                      <button key={k} type="button" role="radio" aria-checked={on} onClick={() => setCreateForm((f) => ({ ...f, source: k }))} className="flex items-center gap-1.5 text-xs text-gray-700">
                        <span className={`flex h-3.5 w-3.5 items-center justify-center rounded-full border-2 ${on ? 'border-brand-600' : 'border-gray-300'}`}>{on && <span className="h-1.5 w-1.5 rounded-full bg-brand-600" />}</span>
                        <span className={on ? 'font-medium' : ''}>{src.icon} {src.label}</span>
                      </button>
                    )
                  })}
                </div>
                <input className="input w-full" value={createForm.origin_label} onChange={(e) => setCreateForm((f) => ({ ...f, origin_label: e.target.value }))} placeholder="e.g. Sales line +91…, @handle, Diwali campaign" />
              </div>
            )}
          </div>
          <div>
            <span className="label">Notes</span>
            <textarea className="textarea w-full mt-1" rows={2} value={createForm.notes} onChange={(e) => setCreateForm(f => ({ ...f, notes: e.target.value }))} />
          </div>
          {crmLabels.length > 0 && (
            <div>
              <span className="label">Labels <span className="text-gray-400 font-normal">(added to this customer’s contact{selectedContact ? ' — they keep their current labels' : ''})</span></span>
              <div className="mt-1 flex flex-wrap gap-1.5">
                {crmLabels.map((l) => { const on = labelIds.includes(l.id); const col = l.color || '#6b7280'
                  return <button key={l.id} type="button" onClick={() => setLabelIds((x) => (on ? x.filter((i) => i !== l.id) : [...x, l.id]))}
                    className="text-xs px-2.5 py-1 rounded-full border" style={{ borderColor: col, background: on ? col : 'transparent', color: on ? '#fff' : col, fontWeight: on ? 700 : 500 }}>{l.name}</button> })}
              </div>
            </div>
          )}
        </div>
      </Modal>

      {/* Switch leads: pick a "from" employee, check the specific leads to move, pick "to" */}
      <Drawer open={showReassign} onClose={resetReassign} title="Switch leads between employees" size="lg"
        footer={
          <>
            <Button variant="secondary" onClick={resetReassign}>Cancel</Button>
            <Button onClick={handleBulkReassign} loading={reassigning} disabled={!reassignTo || reassignSelected.size === 0}>
              Move {reassignSelected.size || ''} lead{reassignSelected.size === 1 ? '' : 's'}
            </Button>
          </>
        }>
        <div className="space-y-3">
          <div>
            <span className="label">From</span>
            <div className="mt-1"><StaffPicker staff={counsellors} value={reassignFrom} onChange={(v) => { setReassignFrom(v); setReassignTo('') }} placeholder="Search employee to move leads from…" /></div>
          </div>

          {reassignFrom && (
            <>
              <label className="flex items-center gap-2 text-xs text-gray-500">
                <input type="checkbox" checked={reassignIncludeClosed} onChange={(e) => setReassignIncludeClosed(e.target.checked)} />
                Include closed leads (enrolled / lost)
              </label>

              <div className="border border-gray-200 rounded-lg">
                <div className="flex items-center justify-between px-3 py-2 border-b border-gray-100 bg-gray-50 rounded-t-lg">
                  <label className="flex items-center gap-2 text-xs font-medium text-gray-600">
                    <input type="checkbox"
                      checked={reassignVisible.length > 0 && reassignSelected.size === reassignVisible.length}
                      onChange={toggleReassignSelectAll} />
                    Select all ({reassignVisible.length})
                  </label>
                  <span className="text-xs text-gray-400">{reassignSelected.size} selected</span>
                </div>
                <div className="max-h-[45vh] overflow-y-auto divide-y divide-gray-50">
                  {reassignLoadingLeads ? (
                    <ListSkeleton rows={4} />
                  ) : reassignVisible.length === 0 ? (
                    <p className="p-3 text-sm text-gray-400 text-center">No leads for this employee.</p>
                  ) : reassignVisible.map((l) => (
                    <label key={l.id} className="flex items-center gap-2 px-3 py-2 text-sm cursor-pointer hover:bg-gray-50">
                      <input type="checkbox" checked={reassignSelected.has(l.id)} onChange={() => toggleReassignLead(l.id)} />
                      <span className="flex-1 truncate">{l.contact?.name || formatPhone(l.contact?.phone || '')}</span>
                      <Badge variant="gray">{stageConfig[l.stage].label}</Badge>
                    </label>
                  ))}
                </div>
              </div>

              <div>
                <span className="label">To</span>
                <div className="mt-1"><StaffPicker staff={counsellors} excludeId={reassignFrom} value={reassignTo} onChange={setReassignTo} placeholder="Search employee to move them to…" /></div>
              </div>
            </>
          )}
        </div>
      </Drawer>
    </div>
  )
}

function KanbanColumn({ stage, col, sources, stageUpdating, onCardClick, onLoadMore, onStar }: {
  stage: LeadStage; col: { items: Lead[]; total: number; page: number; loading: boolean }; sources: Record<string, { label: string; icon: string }>
  stageUpdating: number | null; onCardClick: (l: Lead) => void; onLoadMore: () => void; onStar: (l: Lead) => void
}) {
  const { setNodeRef, isOver } = useDroppable({ id: stage })
  const cfg = stageConfig[stage]
  const more = col.total - col.items.length
  return (
    <div ref={setNodeRef} className={`flex-shrink-0 w-64 rounded-xl transition-colors ${isOver ? 'bg-brand-50 ring-2 ring-brand-200' : ''} p-1`}>
      <div className="flex items-center justify-between mb-3 px-1">
        <span className={`badge ${cfg.badge}`}>{cfg.label}</span>
        <span className="text-xs text-gray-400" title="Leads in this stage matching the filters">{col.items.length} / {fmt.number(col.total)}</span>
      </div>
      <div className="space-y-2 min-h-[60px]">
        {col.items.map((l) => (
          <KanbanCard key={l.id} lead={l} sources={sources} busy={stageUpdating === l.id} onClick={() => onCardClick(l)} onStar={() => onStar(l)} />
        ))}
        {col.loading && col.items.length === 0 && <div className="py-6 text-center text-xs text-gray-300">Loading…</div>}
        {!col.loading && col.items.length === 0 && (
          <div className="border-2 border-dashed border-gray-200 rounded-xl py-6 text-center text-xs text-gray-300">Drop here</div>
        )}
        {more > 0 && (
          <button type="button" onClick={onLoadMore} disabled={col.loading}
            className="w-full rounded-lg border border-gray-200 bg-white py-1.5 text-xs text-brand-600 hover:bg-brand-50 disabled:opacity-50">
            {col.loading ? 'Loading…' : `Load more (${fmt.number(more)} left)`}
          </button>)}
      </div>
    </div>
  )
}

/** The star: tap to mark / unmark a lead for yourself. Stops the click so it doesn't open the lead or start a drag. */
function StarButton({ on, onClick, size = 'text-base' }: { on: boolean; onClick: () => void; size?: string }) {
  return (
    <button type="button" aria-label={on ? 'Unstar lead' : 'Star lead'} aria-pressed={on} title={on ? 'Starred — click to unstar' : 'Click to star this lead'}
      onPointerDown={(e) => e.stopPropagation()} onClick={(e) => { e.stopPropagation(); onClick() }}
      className={`${size} leading-none align-middle transition-transform hover:scale-125 ${on ? 'text-amber-500' : 'text-gray-300 hover:text-amber-400'}`}>{on ? '★' : '☆'}</button>
  )
}

function KanbanCard({ lead, sources, busy, onClick, onStar }: { lead: Lead; sources: Record<string, { label: string; icon: string }>; busy: boolean; onClick: () => void; onStar: () => void }) {
  const { attributes, listeners, setNodeRef, transform, isDragging } = useDraggable({ id: lead.id, disabled: busy })
  const style = transform ? { transform: `translate3d(${transform.x}px, ${transform.y}px, 0)` } : undefined
  return (
    <div ref={setNodeRef} style={style} {...listeners} {...attributes} onClick={onClick}
      className={`card p-3 cursor-grab active:cursor-grabbing hover:shadow-sm transition-shadow select-none ${isDragging ? 'opacity-50 shadow-lg relative z-10' : ''} ${busy ? 'opacity-60 pointer-events-none' : ''}`}>
      <div className="flex items-start justify-between gap-2">
        <p className="text-sm font-medium text-gray-900 truncate">{lead.contact?.name || lead.contact?.phone}</p>
        <StarButton on={!!lead.starred} onClick={onStar} />
      </div>
      {lead.contact?.name && lead.contact?.phone && <p className="text-[11px] font-mono text-gray-400 truncate">{formatPhone(lead.contact.phone)}</p>}
      <p className="text-xs text-gray-400 mt-0.5 truncate">{lead.category || 'General'}</p>
      {lead.listing?.title && <p className="mt-0.5 truncate text-[11px] font-medium text-indigo-600" title="Product / service">🎓 {lead.listing.title}</p>}
      <div className="flex items-center justify-between mt-2">
        <span className={`badge ${priorityConfig[lead.priority].badge} text-xs`}>{priorityConfig[lead.priority].label}</span>
        {lead.assigned_to ? <span className="text-xs text-gray-400">{lead.assigned_to.name?.split(' ')[0]}</span> : <span className="text-[11px] text-gray-300">Unassigned</span>}
      </div>
      <div className="mt-1.5 flex items-center justify-between text-[11px] text-gray-400">
        <span className="truncate">{lead.source ? `${sources[lead.source]?.icon ?? '•'} ${lead.source_label ?? lead.source}` : ''}</span>
        {!!lead.repeat_count && lead.repeat_count > 0 && <span title="Same person enquired again" className="text-amber-600">🔁 {lead.repeat_count}</span>}
      </div>
    </div>
  )
}
