import { Fragment, useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { ComposedChart, Bar, Line, XAxis, YAxis, CartesianGrid, Tooltip, ResponsiveContainer, Legend } from 'recharts'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt } from '@/utils'
import { exportXlsx as exportCsv } from '@/lib/exportCsv'

// Marketing home: what a marketer checks first — reach, replies, leads, cost, sales — with every block following the date + channel filter.
type Delta = { value: number | null; prev: number | null; change: number | null }
type Overview = {
  days: number; channel: string; scope: 'mine' | 'company'; can_see_company: boolean
  kpis: {
    sent: Delta & { spark: number[] }
    delivered_rate: Delta & { read_rate: number | null }
    reply_rate: Delta & { spark: number[] }
    leads: Delta & { spark: number[] }
    cost_per_lead: Delta & { spend: number }
    sales: { converted: number; revenue: number; prev_converted: number }
  }
  series: { date: string; sent: number; delivered: number; read: number; replies: number }[]
  funnel: { key: string; label: string; count: number; carry: number | null }[]
  campaigns: { id: number; name: string; channel: string; status: string; sent: number; total: number; failed: number; delivered: number | null; read: number | null; replied: number | null; clicks: number | null; leads: number | null; revenue: number | null }[]
  sources: { name: string; leads: number; won: number; cost_per_lead: number | null; conversion: number }[]
  heatmap: [number, number, number][]
  templates: { name: string; sent: number; read_pct: number | null; reply_pct: number | null }[]
  health: { wallet_balance: number | null; templates_pending: number | null; templates_rejected: number | null; sessions_disconnected: number | null; sessions_total: number | null; opt_outs_week: number | null }
}

const CHANNELS = [['all', 'All channels'], ['wa_chat', 'WA Chat'], ['wa_cloud', 'WhatsApp Cloud'], ['instagram', 'Instagram'], ['messenger', 'Messenger'], ['widget', 'Website'], ['ads', 'Ads']] as const
const RANGES = [[7, 'Last 7 days'], [30, 'Last 30 days'], [90, 'Last 90 days']] as const
const STAGE_COLORS = ['#6366f1', '#0ea5e9', '#d97706', '#8b5cf6', '#ec4899', '#14b8a6', '#16a34a']
const STATUS_PILL: Record<string, string> = { running: 'bg-blue-50 text-blue-700', scheduled: 'bg-amber-50 text-amber-700', done: 'bg-green-50 text-green-700', completed: 'bg-green-50 text-green-700', failed: 'bg-red-50 text-red-700', paused: 'bg-gray-100 text-gray-600', stopped: 'bg-gray-100 text-gray-600' }
const DOW = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
const dash = (v: number | null | undefined, f: (n: number) => string = n => String(n)) => (v == null ? '—' : f(v))

function Spark({ data, color = '#6366f1' }: { data: number[]; color?: string }) {
  if (!data || data.length < 2) return null
  const max = Math.max(...data, 1), w = 80, h = 22
  const pts = data.map((v, i) => `${(i / (data.length - 1)) * w},${h - (v / max) * (h - 2) - 1}`).join(' ')
  return <svg width={w} height={h} className="mt-1"><polyline points={pts} fill="none" stroke={color} strokeWidth="1.5" /></svg>
}

/** ▲/▼ % against the previous period; `lowerIsBetter` flips the colour (cost). */
function Change({ pct, lowerIsBetter }: { pct: number | null | undefined; lowerIsBetter?: boolean }) {
  if (pct == null) return <span className="text-xs text-gray-400">no prior data</span>
  const up = pct >= 0, good = lowerIsBetter ? !up : up
  return <span className={`text-xs font-medium ${pct === 0 ? 'text-gray-500' : good ? 'text-green-600' : 'text-red-600'}`}>{up ? '▲' : '▼'} {Math.abs(pct)}%</span>
}

