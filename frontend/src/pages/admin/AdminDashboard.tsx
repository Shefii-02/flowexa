import { useCallback, useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import toast from 'react-hot-toast'
import { ComposedChart, Bar, Line, XAxis, YAxis, CartesianGrid, Tooltip, ResponsiveContainer, Legend } from 'recharts'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { fmt } from '@/utils'
import HandoverModal from './HandoverModal'

// Admin Home: plan / seats / wallet / channel health, user KPIs, what needs attention, who signed in, licence usage, roles, integrations, audit trail,
// logins and billing. No clock-in card, CRM, leads, campaigns or messages — those are other teams' dashboards.
type Need = { key: string; text: string; to: string; tone: 'amber' | 'red'; action?: { label: string; url: string; body?: object } }
type Overview = {
  health: { plan: { name: string | null; ends_in_days: number | null; ends_on: string | null }; seats: { used: number; limit: number | null }; roles: { used: number; limit: number | null }; storage: { used_bytes: number; limit_bytes: number | null }
    wallet: number; channels: Record<'wa_chat' | 'wa_cloud' | 'social', { total: number; ready: number }> }
  kpis: { active_today: number; total_users: number; new_this_month: number; no_login_7d: number; devices: number; devices_max_per_user: number | null; failed_logins_24h: number; integration_errors: number }
  needs: Need[]
  users: { id: number; name: string; role: string | null; last_login_at: string | null; device: string; active: boolean }[]
  usage: { key: string; label: string; used: number; limit: number | null; percent: number | null; unit?: string }[]
  roles: { id: number; name: string; members: number; manage_areas: number; warning: string | null }[]
  integrations: { key: string; label: string; to: string; status: 'connected' | 'error' | 'not_connected'; detail: string | null; last_sync: string | null }[]
  audit: { module: string; action: string; summary: string; created_at: string; user: string | null }[]
  logins: { date: string; web: number; mobile: number; failed: number }[]
  billing: { renews_on: string | null; plan_price: number | null; last_payment: { amount: number; purpose: string | null; at: string | null } | null; wallet_used_30d: number; wallet: number }
}

const mb = (b: number) => b >= 1073741824 ? `${(b / 1073741824).toFixed(1)} GB` : `${Math.round(b / 1048576)} MB`
const when = (iso: string | null) => iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—'
const Card = ({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) => (
  <div className="bg-white border border-gray-200 rounded-xl p-4"><div className="flex items-center justify-between mb-3"><h3 className="text-sm font-semibold text-gray-800">{title}</h3>{action}</div>{children}</div>)
const Chip = ({ children, tone = 'gray', to }: { children: React.ReactNode; tone?: 'gray' | 'amber' | 'red' | 'green'; to?: () => void }) => {
  const c = { gray: 'bg-white border-gray-200 text-gray-700', amber: 'bg-amber-50 border-amber-200 text-amber-800', red: 'bg-red-50 border-red-200 text-red-700', green: 'bg-green-50 border-green-200 text-green-700' }[tone]
  return <button onClick={to} disabled={!to} className={`px-3 py-1.5 rounded-lg border text-xs ${c}`}>{children}</button>
}
const Kpi = ({ label, value, sub, tone = 'text-gray-900', to }: { label: string; value: React.ReactNode; sub?: string; tone?: string; to?: () => void }) => (
  <button onClick={to} disabled={!to} className="bg-white border border-gray-200 rounded-xl p-4 text-left enabled:hover:border-indigo-200"><p className="text-xs text-gray-500">{label}</p><p className={`text-2xl font-semibold mt-1 ${tone}`}>{value}</p>{sub && <p className="text-xs text-gray-400 mt-0.5">{sub}</p>}</button>)

export default function AdminDashboard() {
  const nav = useNavigate()
  const [d, setD] = useState<Overview | null>(null)
  const [err, setErr] = useState(false)
  const [menu, setMenu] = useState<number | null>(null)
  const [handover, setHandover] = useState<{ id: number; name: string } | null>(null)
  const load = useCallback(() => { api.get('/admin/overview').then(r => setD(r.data)).catch(() => setErr(true)) }, [])
  useEffect(() => { load() }, [load])

  if (err) return <div className="p-8 text-sm text-gray-500">Couldn't load Admin Home — you need administrator access (settings, staff or roles).</div>
  if (!d) return <div className="flex justify-center py-20"><Spinner /></div>
  const h = d.health, k = d.kpis
  const planTone = h.plan.ends_in_days == null ? 'gray' : h.plan.ends_in_days <= 3 ? 'red' : h.plan.ends_in_days < 14 ? 'amber' : 'green'
  const chan = (c: { total: number; ready: number }) => c.total === 0 ? 'not set up' : `${c.ready}/${c.total} connected`
  const fix = async (n: Need) => { if (!n.action || !window.confirm(`${n.action.label}?`)) return; try { const r = await api.post(n.action.url, n.action.body ?? {}); toast.success(r.data.message); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not apply that.') } }
  const logout = async (u: { id: number; name: string }) => { if (!window.confirm(`Sign ${u.name} out of every device?`)) return; try { const r = await api.post(`/admin/users/${u.id}/logout-all`); toast.success(r.data.message) } catch { toast.error('Could not sign out.') } setMenu(null) }

  return (
    <div className="space-y-4" onClick={() => setMenu(null)}>
      <h1 className="text-lg font-semibold text-gray-900">Admin Home</h1>

      {/* Health strip */}
      <div className="flex flex-wrap gap-2">
        <Chip tone={planTone} to={() => nav('/plan-purchase')}>📦 Plan: {h.plan.name ?? '—'}{h.plan.ends_in_days != null && ` · ${h.plan.ends_in_days < 0 ? 'expired' : `ends in ${h.plan.ends_in_days} days`}`}</Chip>
        <Chip tone={h.seats.limit != null && h.seats.used >= h.seats.limit ? 'red' : 'gray'} to={() => nav('/staff/index')}>👥 Seats: {h.seats.used}{h.seats.limit != null ? ` / ${h.seats.limit}` : ''}</Chip>
        <Chip tone={h.roles.limit != null && h.roles.used >= h.roles.limit ? 'red' : 'gray'} to={() => nav('/staff/roles')}>🛡️ Roles: {h.roles.used}{h.roles.limit != null ? ` / ${h.roles.limit}` : ''}{h.roles.limit != null && h.roles.used >= h.roles.limit ? ' — limit reached' : ''}</Chip>
        <Chip>💾 Storage: {mb(h.storage.used_bytes)}{h.storage.limit_bytes ? ` / ${mb(h.storage.limit_bytes)}` : ''}</Chip>
        <Chip tone={h.wallet < 500 ? (h.wallet <= 0 ? 'red' : 'amber') : 'gray'} to={() => nav('/plan-purchase?section=wallet')}>👛 Wallet: {fmt.number(h.wallet)} {h.wallet === 1 ? 'message' : 'messages'}</Chip>
        <Chip tone={Object.values(h.channels).some(c => c.total > c.ready) ? 'amber' : 'gray'}>📡 WA Chat {chan(h.channels.wa_chat)} · WA Cloud {chan(h.channels.wa_cloud)} · Social {chan(h.channels.social)}</Chip>
      </div>

      {/* KPIs */}
      <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-3">
        <Kpi label="Active users today" value={<>{k.active_today}<span className="text-sm text-gray-400"> / {k.total_users}</span></>} />
        <Kpi label="New users this month" value={k.new_this_month} to={() => nav('/staff/index')} />
        <Kpi label="No login in 7 days" value={k.no_login_7d} tone={k.no_login_7d ? 'text-amber-600' : 'text-gray-900'} to={() => nav('/staff/index')} />
        <Kpi label="Linked devices" value={k.devices} sub={k.devices_max_per_user ? `max ${k.devices_max_per_user} per person` : undefined} to={() => nav('/admin/logins')} />
        <Kpi label="Failed logins (24h)" value={k.failed_logins_24h} tone={k.failed_logins_24h ? 'text-red-600' : 'text-gray-900'} to={() => nav('/admin/logins')} />
        <Kpi label="Integrations with errors" value={k.integration_errors} tone={k.integration_errors ? 'text-red-600' : 'text-gray-900'} />
      </div>

      <div className="grid lg:grid-cols-5 gap-3">
        <div className="lg:col-span-2">
          <Card title="Needs attention">
            {d.needs.length === 0 ? <p className="text-sm text-green-700">✓ Nothing needs attention.</p> : (
              <ul className="space-y-1.5">{d.needs.map(n => (
                <li key={n.key} className="flex items-center gap-2"><button onClick={() => nav(n.to)} className="flex-1 flex items-center gap-2 text-left text-sm text-gray-700 hover:text-indigo-700"><span className={`w-2 h-2 rounded-full shrink-0 ${n.tone === 'red' ? 'bg-red-500' : 'bg-amber-400'}`} /><span className="flex-1">{n.text}</span><span className="text-gray-300">›</span></button>
                  {n.action && <button onClick={() => fix(n)} className="text-[11px] px-2 py-1 rounded bg-indigo-600 text-white whitespace-nowrap">{n.action.label}</button>}</li>))}</ul>)}
          </Card>
        </div>
        <div className="lg:col-span-3">
          <Card title="Logins — last 30 days">
            {d.logins.every(l => l.web + l.mobile + l.failed === 0) ? <p className="text-sm text-gray-500 py-12 text-center">No sign-ins recorded yet.</p> : (
              <ResponsiveContainer width="100%" height={200}>
                <ComposedChart data={d.logins.map(l => ({ ...l, label: new Date(l.date).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) }))}>
                  <CartesianGrid strokeDasharray="3 3" vertical={false} /><XAxis dataKey="label" tick={{ fontSize: 10 }} interval="preserveStartEnd" /><YAxis tick={{ fontSize: 10 }} allowDecimals={false} /><Tooltip /><Legend wrapperStyle={{ fontSize: 11 }} />
                  <Bar dataKey="web" stackId="a" fill="#6366f1" name="Web" /><Bar dataKey="mobile" stackId="a" fill="#a5b4fc" name="Mobile app" /><Line dataKey="failed" stroke="#dc2626" strokeWidth={2} dot={false} name="Failed" />
                </ComposedChart>
              </ResponsiveContainer>)}
          </Card>
        </div>
      </div>

      <div className="grid lg:grid-cols-5 gap-3">
        <div className="lg:col-span-3">
          <Card title="User activity" action={<button onClick={() => nav('/staff/index')} className="text-xs text-indigo-600 hover:underline">All staff →</button>}>
            <div className="overflow-x-auto"><table className="w-full text-xs"><thead className="text-gray-500 border-b border-gray-100"><tr>{['Name', 'Role', 'Last login', 'Device', 'Status', ''].map(x => <th key={x} className="text-left font-medium py-1.5 pr-2">{x}</th>)}</tr></thead>
              <tbody>{d.users.map(u => (
                <tr key={u.id} className="border-b border-gray-50"><td className="py-1.5 pr-2 font-medium text-gray-800">{u.name}</td><td className="pr-2">{u.role ?? <span className="text-amber-600">no role</span>}</td><td className="pr-2">{when(u.last_login_at)}</td><td className="pr-2 capitalize">{u.device}</td>
                  <td className="pr-2"><span className={`px-2 py-0.5 rounded-full ${u.active ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`}>{u.active ? 'Active' : 'Disabled'}</span></td>
                  <td className="relative text-right"><button onClick={e => { e.stopPropagation(); setMenu(menu === u.id ? null : u.id) }} className="px-2 text-gray-400 hover:text-gray-700">⋯</button>
                    {menu === u.id && <div onClick={e => e.stopPropagation()} className="absolute right-0 top-6 z-10 w-52 bg-white border border-gray-200 rounded-lg shadow-lg text-left py-1">
                      <button onClick={() => nav(`/staff/view/${u.id}`)} className="w-full text-left px-3 py-1.5 hover:bg-gray-50">Open profile</button>
                      <button onClick={() => logout(u)} className="w-full text-left px-3 py-1.5 hover:bg-gray-50">Sign out of all devices</button>
                      {u.active && <button onClick={() => { setHandover({ id: u.id, name: u.name }); setMenu(null) }} className="w-full text-left px-3 py-1.5 hover:bg-gray-50 text-red-600">Hand over & disable…</button>}
                    </div>}</td></tr>))}</tbody></table></div>
          </Card>
        </div>
        <div className="lg:col-span-2">
          <Card title="Seats & licence usage">
            <div className="space-y-3">{d.usage.map(u => {
              const pct = u.percent ?? 0, hot = pct >= 80
              const fmtV = (n: number) => u.unit === 'bytes' ? mb(n) : String(n)
              return (<div key={u.key} className="text-xs"><div className="flex justify-between items-center"><span className="text-gray-700">{u.label}</span><span className="text-gray-500">{fmtV(u.used)}{u.limit != null ? ` / ${fmtV(u.limit)}` : ''}{hot && <button onClick={() => nav('/plan-purchase')} className="ml-2 px-1.5 py-0.5 rounded bg-indigo-600 text-white">Upgrade</button>}</span></div>
                <div className="h-1.5 bg-gray-100 rounded mt-1"><div className={`h-1.5 rounded ${pct >= 100 ? 'bg-red-500' : hot ? 'bg-amber-400' : 'bg-indigo-500'}`} style={{ width: `${u.limit == null ? 0 : Math.min(pct, 100)}%` }} /></div></div>)
            })}</div>
          </Card>
        </div>
      </div>

      <div className="grid lg:grid-cols-2 gap-3">
        <Card title="Roles overview" action={<button onClick={() => nav('/staff/roles')} className="text-xs text-indigo-600 hover:underline">Roles →</button>}>
          <div className="space-y-2">{d.roles.map(r => { const max = Math.max(1, ...d.roles.map(x => x.members)); return (
            <div key={r.id} className="text-xs"><div className="flex justify-between"><span className="text-gray-700">{r.name}</span><span className="text-gray-500">{r.members} {r.members === 1 ? 'member' : 'members'}</span></div>
              <div className="h-1.5 bg-gray-100 rounded mt-1"><div className="h-1.5 rounded bg-indigo-500" style={{ width: `${r.members / max * 100}%` }} /></div>
              {r.warning && <p className="mt-1 text-amber-700 bg-amber-50 rounded px-2 py-1">⚠ {r.warning}</p>}</div>) })}</div>
        </Card>
        <Card title="Integrations">
          <div className="grid sm:grid-cols-2 gap-2">{d.integrations.map(i => (
            <div key={i.key} className="border border-gray-200 rounded-lg p-2.5 text-xs">
              <div className="flex items-center justify-between"><span className="font-medium text-gray-800">{i.label}</span><span className={`px-1.5 py-0.5 rounded-full ${i.status === 'connected' ? 'bg-green-50 text-green-700' : i.status === 'error' ? 'bg-red-50 text-red-700' : 'bg-gray-100 text-gray-500'}`}>{i.status === 'connected' ? 'Connected' : i.status === 'error' ? 'Error' : 'Not connected'}</span></div>
              <p className="text-gray-400 truncate mt-0.5">{i.detail ?? (i.status === 'not_connected' ? 'Not set up' : '')}{i.last_sync ? ` · ${when(i.last_sync)}` : ''}</p>
              {i.status !== 'connected' && <button onClick={() => nav(i.to)} className="mt-1 text-indigo-600 hover:underline">{i.status === 'error' ? 'Reconnect' : 'Connect'}</button>}</div>))}</div>
        </Card>
      </div>

      <div className="grid lg:grid-cols-3 gap-3">
        <div className="lg:col-span-2">
          <Card title="Recent admin activity" action={<button onClick={() => nav('/admin/audit-log')} className="text-xs text-indigo-600 hover:underline">Audit log →</button>}>
            {d.audit.length === 0 ? <p className="text-sm text-gray-500">Nothing recorded yet.</p> : <ul className="divide-y divide-gray-50">{d.audit.map((a, i) => <li key={i} className="py-1.5 text-xs flex gap-3"><span className="text-gray-400 w-28 shrink-0">{when(a.created_at)}</span><span className="text-gray-700 flex-1">{a.summary}</span><span className="text-gray-400">{a.user ?? 'System'}</span></li>)}</ul>}
          </Card>
        </div>
        <Card title="Billing">
          <dl className="text-sm space-y-1.5">
            <div className="flex justify-between"><dt className="text-gray-500">Renews</dt><dd className="text-gray-900">{d.billing.renews_on ? new Date(d.billing.renews_on).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—'}</dd></div>
            <div className="flex justify-between"><dt className="text-gray-500">Plan price</dt><dd className="text-gray-900">{d.billing.plan_price != null ? `₹${fmt.number(d.billing.plan_price)}` : '—'}</dd></div>
            <div className="flex justify-between"><dt className="text-gray-500">Last payment</dt><dd className="text-gray-900">{d.billing.last_payment ? `₹${fmt.number(d.billing.last_payment.amount)} · ${when(d.billing.last_payment.at)}` : '—'}</dd></div>
            <div className="flex justify-between"><dt className="text-gray-500">Wallet used (30 days)</dt><dd className="text-gray-900">{fmt.number(d.billing.wallet_used_30d)}</dd></div>
          </dl>
        </Card>
      </div>

      <div className="flex flex-wrap gap-2">
        {([['/staff/index', '➕ Add staff'], ['/staff/roles', '🛡️ New role'], ['/staff/access', '🔑 Manage access'], ['/settings/integrations/google-sheets', '🔌 Connect integration'], ['/plan-purchase?section=wallet', '👛 Recharge wallet'], ['/plan-purchase', '📦 Renew plan']] as const).map(([to, l]) => (
          <button key={l} onClick={() => nav(to)} className="px-3 py-2 rounded-lg bg-white border border-gray-200 text-sm text-gray-700 hover:bg-gray-50">{l}</button>))}
      </div>
      {handover && <HandoverModal user={handover} onClose={() => setHandover(null)} onDone={() => { setHandover(null); load() }} />}
    </div>
  )
}
