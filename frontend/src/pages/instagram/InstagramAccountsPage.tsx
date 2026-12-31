// Connect an Instagram business account and control the DM AI agent.
import { useLimit } from '@/lib/planUsage'
import LimitBadge from '@/components/plan/LimitBadge'
import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { Button, Input, Textarea, Badge, EmptyState, Modal, ConfirmModal } from '@/components/ui'
import { fmt, getError } from '@/utils'
import toast from 'react-hot-toast'
import { ConnectMethodDialog, SetupChecklistDialog } from './ConnectDialogs'
import { instagramApi, type IgAccount, type IgConversionLog, type IgMedia, type IgPage } from './api/instagram'
import { ListSkeleton } from '@/components/ui'

const META_APP_ID = import.meta.env.VITE_META_APP_ID as string | undefined
const FB_SCOPES = 'pages_show_list,pages_read_engagement,pages_messaging,instagram_basic,instagram_manage_messages,instagram_manage_comments,instagram_manage_insights,instagram_manage_events'

// Loads Facebook's JS SDK once (needed for the one-click "Continue with Facebook" login).
let fbReady: Promise<any> | null = null
function loadFb(appId: string): Promise<any> {
  if ((window as any).FB) return Promise.resolve((window as any).FB)   // already loaded by another screen
  fbReady ??= new Promise((resolve, reject) => {
    const w = window as any
    w.fbAsyncInit = () => { w.FB.init({ appId, cookie: true, xfbml: false, version: 'v21.0' }); resolve(w.FB) }
    const el = document.createElement('script')
    el.src = 'https://connect.facebook.net/en_US/sdk.js'; el.async = true
    el.onerror = () => { fbReady = null; reject(new Error('Could not load Facebook login.')) }
    document.body.appendChild(el)
  })
  return fbReady
}

// Meta must reach Laravel directly: use the configured API host (e.g. https://api.teamzo.io/api/v1), not the SPA origin.
const API_BASE = ((import.meta.env.VITE_API_URL as string | undefined) || '/api/v1').replace(/\/$/, '')
const webhookUrl = `${/^https?:\/\//.test(API_BASE) ? API_BASE : window.location.origin + API_BASE}/instagram/webhook`.replace(/^http:/, 'https:')


const EVENT_CHOICES: { key: string; label: string; help: string }[] = [
  { key: 'lead', label: 'Lead', help: 'sent as “LeadSubmitted” when a contact from this Instagram account becomes a lead in the CRM' },
  { key: 'purchase', label: 'Purchase', help: 'sent when the contact’s deal is marked won, with the deal value and currency' },
]

