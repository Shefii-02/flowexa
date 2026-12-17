// src/pages/connect/ConnectAuthorizePage.tsx — "Claude wants to access Teamzo" consent screen.
// Lives outside DashboardLayout; checks auth itself and bounces to /login?next=… when signed out.
import { useEffect, useState } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { useAppDispatch, useAppSelector } from '@/store'
import { fetchMeThunk } from '@/store/slices'
import { isTrustedRedirectHost, mcpApi, McpClientInfo } from '@/api/mcpApi'
import { Button, Spinner } from '@/components/ui'

const ERROR_COPY: Record<string, string> = {
  ai_connectors_disabled: 'AI connectors are turned off for your company. Ask your owner to turn them on in Settings → AI connections.',
  ai_access_disabled: 'AI app access is turned off for your account. Ask your admin to enable it in Staff → Access.',
  module_not_available: 'AI connectors are not part of your plan.',
  company_inactive: 'Your company account is not active.',
}

// Inside another site's frame the Allow button could be clickjacked: show nothing actionable there.
function isFramed(): boolean {
  try { return window.top !== window.self } catch { return true }
}

function errorText(err: any): string {
  const d = err?.response?.data
  const code = d?.error_code
  if (code && ERROR_COPY[code]) return ERROR_COPY[code]
  return d?.message || d?.error_description || err?.message || 'Something went wrong. Please try again.'
}

