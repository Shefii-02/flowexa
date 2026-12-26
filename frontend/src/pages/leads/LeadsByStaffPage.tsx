// Every staff member's lead pipeline, workload and routing stats — click a name to open their page.
import TeamAdmissions from './components/TeamAdmissions'
import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { leadApi, leadAssignmentApi, leadSwitchApi } from '@/api'
import { usePermission } from '@/store'
import { Spinner, EmptyState, Badge, StatCard } from '@/components/ui'
import { fmt, getError } from '@/utils'
import toast from 'react-hot-toast'
import { type StaffInsight, StatusDot, Chips, MethodChips, when } from './components/staffInsights'
import { pid } from '@/lib/publicId'
import DateRangeBar, { RANGE_PRESETS } from '@/components/dashboard/DateRangeBar'
import { CallIcon } from '@/components/ui/BrandIcons'

export default function LeadsByStaffPage() {
  const [rows, setRows] = useState<StaffInsight[]>([])
  const [loading, setLoading] = useState(true)
  const [q, setQ] = useState('')
  // the cards and the "In range" columns follow these dates (default today); the rest of the table is the pipeline as it stands now
  const [[from, to], setRange] = useState<[string, string]>(() => RANGE_PRESETS[0].range())
  const [sum_, setSum] = useState<any>(null)
  const canEditLimits = usePermission('lead_assignment.manage')   // who may change a person's lead cap and routing weightage
  // the pencil in the Open / Max cell turns Max leads (or Weight) into an input: Enter / click away saves, Esc cancels
  const usePermissionManage = usePermission('leads.manage')
  const [edit, setEdit] = useState<{ id: number; field: 'max_leads' | 'lead_weight'; value: string } | null>(null)
  const [savingId, setSavingId] = useState<number | null>(null)
  const editRef = useRef(edit)   // read synchronously, so Enter followed by the input losing focus saves once, not twice
  editRef.current = edit
  const commit = async (r: StaffInsight) => {
    const cur = editRef.current
    if (!cur || cur.id !== r.id) return
    editRef.current = null
    const field = cur.field
    const n = Math.floor(Number(cur.value) || 0)
    const v = field === 'max_leads' ? Math.max(0, Math.min(100000, n)) : Math.max(1, Math.min(10, n || 1))
    setEdit(null)
    if (v === (field === 'max_leads' ? r.max_leads : (r.lead_weight ?? 1))) return
    const before = { max_leads: r.max_leads, lead_weight: r.lead_weight }
    setRows((all) => all.map((x) => (x.id === r.id ? { ...x, [field]: v } : x)))   // shown at once, put back if the save fails
    setSavingId(r.id)
    try { await leadAssignmentApi.staffLimits(r.id, { [field]: v }); toast.success(`${r.name}: ${field === 'max_leads' ? 'max leads' : 'weight'} saved`) }
    catch (e) { setRows((all) => all.map((x) => (x.id === r.id ? { ...x, ...before } : x))); toast.error(getError(e)) }
    finally { setSavingId(null) }
  }
  const Pencil = ({ r, field, label }: { r: StaffInsight; field: 'max_leads' | 'lead_weight'; label: string }) => canEditLimits ? (
    <button type="button" disabled={savingId === r.id} aria-label={`Edit ${label} for ${r.name}`} title={`Edit ${label}`}
      onClick={() => setEdit({ id: r.id, field, value: String(field === 'max_leads' ? r.max_leads : (r.lead_weight ?? 1)) })}
      className="ml-1 text-gray-400 hover:text-brand-600">✏️</button>
  ) : null
  const editor = (r: StaffInsight, field: 'max_leads' | 'lead_weight') => (
    <input autoFocus type="number" className="input w-20 py-0.5 text-right" value={edit?.value ?? ''}
      min={field === 'max_leads' ? 0 : 1} max={field === 'max_leads' ? 100000 : 10} aria-label={field === 'max_leads' ? `Max leads for ${r.name}` : `Weight for ${r.name}`}
      onChange={(e) => setEdit((cur) => (cur ? { ...cur, value: e.target.value } : cur))}
      onBlur={() => void commit(r)}
      onKeyDown={(e) => { if (e.key === 'Enter') void commit(r); if (e.key === 'Escape') setEdit(null) }} />
  )

  useEffect(() => {
    leadApi.staffSummary({ from: from || undefined, to: to || undefined }).then((r) => setSum(r.data)).catch((e) => toast.error(getError(e)))
  }, [from, to])

  useEffect(() => {
    leadApi.staffOverview()
      .then((r) => setRows(r.data.staff ?? []))
      .catch((e) => toast.error(getError(e)))
      .finally(() => setLoading(false))
  }, [])

  const shown = rows.filter((r) => !q || `${r.name} ${r.email} ${r.department ?? ''}`.toLowerCase().includes(q.toLowerCase()))
  const sum = (f: (r: StaffInsight) => number) => rows.reduce((a, r) => a + f(r), 0)

  return (
    <div className="space-y-5">
      <TeamAdmissions />
      <div className="flex items-end justify-between flex-wrap gap-3">
        <div>
          <h1 className="page-title">Leads by staff</h1>
          <p className="page-sub">Pipeline, workload and routing for every employee — the cards and shaded columns follow the dates you pick</p>
        </div>
        <input className="input w-64" placeholder="Search employee…" value={q} onChange={(e) => setQ(e.target.value)} />
      </div>

      {loading ? (
        <div className="flex justify-center py-12"><Spinner size="lg" /></div>
      ) : rows.length === 0 ? (
        <EmptyState icon="👤" title="No staff yet" desc="Active employees show up here." />
      ) : (
        <>
          {/* the team — as it stands now */}
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <StatCard label="Staff" value={fmt.number(rows.length)} sub={`${rows.filter((r) => r.availability.status === 'online' && r.availability.is_available).length} online now`} icon="👥" />
            <StatCard label="Total leads" value={fmt.number(sum((r) => r.leads.total))} icon="🎯" />
            <StatCard label="Open leads" value={fmt.number(sum((r) => r.leads.active))} sub={`${fmt.number(sum((r) => r.leads.new))} still New`} icon="📂" />
            <StatCard label="Conversion (all time)" value={`${sum((r) => r.leads.total) > 0 ? Math.round((sum((r) => r.leads.enrolled) / sum((r) => r.leads.total)) * 1000) / 10 : 0}%`} sub={`${fmt.number(sum((r) => r.leads.enrolled))} enrolled · ${fmt.number(sum((r) => r.leads.lost))} lost`} icon="🏆" />
          </div>

          {/* the chosen dates */}
          <DateRangeBar from={from} to={to} initial="today" allowAll onChange={(a, b) => setRange([a, b])} />
          {sum_ && (
            <div className="grid grid-cols-2 lg:grid-cols-4 xl:grid-cols-8 gap-3" data-testid="staff-range-cards">
              <StatCard label="New leads" value={fmt.number(sum_.team.new_leads)} sub={`${sum_.team.unassigned_new} unassigned`} icon="🆕" />
              <StatCard label="Assigned" value={fmt.number(sum_.team.assigned)} icon="📨" />
              <StatCard label="Contacted" value={fmt.number(sum_.team.contacted)} sub={`${fmt.number(sum_.team.calls)} calls`} icon={<CallIcon size={24} />} />
              <StatCard label="Follow-ups due" value={fmt.number(sum_.team.followups.total)} sub={`${sum_.team.followups.pending} pending · ${sum_.team.followups.completed} done`} icon="🔁" />
              <StatCard label="Missed" value={fmt.number(sum_.team.missed.pending)} sub={`${sum_.team.missed.completed} completed late`} icon="⏰" color={sum_.team.missed.pending ? 'text-red-600' : 'text-gray-900'} />
              <StatCard label="Enrolled" value={fmt.number(sum_.team.enrolled)} sub={`${sum_.team.conversion}% of new`} icon="🏆" color="text-green-700" />
              <StatCard label="Lost" value={fmt.number(sum_.team.lost)} icon="❌" color={sum_.team.lost ? 'text-red-600' : 'text-gray-900'} />
              <StatCard label="Sale value" value={fmt.currency(sum_.team.sale_value)} icon="💰" />
            </div>
          )}

          <div className="card">
            <div className="table-wrapper">
              <table className="table">
                <thead>
                  <tr>
                    <th>Employee</th><th>Status</th>
                    <th className="text-right" title="Open leads / the most they can hold (✏️ to change) · routing weight: a 2× person is given twice a 1× colleague's share">Open / Max · Weight</th>
                    <th className="text-right">Total</th>
                    <th className="text-right">New</th><th className="text-right">Contacted</th><th className="text-right">Follow-up</th>
                    <th className="text-right">Enrolled</th><th className="text-right">Lost</th>
                    <th className="text-right">Conv.</th>
                    <th className="text-right">Today / 7d</th>
                    <th>Last assigned</th>
                    <th>Assigned via</th>
                    <th className="text-right">Declined / No reply</th>
                    <th className="text-right">SLA ⚠</th>
                    <th>Top sources</th><th>Top categories</th>
                    <th className="text-right bg-brand-50/60" title="For the dates chosen above">Assigned</th><th className="text-right bg-brand-50/60">Contacted</th><th className="text-right bg-brand-50/60">Follow-ups pending</th><th className="text-right bg-brand-50/60" title="Missed follow-ups right now (not limited to the dates) — the same number the View page shows">Missed</th><th className="text-right bg-brand-50/60">Enrolled</th>
                    <th className="text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {shown.map((r) => (
                    <tr key={r.id}>
                      <td className="whitespace-nowrap">
                        <Link to={`/crm/leads/staff/${pid(r.id)}`} className="font-medium text-brand-700 hover:underline">{r.name}</Link>
                        <p className="text-xs text-gray-400">{[r.role, r.department].filter(Boolean).join(' · ') || r.email}</p>
                      </td>
                      <td><StatusDot a={r.availability} /></td>
                      <td className="text-right whitespace-nowrap">
                        <div>
                          {r.availability.open_leads} /{' '}
                          {edit?.id === r.id && edit.field === 'max_leads' ? editor(r, 'max_leads') : <>{r.max_leads > 0 ? r.max_leads : <span className="text-gray-400" title="A limit of 0 means this person takes no leads">takes no leads</span>}<Pencil r={r} field="max_leads" label="max leads" /></>}
                          {r.max_leads > 0 && r.availability.open_leads > r.max_leads && usePermissionManage && (
                            <button className="ml-2 text-[11px] text-red-600 underline" onClick={async () => { try { const { data } = await leadSwitchApi.rebalance(r.id); toast.success(data.message, { duration: 7000 }); window.location.reload() } catch (e) { toast.error(getError(e)) } }}>over limit — move {r.availability.open_leads - r.max_leads} extra</button>)}
                        </div>
                        <div className="text-[11px] text-gray-500">
                          Weight{' '}
                          {edit?.id === r.id && edit.field === 'lead_weight' ? editor(r, 'lead_weight') : <>{r.lead_weight ?? 1}×<Pencil r={r} field="lead_weight" label="weight" /></>}
                        </div>
                      </td>
                      <td className="text-right font-medium">{fmt.number(r.leads.total)}</td>
                      <td className="text-right"><Badge variant="gray">{r.leads.new}</Badge></td>
                      <td className="text-right"><Badge variant="blue">{r.leads.contacted}</Badge></td>
                      <td className="text-right"><Badge variant="yellow">{r.leads.follow_up}</Badge></td>
                      <td className="text-right"><Badge variant="green">{r.leads.enrolled}</Badge></td>
                      <td className="text-right"><Badge variant="red">{r.leads.lost}</Badge></td>
                      <td className="text-right text-gray-500">{r.conversion_rate}%</td>
                      <td className="text-right whitespace-nowrap">{r.assigned_today} / {r.assigned_7d}</td>
                      <td className="text-xs text-gray-500 whitespace-nowrap">{when(r.last_assigned_at)}</td>
                      <td><MethodChips by={r.routing.by_method} /></td>
                      <td className="text-right whitespace-nowrap">{r.routing.declined} / {r.routing.no_response}</td>
                      <td className="text-right">{r.routing.sla_breached || <span className="text-gray-300">0</span>}</td>
                      <td><Chips items={r.top_sources} /></td>
                      <td><Chips items={r.top_categories} /></td>
                      {(() => { const m = sum_?.by_staff?.[r.id] ?? {}; const n = (v?: number) => (v ? <b>{v}</b> : <span className="text-gray-300">0</span>)
                        return (<>
                          <td className="text-right bg-brand-50/30">{n(m.assigned)}</td>
                          <td className="text-right bg-brand-50/30">{n(m.contacted)}{m.calls ? <span className="ml-1 text-[10px] text-gray-400">({m.calls} calls)</span> : null}</td>
                          <td className="text-right bg-brand-50/30">{n(m.followups_pending)}</td>
                          <td className={`text-right bg-brand-50/30 ${m.missed_pending ? 'text-red-600' : ''}`}>{n(m.missed_pending)}</td>
                          <td className="text-right bg-brand-50/30 text-green-700">{n(m.enrolled)}</td>
                        </>) })()}
                      <td className="text-right whitespace-nowrap">
                        <Link to={`/crm/leads/staff/${pid(r.id)}/work`} className="text-xs px-3 py-1 border border-brand-200 rounded-lg text-brand-600 hover:bg-brand-50" title="Today's contacts, follow-ups, missed and completed leads">View</Link>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        </>
      )}
    </div>
  )
}
