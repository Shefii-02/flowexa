// Leads → API Integration. Two tabs: the bearer tokens another system uses to push / read leads, and the documentation for the calls.
import { confirmDialog } from '@/lib/confirmDialog'
import { useCallback, useEffect, useState } from 'react'
import { Link, useLocation } from 'react-router-dom'
import toast from 'react-hot-toast'
import { leadApiTokenApi, leadCategoryApi, staffApi } from '@/api'
import { BASE_URL } from '@/api/client'
import { Badge, Button, Drawer, EmptyState, Modal, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import { useLeadPriorities } from '@/hooks/useLeadPriorities'
import LeadApiDocs from './components/LeadApiDocs'
import ApiLeadsTab from './components/ApiLeadsTab'
import ApiTokenTester from './components/ApiTokenTester'

type Token = { id: number; name: string; prefix: string; scopes: string[]; default_source: string; default_category: string | null; default_priority: string | null
  default_country_code: string | null; default_assign_to: number | null; is_active: boolean; expires_at: string | null; last_used_at: string | null; usage_count: number; created_at: string }

const blank = { name: '', read: true, write: true, default_source: 'api', default_category: '', default_priority: '', default_country_code: '91', default_assign_to: '', expires_at: '' }

export default function LeadApiIntegrationPage() {
  const path = useLocation().pathname
  const docs = path.endsWith('/docs')
  const leadsTab = path.endsWith('/leads')
  const { priorities, keys: PRIORITIES } = useLeadPriorities()
  const [categories, setCategories] = useState<string[]>([])
  const [tokens, setTokens] = useState<Token[] | null>(null)
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [form, setForm] = useState(blank)
  const [creating, setCreating] = useState(false)
  const [busy, setBusy] = useState(false)
  const [secret, setSecret] = useState<{ token: string; name: string } | null>(null)   // shown once
  const [logsFor, setLogsFor] = useState<Token | null>(null)
  const [logs, setLogs] = useState<any[] | null>(null)

  const load = useCallback(() => { leadApiTokenApi.list().then((r) => setTokens(r.data.data)).catch((e) => toast.error(getError(e))) }, [])
  useEffect(() => { load(); leadCategoryApi.list({ names_only: true, active_only: true }).then((r) => setCategories(r.data.categories ?? [])).catch(() => undefined); staffApi.list({ per_page: 200 }).then((r) => setStaff((r.data.data ?? r.data.staff ?? []).map((x: any) => ({ id: x.id, name: x.name })))).catch(() => undefined) }, [load])

  const create = async () => {
    if (!form.name.trim()) return toast.error('Give the token a name — for example the website form or system that will use it.')
    if (!form.read && !form.write) return toast.error('Allow at least one permission.')
    setBusy(true)
    try {
      const r = await leadApiTokenApi.create({
        name: form.name.trim(), scopes: [form.read && 'leads:read', form.write && 'leads:write'].filter(Boolean), default_source: form.default_source || 'api',
        default_category: form.default_category || null, default_priority: form.default_priority || null, default_country_code: form.default_country_code || null,
        default_assign_to: form.default_assign_to ? Number(form.default_assign_to) : null, expires_at: form.expires_at || null,
      })
      setSecret({ token: r.data.token, name: form.name.trim() }); setCreating(false); setForm(blank); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const act = async (fn: () => Promise<any>, ok: string) => { try { const r = await fn(); toast.success(ok); load(); return r } catch (e) { toast.error(getError(e)) } }
  const openLogs = (t: Token) => { setLogsFor(t); setLogs(null); leadApiTokenApi.logs(t.id).then((r) => setLogs(r.data.data)).catch((e) => toast.error(getError(e))) }
  const copy = (s: string) => navigator.clipboard?.writeText(s).then(() => toast.success('Copied.'), () => toast.error('Copy failed — select and copy it by hand.'))

  return (
    <div className="space-y-5 max-w-5xl">
      <div>
        <h1 className="page-title">🔌 Lead API integration</h1>
        <p className="page-sub">Let your website forms, ad platforms or other systems send leads here — and read or update them — with a secure access token.</p>
      </div>
      <div className="flex gap-2" role="tablist">
        {[['/crm/leads/api', 'Access tokens'], ['/crm/leads/api/leads', 'API leads'], ['/crm/leads/api/docs', 'Documentation']].map(([to, label]) => (
          <Link key={to} to={to} role="tab" aria-selected={path === to}
            className={`rounded-full border px-4 py-1.5 text-sm ${path === to ? 'border-brand-500 bg-brand-50 font-semibold text-brand-700' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>{label}</Link>
        ))}
      </div>

      {leadsTab ? <ApiLeadsTab tokens={(tokens ?? []).map((t) => ({ id: t.id, name: t.name }))} staff={staff} /> : docs ? <LeadApiDocs baseUrl={`${BASE_URL.startsWith('http') ? BASE_URL : window.location.origin + BASE_URL}/public/leads`} /> : (
        <>
          <div className="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
            <p className="font-medium">How it works</p>
            <ol className="mt-1 list-decimal pl-5 space-y-0.5">
              <li>Create a token below and copy it — it is shown <b>once</b>; only a scrambled copy is stored here.</li>
              <li>The other system sends it as <code className="rounded bg-white px-1">Authorization: Bearer &lt;token&gt;</code> on every call.</li>
              <li>Leads it sends appear in <b>Leads</b> with the source and category you set, and follow your assignment rules.</li>
            </ol>
            <p className="mt-1">Full examples are in the <Link to="/crm/leads/api/docs" className="font-medium underline">Documentation</Link> tab.</p>
          </div>

          <ApiTokenTester baseUrl={`${BASE_URL.startsWith('http') ? BASE_URL : window.location.origin + BASE_URL}/public/leads`} />

          <div className="flex justify-end"><Button onClick={() => setCreating(true)}>+ New access token</Button></div>

          {!tokens ? <div className="flex justify-center py-10"><Spinner /></div> : tokens.length === 0 ? (
            <EmptyState icon="🔑" title="No access tokens yet" desc="Create one to connect a website form or another system." />
          ) : (
            <div className="card divide-y divide-gray-100">
              {tokens.map((t) => (
                <div key={t.id} className="flex flex-wrap items-center gap-3 px-5 py-3" data-testid="api-token-row">
                  <div className="min-w-0 flex-1">
                    <p className="font-medium text-gray-900">{t.name} {!t.is_active && <Badge variant="gray">Disabled</Badge>} {t.expires_at && new Date(t.expires_at) < new Date() && <Badge variant="red">Expired</Badge>}</p>
                    <p className="text-xs text-gray-500"><code>{t.prefix}…</code> · {t.scopes.map((s) => (s === 'leads:read' ? 'Read' : 'Write')).join(' + ')} · source “{t.default_source}”{t.default_category ? ` · ${t.default_category}` : ''}
                      {t.expires_at ? ` · expires ${fmt.date(t.expires_at)}` : ''}</p>
                    <p className="text-[11px] text-gray-400">{t.usage_count} call{t.usage_count === 1 ? '' : 's'} · {t.last_used_at ? `last used ${fmt.relative(t.last_used_at)}` : 'never used'}</p>
                  </div>
                  <div className="flex flex-wrap gap-2 text-xs">
                    <button className="rounded-lg border border-gray-200 px-2.5 py-1 hover:bg-gray-50" onClick={() => openLogs(t)}>Recent calls</button>
                    <button className="rounded-lg border border-gray-200 px-2.5 py-1 hover:bg-gray-50" onClick={() => act(() => leadApiTokenApi.update(t.id, { is_active: !t.is_active }), t.is_active ? 'Token disabled.' : 'Token enabled.')}>{t.is_active ? 'Disable' : 'Enable'}</button>
                    <button className="rounded-lg border border-amber-200 px-2.5 py-1 text-amber-700 hover:bg-amber-50" onClick={async () => (await confirmDialog(`Make a new token for “${t.name}”? The old one stops working immediately.`)) && act(async () => { const r = await leadApiTokenApi.regenerate(t.id); setSecret({ token: r.data.token, name: t.name }); return r }, 'New token created.')}>New token</button>
                    <button className="rounded-lg border border-red-200 px-2.5 py-1 text-red-600 hover:bg-red-50" onClick={async () => (await confirmDialog(`Revoke “${t.name}”? Systems using it stop working.`)) && act(() => leadApiTokenApi.remove(t.id), 'Token revoked.')}>Revoke</button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </>
      )}

      <Modal open={creating} onClose={() => setCreating(false)} size="lg" title="New access token"
        footer={<div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setCreating(false)}>Cancel</Button><Button loading={busy} onClick={create}>Create token</Button></div>}>
        <div className="space-y-3 text-sm">
          <label className="block"><span className="label">Name</span><input className="input w-full mt-1" placeholder="e.g. Website enquiry form" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} autoFocus /></label>
          <div><span className="label">Permissions</span>
            <div className="mt-1 flex gap-5">
              <label className="flex items-center gap-1.5"><input type="checkbox" checked={form.read} onChange={(e) => setForm({ ...form, read: e.target.checked })} /> Read leads</label>
              <label className="flex items-center gap-1.5"><input type="checkbox" checked={form.write} onChange={(e) => setForm({ ...form, write: e.target.checked })} /> Create &amp; update leads</label>
            </div></div>
          <p className="text-xs text-gray-500">Leads that arrive through this token get these defaults unless the call says otherwise:</p>
          <div className="grid grid-cols-2 gap-3">
            <label className="block"><span className="label">Lead source</span><input className="input w-full mt-1" value={form.default_source} onChange={(e) => setForm({ ...form, default_source: e.target.value })} /><span className="text-[11px] text-gray-400">Default “api” — switch it on / off under Assignment rules → Lead sources.</span></label>
            <label className="block"><span className="label">Category (optional)</span><select className="select w-full mt-1" value={form.default_category} onChange={(e) => setForm({ ...form, default_category: e.target.value })}><option value="">No category</option>{categories.map((c) => <option key={c} value={c}>{c}</option>)}</select></label>
            <label className="block"><span className="label">Priority (optional)</span>
              <select className="select w-full mt-1" value={form.default_priority} onChange={(e) => setForm({ ...form, default_priority: e.target.value })}><option value="">Company default</option>{PRIORITIES.map((k) => <option key={k} value={k}>{priorities?.find((r) => r.key === k)?.label ?? k}</option>)}</select></label>
            <label className="block"><span className="label">Assign to (optional)</span>
              <select className="select w-full mt-1" value={form.default_assign_to} onChange={(e) => setForm({ ...form, default_assign_to: e.target.value })}><option value="">Use my assignment rules</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
            <label className="block"><span className="label">Country code for 10-digit numbers</span><input className="input w-full mt-1" placeholder="91" value={form.default_country_code} onChange={(e) => setForm({ ...form, default_country_code: e.target.value.replace(/\D/g, '').slice(0, 4) })} /><span className="text-[11px] text-gray-400">WhatsApp needs the full number. A number sent as just 10 digits (9846366783) gets this code put in front (91 → 919846366783). Numbers that already include a country code are left as they are. Leave empty to reject 10-digit numbers.</span></label>
            <label className="block"><span className="label">Expires on (optional)</span><input type="date" className="input w-full mt-1" value={form.expires_at} onChange={(e) => setForm({ ...form, expires_at: e.target.value })} /></label>
          </div>
        </div>
      </Modal>

      <Modal open={secret !== null} onClose={() => setSecret(null)} size="md" title="Copy your token now"
        footer={<div className="flex justify-end"><Button onClick={() => setSecret(null)}>I have copied it</Button></div>}>
        {secret && (
          <div className="space-y-3 text-sm">
            <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">This is the only time “{secret.name}” is shown. Store it somewhere safe — if you lose it, make a new token.</p>
            <div className="flex items-center gap-2"><code className="flex-1 break-all rounded-lg bg-gray-900 px-3 py-2 text-xs text-green-300" data-testid="api-token-secret">{secret.token}</code><Button variant="secondary" onClick={() => copy(secret.token)}>Copy</Button></div>
            <p className="text-xs text-gray-500">Send it as <code>Authorization: Bearer {secret.token.slice(0, 10)}…</code> — see the <Link to="/crm/leads/api/docs" className="underline" onClick={() => setSecret(null)}>documentation</Link>.</p>
          </div>
        )}
      </Modal>

      <Drawer open={logsFor !== null} onClose={() => setLogsFor(null)} size="md" title={`Recent calls — ${logsFor?.name ?? ''}`}>
        {!logs ? <div className="flex justify-center py-8"><Spinner /></div> : logs.length === 0 ? <p className="text-sm text-gray-400">No calls yet.</p> : (
          <ul className="divide-y divide-gray-100 text-xs">
            {logs.map((l, i) => (
              <li key={i} className="py-2"><div className="flex justify-between gap-2"><span><b>{l.method}</b> <code>{l.path}</code></span><span className={l.status < 300 ? 'text-green-700' : 'text-red-600'}>{l.status}</span></div>
                <div className="text-gray-400">{new Date(l.created_at).toLocaleString()} · {l.ip}{l.note ? ` · ${l.note}` : ''}</div></li>
            ))}
          </ul>
        )}
      </Drawer>
    </div>
  )
}