export default function ConnectAuthorizePage() {
  const dispatch = useAppDispatch()
  const navigate = useNavigate()
  const location = useLocation()
  const { token, user } = useAppSelector((s) => s.auth)

  const q = new URLSearchParams(location.search)
  const clientId = q.get('client_id') ?? ''
  const redirectUri = q.get('redirect_uri') ?? ''
  const incomplete = !clientId || !redirectUri
  const [framed] = useState(isFramed)

  const [client, setClient] = useState<McpClientInfo | null>(null)
  const [loadError, setLoadError] = useState('')
  const [meFailed, setMeFailed] = useState(false)
  const [meAttempt, setMeAttempt] = useState(0)
  const [write, setWrite] = useState(false)   // spec: "Make changes" starts unchecked
  const [send, setSend] = useState(false)
  const [remove, setRemove] = useState(false)   // deleting is a separate, off-by-default permission
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  // Signed out → login, then come straight back here.
  useEffect(() => {
    if (framed) return
    if (!token) navigate('/login?next=' + encodeURIComponent(location.pathname + location.search), { replace: true })
  }, [framed, token, navigate, location.pathname, location.search])

  // Hard load: token is in storage but the user isn't loaded yet. A 401 signs out (the slice clears the token → login above);
  // anything else (offline, 5xx) shows a retry instead of spinning forever.
  useEffect(() => {
    if (framed || !token || user) return
    let live = true
    setMeFailed(false)
    dispatch(fetchMeThunk()).then((a) => {
      if (live && fetchMeThunk.rejected.match(a) && (a.payload as { status?: number } | undefined)?.status !== 401) setMeFailed(true)
    })
    return () => { live = false }
  }, [framed, token, user, dispatch, meAttempt])

  // Back from the AI app via the browser's back button: the page comes out of the bfcache with busy still true.
  useEffect(() => {
    const onShow = (e: PageTransitionEvent) => { if (e.persisted) setBusy(false) }
    window.addEventListener('pageshow', onShow)
    return () => window.removeEventListener('pageshow', onShow)
  }, [])

  useEffect(() => {
    if (framed || !token || incomplete) return
    let live = true
    setLoadError('')
    mcpApi.client(clientId, redirectUri)
      .then((r) => { if (live) setClient(r.data) })
      .catch((e) => { if (live) setLoadError(errorText(e)) })
    return () => { live = false }
  }, [framed, token, incomplete, clientId, redirectUri])

  const shell = (children: React.ReactNode) => (
    <div className="min-h-screen bg-gradient-to-br from-brand-50 via-white to-blue-50 flex items-center justify-center p-4">
      <div className="w-full max-w-md">
        <div className="text-center mb-6">
          <img src="/teamzo-icon.png" alt="Teamzo" className="w-14 h-14 rounded-2xl mx-auto mb-3 shadow-lg" />
        </div>
        <div className="card p-6 space-y-4">{children}</div>
      </div>
    </div>
  )

  if (framed) {
    return shell(<p className="text-sm text-gray-700 text-center">This page can't be shown inside another site.</p>)
  }
  if (incomplete) {
    return shell(<p className="text-sm text-gray-700 text-center">This connection link is incomplete. Start again from your AI app.</p>)
  }
  if (!token) return null
  if (loadError) return shell(<div className="bg-red-50 border border-red-200 text-red-700 text-sm px-3 py-2 rounded-lg">{loadError}</div>)
  if (!user && meFailed) {
    return shell(
      <>
        <p className="text-sm text-gray-700 text-center">Couldn't load your account. Check your connection and try again.</p>
        <Button className="w-full" onClick={() => setMeAttempt((n) => n + 1)}>Retry</Button>
      </>
    )
  }
  if (!user || !client) {
    return shell(<div className="flex justify-center py-6"><Spinner size="lg" /></div>)
  }

  const body = () => ({
    client_id: clientId,
    redirect_uri: redirectUri,
    code_challenge: q.get('code_challenge') ?? '',
    code_challenge_method: q.get('code_challenge_method') ?? '',
    state: q.get('state') ?? '',
    scopes: ['teamzo.read', ...(write ? ['teamzo.write'] : []), ...(send ? ['teamzo.send'] : []), ...(remove ? ['teamzo.delete'] : [])],
  })

  const submit = async (action: 'approve' | 'deny') => {
    if (busy) return
    setBusy(true); setError('')
    try {
      const res = await mcpApi[action](body())
      window.location.href = res.data.redirect
    } catch (e) {
      setError(errorText(e))
      setBusy(false)
    }
  }

  const companyName = (user.company as any)?.name
  const unverified = !isTrustedRedirectHost(client.redirect_host)

  return shell(
    <>
      <div className="text-center">
        <h1 className="text-lg font-bold text-gray-900">{client.client_name} wants to access Teamzo</h1>
        <p className="text-sm text-gray-600 mt-1">as {user.name}{companyName ? ` · ${companyName}` : ''}</p>
        <p className="text-sm text-gray-700 mt-3">
          After you allow, Teamzo will send you back to <strong className="font-semibold text-gray-900 break-all">{client.redirect_host}</strong>.
        </p>
      </div>

      {unverified && (
        <div className="bg-amber-50 border border-amber-200 text-amber-800 text-sm px-3 py-2 rounded-lg">
          <p className="font-semibold">Unverified app</p>
          <p>This app is not Claude. Only continue if you started this connection yourself.</p>
        </div>
      )}

      {error && <div className="bg-red-50 border border-red-200 text-red-700 text-sm px-3 py-2 rounded-lg">{error}</div>}

      <div className="space-y-3">
        <label className="flex items-start gap-2 text-sm text-gray-700">
          <input type="checkbox" className="mt-0.5" checked disabled readOnly />
          <span>Read your data</span>
        </label>
        <label className="flex items-start gap-2 text-sm text-gray-700">
          <input type="checkbox" className="mt-0.5" checked={write} disabled={busy} onChange={(e) => setWrite(e.target.checked)} />
          <span>Make changes (create and update)</span>
        </label>
        <label className="flex items-start gap-2 text-sm text-gray-700">
          <input type="checkbox" className="mt-0.5" checked={send} disabled={busy} onChange={(e) => setSend(e.target.checked)} />
          <span>Send WhatsApp messages</span>
        </label>
        <label className="flex items-start gap-2 text-sm text-gray-700">
          <input type="checkbox" className="mt-0.5" checked={remove} disabled={busy} onChange={(e) => setRemove(e.target.checked)} />
          <span>Delete things (templates, campaigns, surveys …). Leave this off unless you want {client.client_name} to be able to delete.</span>
        </label>
        {remove && <p className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">Deleting cannot be undone from the AI app. Your company must also have deleting switched on, and your own Teamzo role must allow it.</p>}
      </div>

      <div className="flex gap-3 pt-2">
        <Button variant="secondary" className="flex-1" disabled={busy} onClick={() => submit('deny')}>Deny</Button>
        <Button className="flex-1" disabled={busy} loading={busy} onClick={() => submit('approve')}>Allow</Button>
      </div>
    </>
  )
}