/** “Send conversion events to Meta” — opt-in per account (instagram_manage_events), with a log of everything sent. */
function ConversionEventsPanel({ account, onChange }: { account: IgAccount; onChange: (d: Record<string, unknown>) => void }) {
  const on = !!account.send_conversion_events
  const chosen = account.conversion_events ?? EVENT_CHOICES.map(e => e.key)
  const [log, setLog] = useState<IgConversionLog | null>(null)

  useEffect(() => {
    if (!on) { setLog(null); return }
    instagramApi.conversionEvents(account.id).then(r => setLog(r.data)).catch(() => setLog(null))
  }, [on, account.id])

  const toggleEvent = (key: string, checked: boolean) =>
    onChange({ conversion_events: checked ? [...new Set([...chosen, key])] : chosen.filter(k => k !== key) })

  return (
    <div className="mt-4 pt-4 border-t border-gray-100 space-y-3">
      <label className="flex items-start gap-2 text-sm">
        <input type="checkbox" className="mt-0.5" checked={on} onChange={e => onChange({ send_conversion_events: e.target.checked, ...(e.target.checked && !account.conversion_events ? { conversion_events: chosen } : {}) })} />
        <span>
          <span className="font-medium">Send conversion events to Meta</span>
          <span className="block text-xs text-gray-500">
            Tells Meta when a conversation from this account becomes a lead or a sale, so your Click-to-Instagram-Direct ads can optimise for real results and show true cost per lead.
            Uses the <code>instagram_manage_events</code> permission. You choose the events and can turn this off at any time.
          </span>
        </span>
      </label>

      {on && (
        <>
          <div className="pl-6 space-y-1">
            {EVENT_CHOICES.map(e => (
              <label key={e.key} className="flex items-start gap-2 text-xs text-gray-600">
                <input type="checkbox" className="mt-0.5" checked={chosen.includes(e.key)} onChange={ev => toggleEvent(e.key, ev.target.checked)} />
                <span><b className="text-gray-800">{e.label}</b> — {e.help}</span>
              </label>
            ))}
          </div>

          <div className="pl-6">
            <p className="text-xs font-semibold text-gray-500 mb-1">
              Reported to Meta {log?.dataset_id && <span className="font-normal text-gray-400">· dataset {log.dataset_id}</span>}
            </p>
            {!log || log.events.length === 0 ? (
              <p className="text-xs text-gray-400">Nothing yet — events appear here as leads are created and deals are won.</p>
            ) : (
              <>
                <p className="text-xs text-gray-500 mb-1">
                  {log.totals.map(t => `${t.c} ${t.event_name}${t.v ? ` (${fmt.number(Number(t.v))})` : ''}`).join(' · ') || 'No events sent yet'}
                  {log.failed > 0 && <span className="text-red-500"> · {log.failed} failed</span>}
                </p>
                <div className="max-h-36 overflow-y-auto border border-gray-100 rounded-lg divide-y divide-gray-50">
                  {log.events.map(ev => (
                    <div key={ev.id} className="flex items-center gap-2 px-2 py-1 text-xs">
                      <Badge variant={ev.status === 'sent' ? 'green' : 'red'}>{ev.status}</Badge>
                      <span className="font-medium text-gray-700">{ev.event_name}</span>
                      {ev.value && <span className="text-gray-500">{ev.currency} {fmt.number(Number(ev.value))}</span>}
                      <span className="ml-auto text-gray-400">{new Date(ev.event_time).toLocaleString()}</span>
                      {ev.error && <span className="text-red-500 truncate max-w-[40%]" title={ev.error}>{ev.error}</span>}
                    </div>
                  ))}
                </div>
              </>
            )}
          </div>
        </>
      )}
    </div>
  )
}

