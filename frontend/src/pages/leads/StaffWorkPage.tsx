// "View" on Leads by staff: one employee's day-to-day lead work. The cards are TODAY; the lists cover everything unless a from / to range is picked.
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { useDecodedParams as useParams, pid } from '@/lib/publicId'
import { leadApi } from '@/api'
import { Badge, EmptyState, Spinner, StatCard } from '@/components/ui'
import { fmt, getError, priorityConfig, stageConfig } from '@/utils'
import { CallIcon } from '@/components/ui/BrandIcons'

type Tab = 'new' | 'contacts' | 'followups' | 'missed' | 'completed'
const when = (iso?: string | null) => (iso ? new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—')
const day = (iso?: string | null) => (iso ? new Date(iso).toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' }) : '—')
const KIND: Record<string, string> = { call: '📞 Call', message: '💬 Message', whatsapp: '🟢 WhatsApp', email: '✉️ Email', note: '🗒️ Note', meeting: '🤝 Meeting', visit: '🏢 Visit', other: '📝 Other' }
const STATUS: Record<string, string> = { open: 'Pending', done: 'Completed', cancelled: 'Cancelled' }

export default function StaffWorkPage() {
  const { staffId } = useParams<{ staffId: string }>()
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [tab, setTab] = useState<Tab>('new')
  const [d, setD] = useState<any>(null)
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    if (!staffId) return
    setLoading(true)
    leadApi.staffWork(+staffId, { from: from || undefined, to: to || undefined })
      .then((r) => setD(r.data)).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [staffId, from, to])

  const c = d?.cards
  const who = (r: { name?: string | null; phone?: string | null; lead_id: number }) => (
    <Link to={`/crm/leads/${pid(r.lead_id)}`} className="font-medium text-brand-700 hover:underline">{r.name || r.phone || `Lead #${r.lead_id}`}<span className="block text-xs font-normal text-gray-400">{r.name ? r.phone : ''}</span></Link>
  )
  const stage = (s: string) => <span className={`badge ${stageConfig[s].badge}`}>{stageConfig[s].label}</span>
  const TABS: [Tab, string, number][] = [['new', 'New contacts', d?.new_contacts?.length ?? 0], ['contacts', 'Contacts', d?.contacts?.length ?? 0], ['followups', 'Follow-ups', d?.followups?.length ?? 0], ['missed', 'Missed', d?.missed?.length ?? 0], ['completed', 'Completed leads', d?.completed?.length ?? 0]]

  return (
    <div className="space-y-5">
      <div>
        <Link to="/crm/leads/by-staff" className="text-xs text-gray-400 hover:underline">← Leads by staff</Link>
        <div className="mt-1 flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="page-title">{d?.staff?.name ?? 'Employee'} — work view</h1>
            <p className="page-sub">Today in the cards · the lists below cover {from || to ? `${from ? day(from) : 'the start'} to ${to ? day(to) : 'now'}` : 'everything (all time)'}</p>
          </div>
          <div className="flex flex-wrap items-center gap-2 text-xs text-gray-500" data-testid="work-range">
            <input type="date" className="input !py-1 !w-auto" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} />
            <span>to</span>
            <input type="date" className="input !py-1 !w-auto" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
            {(from || to) && <button className="text-brand-600 hover:underline" onClick={() => { setFrom(''); setTo('') }}>All time</button>}
            {staffId && <Link to={`/crm/leads/staff/${pid(+staffId)}`} className="ml-2 text-brand-600 hover:underline">Open their leads →</Link>}
          </div>
        </div>
      </div>

      {loading && !d ? <div className="flex justify-center py-12"><Spinner size="lg" /></div> : d && (
        <>
          <div className="grid grid-cols-2 lg:grid-cols-4 xl:grid-cols-7 gap-3" data-testid="work-cards">
            <StatCard label="New contacts" value={fmt.number(c.new_contacts?.total ?? 0)} sub={`${c.new_contacts?.today ?? 0} came in today · still New`} icon="🆕" />
            <StatCard label="Contacts today" value={fmt.number(c.contacts_today)} sub={`${c.calls_today} calls`} icon={<CallIcon size={24} />} />
            <StatCard label="Assigned today" value={fmt.number(c.assigned_today)} icon="📨" />
            <StatCard label="Total follow-ups" value={fmt.number(c.followups_total?.total ?? 0)} sub={`${c.followups_total?.pending ?? 0} pending · ${c.followups_total?.completed ?? 0} completed · all dates`} icon="🗓️" />
            <StatCard label="Follow-ups today" value={fmt.number(c.followups_today.total)} sub={`${c.followups_today.pending} pending · ${c.followups_today.completed} completed`} icon="🔁" />
            <StatCard label="Missed (pending)" value={fmt.number(c.missed.pending)} sub={`${c.missed.completed} completed late`} icon="⏰" color={c.missed.pending ? 'text-red-600' : 'text-gray-900'} />
            <StatCard label="Completed leads" value={fmt.number(c.completed_leads)} sub="enrolled + lost" icon="✅" />
          </div>

          <div className="flex flex-wrap gap-2" role="tablist">
            {TABS.map(([k, l, n]) => (
              <button key={k} role="tab" aria-selected={tab === k} onClick={() => setTab(k)}
                className={`rounded-full border px-3.5 py-1.5 text-sm transition-colors ${tab === k ? 'border-brand-500 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>{l} <span className="ml-1 text-xs tabular-nums">{n}</span></button>
            ))}
          </div>

          <div className="card"><div className="table-wrapper">
            {tab === 'new' && ((d.new_contacts ?? []).length === 0 ? <EmptyState icon="🆕" title="No new contacts" desc="Leads assigned to this person that are still in New show here." /> : (
              <table className="table"><thead><tr><th>Lead</th><th>Source</th><th>Category</th><th>Priority</th><th>Assigned</th><th>Arrived</th><th className="text-right">Action</th></tr></thead><tbody>
                {d.new_contacts.map((r: any) => <tr key={r.lead_id}><td>{who(r)}</td><td className="text-xs text-gray-600">{r.source || '—'}</td><td className="text-xs text-gray-600">{r.category || '—'}</td><td><span className={`badge ${priorityConfig[r.priority]?.badge ?? 'badge-gray'}`}>{priorityConfig[r.priority]?.label ?? r.priority ?? '—'}</span></td><td className="whitespace-nowrap text-xs text-gray-500">{when(r.assigned_at)}</td><td className="whitespace-nowrap text-xs text-gray-500">{when(r.created_at)}</td><td className="text-right whitespace-nowrap"><Link to={`/crm/leads/${pid(r.lead_id)}`} className="text-xs px-3 py-1 border border-brand-200 rounded-lg text-brand-600 hover:bg-brand-50">View</Link></td></tr>)}
              </tbody></table>
            ))}
            {tab === 'contacts' && (d.contacts.length === 0 ? <EmptyState icon="📞" title="No contacts logged" /> : (
              <table className="table"><thead><tr><th>Lead</th><th>Stage</th><th>Contact</th><th>Outcome</th><th>Note</th><th>When</th><th className="text-right">Action</th></tr></thead><tbody>
                {d.contacts.map((r: any) => <tr key={r.id}><td>{who(r)}</td><td>{stage(r.stage)}</td><td>{KIND[r.kind] ?? r.kind}</td><td className="text-xs text-gray-600">{r.outcome?.replace('_', ' ') ?? '—'}</td><td className="max-w-[260px] truncate text-xs text-gray-500" title={r.note ?? ''}>{r.note ?? '—'}</td><td className="whitespace-nowrap text-xs text-gray-500">{when(r.at)}</td><td className="text-right whitespace-nowrap"><Link to={`/crm/leads/${pid(r.lead_id)}`} className="text-xs px-3 py-1 border border-brand-200 rounded-lg text-brand-600 hover:bg-brand-50">View</Link></td></tr>)}
              </tbody></table>
            ))}
            {(tab === 'followups' || tab === 'missed') && ((tab === 'followups' ? d.followups : d.missed).length === 0 ? <EmptyState icon={tab === 'missed' ? '🎉' : '🔁'} title={tab === 'missed' ? 'Nothing missed' : 'No follow-ups'} /> : (
              <table className="table"><thead><tr><th>Lead</th><th>Stage</th><th>Due</th><th>Status</th><th>Priority</th><th>Note</th><th className="text-right">Action</th></tr></thead><tbody>
                {(tab === 'followups' ? d.followups : d.missed).map((r: any) => (
                  <tr key={r.id}><td>{who(r)}</td><td>{stage(r.stage)}</td><td className="whitespace-nowrap text-xs">{when(r.due_at)}</td>
                    <td><Badge variant={r.status === 'done' ? 'green' : tab === 'missed' ? 'red' : 'yellow'}>{STATUS[r.status] ?? r.status}</Badge></td>
                    <td><span className={`badge ${priorityConfig[r.priority]?.badge ?? 'badge-gray'}`}>{priorityConfig[r.priority]?.label ?? r.priority}</span></td>
                    <td className="max-w-[260px] truncate text-xs text-gray-500" title={r.note ?? ''}>{r.note ?? '—'}</td><td className="text-right whitespace-nowrap"><Link to={`/crm/leads/${pid(r.lead_id)}`} className="text-xs px-3 py-1 border border-brand-200 rounded-lg text-brand-600 hover:bg-brand-50">View</Link></td></tr>
                ))}
              </tbody></table>
            ))}
            {tab === 'completed' && (d.completed.length === 0 ? <EmptyState icon="✅" title="No completed leads" /> : (
              <table className="table"><thead><tr><th>Lead</th><th>Result</th><th>Closed on</th><th className="text-right">Sale value</th><th>Reason / note</th><th className="text-right">Action</th></tr></thead><tbody>
                {d.completed.map((r: any) => <tr key={r.lead_id}><td>{who(r)}</td><td>{stage(r.stage)}</td><td className="whitespace-nowrap text-xs">{day(r.closed_at)}</td><td className="text-right">{r.sale_value != null ? fmt.currency(r.sale_value) : '—'}</td><td className="max-w-[300px] truncate text-xs text-gray-500" title={r.reason ?? ''}>{r.reason ?? '—'}</td><td className="text-right whitespace-nowrap"><Link to={`/crm/leads/${pid(r.lead_id)}`} className="text-xs px-3 py-1 border border-brand-200 rounded-lg text-brand-600 hover:bg-brand-50">View</Link></td></tr>)}
              </tbody></table>
            ))}
          </div></div>
        </>
      )}
    </div>
  )
}