function Kpi({ icon, label, value, sub, change, lowerIsBetter, spark }: { icon: string; label: string; value: string; sub?: string; change?: number | null; lowerIsBetter?: boolean; spark?: number[] }) {
  return (
    <div className="bg-white border border-gray-200 rounded-xl p-4">
      <p className="text-xs text-gray-500">{icon} {label}</p>
      <p className="text-2xl font-semibold text-gray-900 mt-1">{value}</p>
      <div className="flex items-center gap-2 mt-0.5">{change !== undefined && <Change pct={change} lowerIsBetter={lowerIsBetter} />}{sub && <span className="text-xs text-gray-500">{sub}</span>}</div>
      {spark && <Spark data={spark} />}
    </div>
  )
}

const Card = ({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) => (
  <div className="bg-white border border-gray-200 rounded-xl p-4">
    <div className="flex items-center justify-between mb-3"><h3 className="text-sm font-semibold text-gray-800">{title}</h3>{action}</div>
    {children}
  </div>
)

export default function MarketingDashboard() {
  const nav = useNavigate()
  const [days, setDays] = useState<number>(7)
  const [channel, setChannel] = useState('all')
  const [mine, setMine] = useState(false)   // "My work": only my campaigns and the leads assigned to me (people without company-wide access always get this)
  const [data, setData] = useState<Overview | null>(null)
  const [err, setErr] = useState(false)
  const [sort, setSort] = useState<{ key: string; dir: 1 | -1 }>({ key: 'sent', dir: -1 })

  useEffect(() => {
    let off = false
    setErr(false)
    api.get('/marketing/overview', { params: { days, channel, mine: mine ? 1 : 0 } }).then(r => { if (!off) setData(r.data) }).catch(() => { if (!off) setErr(true) })
    return () => { off = true }
  }, [days, channel, mine])

  const campaigns = useMemo(() => {
    const rows = [...(data?.campaigns ?? [])]
    rows.sort((a: any, b: any) => ((a[sort.key] ?? -1) > (b[sort.key] ?? -1) ? 1 : -1) * sort.dir)
    return rows
  }, [data, sort])
  const heatMax = useMemo(() => Math.max(1, ...(data?.heatmap ?? []).map(c => c[2])), [data])
  const heat = useMemo(() => { const m = new Map<string, number>(); (data?.heatmap ?? []).forEach(([d, h, n]) => m.set(`${d}-${h}`, n)); return m }, [data])

  if (err) return <div className="p-8 text-sm text-gray-500">Couldn't load the marketing overview. Refresh to try again.</div>
  if (!data) return <div className="flex justify-center py-20"><Spinner /></div>

  const k = data.kpis, h = data.health
  const noMessages = data.series.every(p => p.sent === 0 && p.replies === 0)
  const fmtDay = (d: string) => new Date(d).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
  const th = (key: string, label: string) => (
    <th className="text-left font-medium px-2 py-1.5 cursor-pointer select-none whitespace-nowrap" onClick={() => setSort(s => ({ key, dir: s.key === key ? (-s.dir as 1 | -1) : -1 }))}>
      {label}{sort.key === key ? (sort.dir === -1 ? ' ↓' : ' ↑') : ''}
    </th>)

  return (
    <div className="space-y-4">
      {/* Row 1 — filters + the one HR link marketing needs */}
      <div className="flex flex-wrap items-center gap-2">
        <h1 className="text-lg font-semibold text-gray-900 mr-2">Marketing Home</h1>
        <select value={days} onChange={e => setDays(Number(e.target.value))} className="text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white">
          {RANGES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
        </select>
        <div className="flex flex-wrap gap-1">
          {CHANNELS.map(([v, l]) => (
            <button key={v} onClick={() => setChannel(v)} className={`px-3 py-1 rounded-full text-xs border ${channel === v ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{l}</button>))}
        </div>
        {data.can_see_company && (
          <div className="flex rounded-lg border border-gray-200 overflow-hidden text-xs">
            {([[false, 'Company'], [true, 'My work']] as const).map(([v, l]) => <button key={l} onClick={() => setMine(v)} className={`px-3 py-1.5 ${mine === v ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'}`}>{l}</button>)}
          </div>)}
        <button onClick={() => nav('/hr/attendance')} className="ml-auto text-xs border border-gray-200 rounded-lg px-3 py-1.5 bg-white hover:bg-gray-50">🕒 Clock in</button>
      </div>

      {data.scope === 'mine' && <p className="text-xs text-gray-500 bg-indigo-50 border border-indigo-100 rounded-lg px-3 py-2">Showing your own work — your campaigns and the leads assigned to you. Replies, ad spend and channel health are company-level and appear for managers.</p>}

      {/* Row 2 — KPIs */}
      <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-3">
        <Kpi icon="📤" label="Messages sent" value={fmt.number(k.sent.value ?? 0)} change={k.sent.change} spark={k.sent.spark} />
        <Kpi icon="✅" label="Delivered / 👁 Read" value={`${dash(k.delivered_rate.value, n => n + '%')} / ${dash(k.delivered_rate.read_rate, n => n + '%')}`} change={k.delivered_rate.change} />
        <Kpi icon="💬" label="Reply rate" value={dash(k.reply_rate.value, n => n + '%')} change={k.reply_rate.change} spark={k.reply_rate.spark} />
        <Kpi icon="🎯" label="Leads generated" value={fmt.number(k.leads.value ?? 0)} change={k.leads.change} spark={k.leads.spark} />
        <Kpi icon="💰" label="Cost per lead" value={dash(k.cost_per_lead.value, n => '₹' + fmt.number(n))} change={k.cost_per_lead.change} lowerIsBetter sub={k.cost_per_lead.spend ? `₹${fmt.number(k.cost_per_lead.spend)} ad spend` : 'no ad spend'} />
        <Kpi icon="🏆" label="Leads → sales" value={`${k.sales.converted} won`} sub={`₹${fmt.number(k.sales.revenue)} revenue`} />
      </div>

      {/* Row 3 — messages chart + funnel */}
      <div className="grid lg:grid-cols-5 gap-3">
        <div className="lg:col-span-3">
          <Card title="Messages & replies">
            {noMessages ? (
              <div className="h-56 flex flex-col items-center justify-center gap-2 text-sm text-gray-500">
                <p>No messages in this period.</p>
                <div className="flex gap-2">
                  <button onClick={() => nav('/wa-chat/sessions')} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-xs">Connect WhatsApp</button>
                  <button onClick={() => nav('/wa-chat/message-sender')} className="px-3 py-1.5 rounded-lg border border-gray-200 text-xs">Send first campaign</button>
                </div>
              </div>
            ) : (
              <ResponsiveContainer width="100%" height={240}>
                <ComposedChart data={data.series.map(p => ({ ...p, label: fmtDay(p.date) }))}>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} />
                  <XAxis dataKey="label" tick={{ fontSize: 11 }} interval="preserveStartEnd" />
                  <YAxis tick={{ fontSize: 11 }} allowDecimals={false} />
                  <Tooltip /><Legend wrapperStyle={{ fontSize: 12 }} />
                  <Bar dataKey="sent" stackId="a" fill="#c7d2fe" name="Sent" />
                  <Bar dataKey="delivered" stackId="a" fill="#818cf8" name="Delivered" />
                  <Bar dataKey="read" stackId="a" fill="#4f46e5" name="Read" />
                  <Line dataKey="replies" stroke="#16a34a" strokeWidth={2} dot={false} name="Replies" />
                </ComposedChart>
              </ResponsiveContainer>)}
          </Card>
        </div>
        <div className="lg:col-span-2">
          <Card title="Lead funnel">
            {data.funnel[0]?.count === 0 ? <p className="text-sm text-gray-500 py-10 text-center">No leads in this period.</p> : (
              <div className="space-y-1.5">
                {data.funnel.map((s, i) => {
                  const top = Math.max(data.funnel[0].count, 1)
                  return (
                    <div key={s.key} className="flex items-center gap-2 text-xs">
                      <span className="w-20 text-gray-600 shrink-0">{s.label}</span>
                      <div className="flex-1 bg-gray-50 rounded"><div className="h-5 rounded text-white px-1.5 leading-5 min-w-[1.5rem]" style={{ width: `${Math.max((s.count / top) * 100, 4)}%`, background: STAGE_COLORS[i] }}>{s.count}</div></div>
                      <span className="w-10 text-right text-gray-400">{s.carry != null ? `${s.carry}%` : ''}</span>
                    </div>)
                })}
                <p className="text-[11px] text-gray-400 pt-1">% = carried over from the previous stage</p>
              </div>)}
          </Card>
        </div>
      </div>

      {/* Row 4 — campaign table */}
      <Card title="Campaign performance" action={<span className="flex gap-3"><button onClick={() => exportCsv('campaigns', [['Campaign', 'Channel', 'Sent', 'Total', 'Delivered', 'Read', 'Replied', 'Clicks', 'Leads', 'Revenue', 'Status'], ...campaigns.map(c => [c.name, c.channel, c.sent, c.total, c.delivered, c.read, c.replied, c.clicks, c.leads, c.revenue, c.status])])} className="text-xs text-gray-400 hover:text-indigo-600">⬇ Excel</button><button onClick={() => nav('/wa-chat/message-sender/history')} className="text-xs text-indigo-600 hover:underline">All campaigns →</button></span>}>
        {campaigns.length === 0 ? <p className="text-sm text-gray-500 py-6 text-center">No campaigns in this period. <button onClick={() => nav('/wa-chat/message-sender')} className="text-indigo-600 hover:underline">Create one</button></p> : (
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead className="text-gray-500 border-b border-gray-100"><tr>
                {th('name', 'Campaign')}{th('channel', 'Channel')}{th('sent', 'Sent')}{th('delivered', 'Delivered')}{th('read', 'Read')}{th('replied', 'Replied')}{th('clicks', 'Clicks')}{th('leads', 'Leads')}{th('revenue', 'Revenue')}{th('status', 'Status')}<th />
              </tr></thead>
              <tbody>{campaigns.map(c => (
                <tr key={c.id} className="border-b border-gray-50">
                  <td className="px-2 py-1.5 font-medium text-gray-800 max-w-[200px] truncate">{c.name}</td><td className="px-2">{c.channel}</td>
                  <td className="px-2">{c.sent}/{c.total}</td><td className="px-2">{dash(c.delivered)}</td><td className="px-2">{dash(c.read)}</td><td className="px-2">{dash(c.replied)}</td>
                  <td className="px-2">{dash(c.clicks)}</td><td className="px-2">{dash(c.leads)}</td><td className="px-2">{dash(c.revenue, n => '₹' + fmt.number(n))}</td>
                  <td className="px-2"><span className={`px-2 py-0.5 rounded-full capitalize ${STATUS_PILL[c.status] ?? 'bg-gray-100 text-gray-600'}`}>{c.status}</span></td>
                  <td className="px-2"><button onClick={() => nav('/wa-chat/message-sender/history')} className="text-indigo-600 hover:underline whitespace-nowrap">View report</button></td>
                </tr>))}</tbody>
            </table>
          </div>)}
      </Card>

      {/* Row 5 — sources, best time, templates */}
      <div className="grid lg:grid-cols-3 gap-3">
        <Card title="Leads by source" action={<button onClick={() => exportCsv('leads-by-source', [['Source', 'Leads', 'Won', 'Conversion %', 'Cost per lead'], ...data.sources.map(s => [s.name, s.leads, s.won, s.conversion, s.cost_per_lead])])} className="text-xs text-gray-400 hover:text-indigo-600">⬇ Excel</button>}>
          {data.sources.length === 0 ? <p className="text-sm text-gray-500">No leads yet.</p> : (
            <div className="space-y-2">{data.sources.map(s => (
              <div key={s.name} className="text-xs">
                <div className="flex justify-between"><span className="text-gray-700">{s.name}</span><span className="text-gray-500">{s.leads} · {s.conversion}% won{s.cost_per_lead != null ? ` · ₹${fmt.number(s.cost_per_lead)}/lead` : ''}</span></div>
                <div className="h-1.5 bg-gray-100 rounded mt-1"><div className="h-1.5 rounded bg-indigo-500" style={{ width: `${(s.leads / Math.max(data.sources[0].leads, 1)) * 100}%` }} /></div>
              </div>))}</div>)}
        </Card>
        <Card title="Best time to send">
          {data.heatmap.length === 0 ? <p className="text-sm text-gray-500">Not enough replies yet.</p> : (
            <div>
              <div className="grid gap-px" style={{ gridTemplateColumns: 'auto repeat(24, minmax(0, 1fr))' }}>
                {DOW.map((d, di) => (<Fragment key={d}>
                  <span className="text-[9px] text-gray-400 pr-1">{d}</span>
                  {Array.from({ length: 24 }, (_, hr) => { const n = heat.get(`${di}-${hr}`) ?? 0; return <span key={hr} title={`${d} ${hr}:00 — ${n} replies`} className="aspect-square rounded-[2px]" style={{ background: n ? `rgba(79,70,229,${0.15 + 0.85 * n / heatMax})` : '#f3f4f6' }} /> })}
                </Fragment>))}
              </div>
              <p className="text-[10px] text-gray-400 mt-1">Replies by day × hour (0–23) — darker = more</p>
            </div>)}
        </Card>
        <Card title="Top templates">
          {data.templates.length === 0 ? <p className="text-sm text-gray-500">Template usage appears here once template messages are sent.</p> : (
            <table className="w-full text-xs"><thead className="text-gray-500"><tr><th className="text-left font-medium">Template</th><th className="text-right font-medium">Sent</th><th className="text-right font-medium">Read</th><th className="text-right font-medium">Reply</th></tr></thead>
              <tbody>{data.templates.map(t => <tr key={t.name}><td className="py-1 truncate max-w-[120px]">{t.name}</td><td className="text-right">{t.sent}</td><td className="text-right">{dash(t.read_pct, n => n + '%')}</td><td className="text-right">{dash(t.reply_pct, n => n + '%')}</td></tr>)}</tbody></table>)}
        </Card>
      </div>

      {/* Row 6 — health & alerts */}
      {data.scope === 'company' && <div className="flex flex-wrap gap-2 text-xs">
        <button onClick={() => nav('/plan-purchase?section=wallet')} className={`px-3 py-2 rounded-lg border ${(h.wallet_balance ?? 0) < 50 ? 'bg-red-50 border-red-200 text-red-700' : 'bg-white border-gray-200 text-gray-700'}`}>💳 Balance: {fmt.number(h.wallet_balance ?? 0)} {h.wallet_balance === 1 ? 'message' : 'messages'} · <b>Recharge</b></button>
        <button onClick={() => nav('/wa-cloud/templates')} className={`px-3 py-2 rounded-lg border ${h.templates_rejected ? 'bg-red-50 border-red-200 text-red-700' : 'bg-white border-gray-200 text-gray-700'}`}>📝 Templates: {h.templates_pending} pending · {h.templates_rejected} rejected</button>
        <button onClick={() => nav('/wa-chat/sessions')} className={`px-3 py-2 rounded-lg border ${!h.sessions_total || h.sessions_disconnected ? 'bg-amber-50 border-amber-200 text-amber-800' : 'bg-white border-gray-200 text-gray-700'}`}>📱 {!h.sessions_total ? 'No WhatsApp channel connected — Connect WhatsApp' : h.sessions_disconnected ? `${h.sessions_disconnected} of ${h.sessions_total} channels disconnected` : 'All channels connected'}</button>
        {h.opt_outs_week != null && <button onClick={() => nav('/crm/blacklist')} className="px-3 py-2 rounded-lg border bg-white border-gray-200 text-gray-700">🚫 {h.opt_outs_week} opt-{h.opt_outs_week === 1 ? 'out' : 'outs'} this week</button>}
      </div>}

      {/* Row 7 — quick actions */}
      <div className="flex flex-wrap gap-2">
        {([['/wa-chat/message-sender', '📢 New campaign'], ['/wa-cloud/templates', '📝 New template'], ['/flow-builders', '🧭 Build a flow'], ['/crm/contacts', '👥 Import contacts'], ['/short-links', '🔗 Create short link']] as const).map(([to, l]) => (
          <button key={to} onClick={() => nav(to)} className="px-3 py-2 rounded-lg bg-white border border-gray-200 text-sm text-gray-700 hover:bg-gray-50">{l}</button>))}
      </div>
    </div>
  )
}