export default function InstagramAccountsPage() {
  const planLim = useLimit('instagram_accounts')
  const [accounts, setAccounts] = useState<IgAccount[]>([])
  const [loading, setLoading] = useState(true)
  const [connectOpen, setConnectOpen] = useState(false)
  const [connectTab, setConnectTab] = useState<'discover' | 'manual'>('discover')
  const [saving, setSaving] = useState(false)
  const [disconnectId, setDisconnectId] = useState<number | null>(null)
  const [form, setForm] = useState({ ig_user_id: '', access_token: '', page_id: '', page_name: '' })
  const set = (k: string, v: string) => setForm(f => ({ ...f, [k]: v }))
  const [importFor, setImportFor] = useState<IgAccount | null>(null)

  // "Find my pages" — paste a User access token, list the Facebook Pages it can manage
  // (pages_show_list / pages_read_engagement) with their linked Instagram Business Account.
  const [userToken, setUserToken] = useState('')
  const [discovering, setDiscovering] = useState(false)
  const [pages, setPages] = useState<IgPage[] | null>(null)

  // "Instagram API with Instagram Login": Instagram sends the user back here with ?code&state.
  const [params, setParams] = useSearchParams()
  const navigate = useNavigate()
  const [igBusy, setIgBusy] = useState(false)
  const [methodOpen, setMethodOpen] = useState(false)
  const [setupFor, setSetupFor] = useState<number | null>(null)   // account id whose setup checklist is showing
  const startIgLogin = async () => {
    if (!planLim.guard()) return
    setIgBusy(true)
    try { window.location.href = (await instagramApi.igConnectUrl()).data.url }
    catch (e) { toast.error(getError(e)); setIgBusy(false) }
  }
  useEffect(() => {
    const code = params.get('code'), state = params.get('state'), err = params.get('error_description')
    if (err) { toast.error(err); setParams({}, { replace: true }); return }
    if (!code || !state) return
    setParams({}, { replace: true })
    setIgBusy(true)
    instagramApi.igCallback(code, state)
      .then(r => { toast.success(r.data.message); setMethodOpen(false); setSetupFor(r.data.account.id); void load() })
      .catch(e => toast.error(getError(e)))
      .finally(() => setIgBusy(false))
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const load = async () => {
    setLoading(true)
    try { setAccounts((await instagramApi.accounts()).data.accounts ?? []) }
    catch (e) { toast.error(getError(e)) }
    finally { setLoading(false) }
  }
  useEffect(() => { void load() }, [])

  const connect = async () => {
    if (!form.ig_user_id || !form.access_token) { toast.error('IG user id and token are required.'); return }
    setSaving(true)
    try {
      const r = await instagramApi.connect(form)
      toast.success(r.data.message ?? 'Connected.')
      closeConnect()
      void load()
      if (r.data.account?.id) setSetupFor(r.data.account.id)
    } catch (e) { toast.error(getError(e)) }
    finally { setSaving(false) }
  }

  const closeConnect = () => {
    setConnectOpen(false); setConnectTab('discover')
    setForm({ ig_user_id: '', access_token: '', page_id: '', page_name: '' })
    setUserToken(''); setPages(null)
  }

  const discover = async (token: string) => {
    setDiscovering(true)
    try {
      const r = await instagramApi.discoverPages(token)
      setPages(r.data.pages ?? [])
      if (!(r.data.pages ?? []).length) toast('No Facebook Pages found for this token.', { icon: 'ℹ️' })
    } catch (e) { toast.error(getError(e)) }
    finally { setDiscovering(false) }
  }

  const findPages = () => {
    if (!userToken.trim()) { toast.error('Paste a User access token first.'); return }
    void discover(userToken.trim())
  }

  // One-click: Facebook Login popup → user token → same page picker as pasting a token.
  const loginWithFacebook = async () => {
    if (!META_APP_ID) return
    try {
      const FB = await loadFb(META_APP_ID)
      FB.login((res: any) => {
        const token = res?.authResponse?.accessToken
        if (!token) { toast.error('Facebook login was cancelled or not authorised.'); return }
        void discover(token)
      }, { scope: FB_SCOPES })
    } catch (e) { toast.error(getError(e)) }
  }

  const connectPage = async (p: IgPage) => {
    if (!p.ig_linked || !p.ig_user_id || !p.page_token) return
    setSaving(true)
    try {
      const r = await instagramApi.connect({
        ig_user_id: p.ig_user_id, access_token: p.page_token, page_id: p.page_id, page_name: p.page_name,
      })
      toast.success(r.data.message ?? `Connected @${p.ig_username}.`)
      closeConnect(); void load()
      if (r.data.account?.id) setSetupFor(r.data.account.id)
    } catch (e) { toast.error(getError(e)) }
    finally { setSaving(false) }
  }

  const patch = async (a: IgAccount, d: Record<string, unknown>) => {
    try {
      await instagramApi.updateAccount(a.id, d)
      setAccounts(list => list.map(x => x.id === a.id ? { ...x, ...d } as IgAccount : x))
    } catch (e) { toast.error(getError(e)) }
  }

  const sync = async (a: IgAccount) => {
    try { await instagramApi.syncAccount(a.id); toast.success('Synced.'); void load() }
    catch (e) { toast.error(getError(e)) }
  }

  const disconnect = async () => {
    if (!disconnectId) return
    try { await instagramApi.disconnect(disconnectId); toast.success('Disconnected.'); setDisconnectId(null); void load() }
    catch (e) { toast.error(getError(e)) }
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center gap-3">
        <div className="flex-1">
          <h1 className="page-title">Instagram Accounts</h1>
          <p className="page-sub">Connect a business account, then set up the comment bot and DM AI agent</p>
        </div>
        <div className="flex items-center gap-2"><LimitBadge resource="instagram_accounts" /><Button onClick={() => planLim.guard() && setMethodOpen(true)}>Connect Instagram Account</Button></div>
      </div>

      {loading ? (
        <ListSkeleton rows={4} />
      ) : accounts.length === 0 ? (
        <EmptyState icon="📸" title="No Instagram account connected"
          desc="Connect your Instagram professional account to automate comment replies and DMs"
          action={<div className="flex flex-col items-center gap-2">
            <Button onClick={() => planLim.guard() && setMethodOpen(true)}>Connect Instagram Account</Button>
          </div>} />
      ) : (
        <div className="grid gap-4">
          {accounts.map(a => (
            <div key={a.id} className="card p-5">
              <div className="flex items-start gap-4">
                {a.profile_picture_url
                  ? <img src={a.profile_picture_url} alt="" className="w-12 h-12 rounded-full object-cover" />
                  : <div className="w-12 h-12 rounded-full bg-gradient-to-br from-pink-500 to-orange-400 flex items-center justify-center text-white text-lg">📸</div>}
                <div className="flex-1">
                  <div className="flex items-center gap-2">
                    <p className="font-semibold text-gray-900">@{a.username || a.ig_user_id}</p>
                    <Badge variant={a.is_active ? 'green' : 'gray'}>{a.is_active ? 'Active' : 'Paused'}</Badge>
                    {a.ai_enabled && <Badge variant="purple">AI agent on</Badge>}
                  </div>
                  <p className="text-xs text-gray-400 mt-0.5">
                    {fmt.number(a.followers_count)} followers · {a.automations_count ?? 0} automations · {a.conversations_count ?? 0} DM threads
                  </p>
                </div>
                <div className="flex gap-2 text-xs">
                  <Link to={`/instagram/comments?account=${a.id}`} className="text-brand-600 hover:underline">Comments</Link>
                  <button onClick={() => sync(a)} className="text-brand-600 hover:underline">Sync</button>
                  <button onClick={() => setImportFor(a)} className="text-brand-600 hover:underline">Import posts</button>
                  <button onClick={() => patch(a, { is_active: !a.is_active })} className="text-gray-500 hover:underline">{a.is_active ? 'Pause' : 'Resume'}</button>
                  <button onClick={() => setDisconnectId(a.id)} className="text-red-500 hover:underline">Disconnect</button>
                </div>
              </div>

              {/* AI agent settings */}
              <div className="mt-4 pt-4 border-t border-gray-100 space-y-3">
                <label className="flex items-center gap-2 text-sm">
                  <input type="checkbox" checked={a.ai_enabled} onChange={e => patch(a, { ai_enabled: e.target.checked })} />
                  <span className="font-medium">AI agent replies to DMs automatically</span>
                </label>
                {a.ai_enabled && (
                  <>
                    <Textarea
                      label="Brand voice / rules for the agent"
                      rows={3}
                      placeholder="You represent Bloom Yoga Studio in Kochi. Friendly, encouraging. Class times: Mon–Sat 6am & 6pm. First class free. For payments or bookings, hand off to a human."
                      defaultValue={a.ai_persona ?? ''}
                      onBlur={e => patch(a, { ai_persona: e.target.value })}
                    />
                    <label className="flex items-center gap-2 text-xs text-gray-500">
                      <input type="checkbox" checked={a.mirror_customer_style}
                        onChange={e => patch(a, { mirror_customer_style: e.target.checked })} />
                      Match each customer's language, tone and message style
                    </label>
                  </>
                )}
              </div>

              <ConversionEventsPanel account={a} onChange={d => patch(a, d)} />
            </div>
          ))}
        </div>
      )}

      {methodOpen && <ConnectMethodDialog channel="instagram" busy={igBusy} onClose={() => setMethodOpen(false)}
        onLogin={startIgLogin} onToken={() => { setMethodOpen(false); setConnectOpen(true) }} />}
      {setupFor !== null && <SetupChecklistDialog accountId={setupFor} channel="instagram" onClose={() => setSetupFor(null)} />}

      {/* Connect modal */}
      <Modal open={connectOpen} onClose={closeConnect} title="Connect Instagram account" size="lg"
        footer={connectTab === 'manual' ? (
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={closeConnect}>Cancel</Button>
            <Button onClick={connect} loading={saving}>Connect</Button>
          </div>
        ) : (
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={closeConnect}>Cancel</Button>
          </div>
        )}>
        <div className="space-y-4">
          <div className="flex gap-1 rounded-lg bg-gray-100 p-1 text-sm w-fit">
            <button type="button" onClick={() => setConnectTab('discover')}
              className={`px-3 py-1.5 rounded-md font-medium ${connectTab === 'discover' ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500'}`}>
              Find my pages
            </button>
            <button type="button" onClick={() => setConnectTab('manual')}
              className={`px-3 py-1.5 rounded-md font-medium ${connectTab === 'manual' ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500'}`}>
              Enter IDs manually
            </button>
          </div>

          {connectTab === 'discover' ? (
            <div className="space-y-3">
              {META_APP_ID && (
                <>
                  <Button onClick={loginWithFacebook} loading={discovering}>Continue with Facebook</Button>
                  <p className="text-xs text-gray-400">Sign in, allow access to your Page and Instagram account, then pick the one to connect. Or paste a token below.</p>
                </>
              )}
              <p className="text-xs text-gray-500">
                Paste a <b>User access token</b> (Graph API Explorer, or your login flow) granted with{' '}
                <code>pages_show_list</code>, <code>pages_read_engagement</code> and{' '}
                <code>instagram_basic</code>. We'll list the Facebook Pages it can manage — pick the
                one linked to your Instagram Business Account.
              </p>
              <div className="flex gap-2">
                <Input className="flex-1" value={userToken} onChange={e => setUserToken(e.target.value)}
                  type="password" placeholder="EAAG... user access token" />
                <Button variant="secondary" onClick={findPages} loading={discovering}>Find pages</Button>
              </div>

              {pages !== null && (
                <div className="border border-gray-200 rounded-lg divide-y divide-gray-100 max-h-72 overflow-y-auto">
                  {pages.length === 0 ? (
                    <p className="p-3 text-sm text-gray-400">No pages found for this token.</p>
                  ) : pages.map(p => (
                    <div key={p.page_id} className="p-3 flex items-center gap-3">
                      {p.ig_avatar
                        ? <img src={p.ig_avatar} alt="" className="w-9 h-9 rounded-full object-cover" />
                        : <div className="w-9 h-9 rounded-full bg-gray-100 flex items-center justify-center text-sm">{p.ig_linked ? '📸' : '📄'}</div>}
                      <div className="flex-1 min-w-0">
                        <p className="text-sm font-medium text-gray-900 truncate">{p.page_name}</p>
                        <p className="text-xs text-gray-400 truncate">
                          {p.ig_linked
                            ? <>@{p.ig_username} · {fmt.number(p.ig_followers ?? 0)} followers</>
                            : 'No Instagram Business Account linked'}
                        </p>
                      </div>
                      <Button size="sm" disabled={!p.ig_linked} onClick={() => connectPage(p)} loading={saving}>
                        Connect
                      </Button>
                    </div>
                  ))}
                </div>
              )}
            </div>
          ) : (
            <div className="space-y-3">
              <p className="text-xs text-gray-500">
                From your Facebook app: the <b>Instagram Business Account ID</b> and a <b>Page access token</b> with
                <code className="mx-1">instagram_basic</code>,
                <code className="mx-1">instagram_manage_messages</code>,
                <code className="mx-1">instagram_manage_comments</code>,
                <code className="mx-1">instagram_manage_insights</code> and
                <code className="mx-1">pages_messaging</code>.
              </p>
              <Input label="Instagram Business Account ID *" value={form.ig_user_id} onChange={e => set('ig_user_id', e.target.value)} placeholder="17841400000000000" />
              <Input label="Page access token *" value={form.access_token} onChange={e => set('access_token', e.target.value)} type="password" />
              <div className="grid grid-cols-2 gap-3">
                <Input label="Page ID" value={form.page_id} onChange={e => set('page_id', e.target.value)} />
                <Input label="Page name" value={form.page_name} onChange={e => set('page_name', e.target.value)} />
              </div>
            </div>
          )}

          <p className="text-xs text-gray-400 border-t border-gray-100 pt-3">
            Webhook URL for your app: <code>{webhookUrl}</code>
            {' '}— subscribe to <b>comments</b> and <b>messages</b>.
          </p>
        </div>
      </Modal>

      <ConfirmModal
        open={disconnectId !== null}
        title="Disconnect this account?"
        message="Automations and DM history are kept but stop running until you reconnect."
        onConfirm={disconnect}
        onCancel={() => setDisconnectId(null)}
      />

      {importFor && <ImportPostsModal account={importFor} onClose={() => setImportFor(null)} onDone={load} />}
    </div>
  )
}

function ImportPostsModal({ account, onClose, onDone }: { account: IgAccount; onClose: () => void; onDone: () => void }) {
  const [media, setMedia] = useState<IgMedia[]>([])
  const [selected, setSelected] = useState<Set<string>>(new Set())
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    instagramApi.accountMedia(account.id)
      .then(r => setMedia((r.data.media ?? []).filter((m: IgMedia) => m.media_url || m.thumbnail_url)))
      .catch(e => toast.error(getError(e)))
      .finally(() => setLoading(false))
  }, [account.id])

  const toggle = (id: string) => setSelected(s => {
    const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n
  })

  const run = async (all: boolean) => {
    setBusy(true)
    try {
      const r = await instagramApi.importListings(account.id, all ? undefined : [...selected])
      toast.success(r.data.message ?? 'Imported.')
      onDone(); onClose()
    } catch (e) { toast.error(getError(e)) }
    finally { setBusy(false) }
  }

  return (
    <Modal open onClose={onClose} size="xl" title={`Import posts from @${account.username}`}
      footer={
        <div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button variant="secondary" onClick={() => run(false)} loading={busy} disabled={selected.size === 0}>Import {selected.size || ''} selected</Button>
          <Button onClick={() => run(true)} loading={busy}>Import all</Button>
        </div>
      }>
      <p className="text-xs text-gray-500 mb-3">
        Each post becomes a <b>draft</b> listing with its photo and caption. Price is auto-detected from the caption where possible — review and complete the vertical fields under Listings &amp; Products.
      </p>
      {loading ? (
        <p className="text-sm text-gray-400">Loading posts…</p>
      ) : media.length === 0 ? (
        <p className="text-sm text-gray-400">No posts found on this account.</p>
      ) : (
        <div className="grid grid-cols-4 gap-2 max-h-[420px] overflow-y-auto">
          {media.map(m => {
            const on = selected.has(m.id)
            return (
              <button key={m.id} type="button" onClick={() => toggle(m.id)}
                className={`relative rounded-lg overflow-hidden border-2 text-left ${on ? 'border-brand-500' : 'border-transparent'}`}>
                <img src={m.thumbnail_url || m.media_url} alt="" className="w-full h-24 object-cover" />
                <div className="p-1 text-[10px] text-gray-500 line-clamp-2 h-8">{m.caption || '(no caption)'}</div>
                {on && <span className="absolute top-1 right-1 bg-brand-600 text-white text-xs w-4 h-4 rounded-full flex items-center justify-center">✓</span>}
              </button>
            )
          })}
        </div>
      )}
    </Modal>
  )
}
