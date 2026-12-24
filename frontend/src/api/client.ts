// src/api/client.ts
import axios, { AxiosInstance, AxiosError } from 'axios'
import toast from 'react-hot-toast'
import { store } from '@/store'
import { getDeviceId, getDeviceName } from '@/lib/deviceId'
import { setToken, setForbidden, setSessionExpired, setConnectionError } from '@/store/slices'

export const BASE_URL = import.meta.env.VITE_API_URL || '/api/v1'

export const api: AxiosInstance = axios.create({
  baseURL: BASE_URL,
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  timeout: 30_000,
})

// ── Request: check the token first, then attach it ─────────────────────────────
// Every call (page load, button tap, any action) passes through here. If the JWT is expired — or about
// to expire in the next 30s — ONE shared refresh runs first and the request waits for it, then goes out
// with the fresh token. If the refresh fails the request is cancelled and the user is sent to /login
// (markSessionExpired -> DashboardLayout logs out + redirects). No request ever fires with a dead token.
// sign-in style calls: never carry a (possibly dead) token, and a 401 on them is a wrong answer — not an expired session
const AUTH_OPEN = /\/auth\/(login|register|forgot|reset|otp|verify)/i
const NO_PRECHECK = /\/auth\/(login|register|refresh|forgot|reset|otp|verify)|\/public\//i
const tokenExpiresInMs = (token: string): number | null => {
  try {
    const payload = JSON.parse(atob(token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/')))
    return typeof payload.exp === 'number' ? payload.exp * 1000 - Date.now() : null
  } catch { return null }
}
let refreshPromise: Promise<string> | null = null
const refreshOnce = (): Promise<string> => {
  if (!refreshPromise) {
    refreshPromise = api.post('/auth/refresh', undefined, { _skipPreCheck: true } as any)
      .then(({ data }) => { store.dispatch(setToken(data.access_token)); return data.access_token as string })
      .finally(() => { refreshPromise = null })
  }
  return refreshPromise
}

api.interceptors.request.use(async (config) => {
  let token = store.getState().auth.token
  if (token && !(config as any)._skipPreCheck && !NO_PRECHECK.test(config.url || '') && !refreshFailed) {
    const left = tokenExpiresInMs(token)
    if (left !== null && left < 30_000) {
      try {
        token = await refreshOnce()
      } catch (e) {
        if (isOutage(e)) {            // can't reach the server to refresh: NOT an expired session — keep the login
          reportOutage(e)
          throw e
        }
        const err = e as AxiosError<{ message?: string }>
        markSessionExpired(err.response?.data?.message || 'Your session has expired. Please log in again.')
        throw new axios.Cancel('Session expired')
      }
    }
  }
  // A FormData body must go out as multipart. The instance default is `Content-Type: application/json`, and axios v1
  // honours that by serialising the FormData to JSON — turning every File into `{}` (the server then sees no upload,
  // e.g. "The selfie field must be an image"). Dropping the header lets the browser add the multipart boundary itself.
  if (typeof FormData !== 'undefined' && config.data instanceof FormData) {
    config.headers.delete?.('Content-Type')
    delete (config.headers as any)['Content-Type']
  }
  if (token && !AUTH_OPEN.test(config.url || '')) config.headers.Authorization = `Bearer ${token}`
  else if (AUTH_OPEN.test(config.url || '')) delete (config.headers as any).Authorization
  config.headers['X-Device-Id'] = getDeviceId()
  config.headers['X-Device-Name'] = getDeviceName()
  return config
})

// ── Response: handle 401 / token refresh ──────────────────────────────────────
let isRefreshing = false
// Once a refresh attempt genuinely fails, the refresh token itself is dead —
// stop retrying it for the rest of this session and go straight to the
// session-expired screen for any further 401.
let refreshFailed = false
let queue: Array<{ resolve: (v: unknown) => void; reject: (e: unknown) => void }> = []

// A valid access token for callers that talk to a DIFFERENT server than this client (e.g. chat-server): same
// expiry pre-check + shared refresh as the request interceptor above. Never throws — a failed refresh just
// returns whatever token we have and the server's 401 surfaces through the normal error path.
export const getFreshToken = async (): Promise<string | null> => {
  let token = store.getState().auth.token
  if (token && !refreshFailed) {
    const left = tokenExpiresInMs(token)
    if (left !== null && left < 30_000) {
      try { token = await refreshOnce() } catch { /* handled by the next api call */ }
    }
  }
  return token
}

// Called when another tab hands this tab a fresh token (see the `storage`
// listener in store/index.ts) — clears this tab's "refresh is dead" flag so
// it doesn't keep treating the session as unrecoverable after a token it
// never saw itself arrives.
export const resetRefreshState = () => {
  refreshFailed = false
}

// Could the API simply not be reached / not answer properly? (offline, timeout, gateway down, 502-504)
// That is an outage, never an auth failure: the user stays signed in and gets the Network / Server page.
const isOutage = (e: unknown): boolean => {
  const err = e as AxiosError
  if (axios.isCancel(e)) return false
  if (!err?.response) return true // no response at all: offline, DNS, refused, timed out
  return [502, 503, 504].includes(err.response.status)
}
const reportOutage = (e: unknown) => {
  const err = e as AxiosError
  const offline = typeof navigator !== 'undefined' && navigator.onLine === false
  store.dispatch(setConnectionError({
    kind: offline ? 'network' : 'server',
    message: err.code === 'ECONNABORTED' ? 'The server took too long to respond.' : offline ? '' : (err.message || ''),
    url: (err.config?.baseURL ?? '') + (err.config?.url ?? ''),
    status: err.response?.status,
    at: new Date().toISOString(),
  }))
}

const flushQueue = (error: AxiosError | null, token: string | null = null) => {
  queue.forEach((p) => (error ? p.reject(error) : p.resolve(token)))
  queue = []
}

// A request/refresh chain ends here: the token can't be renewed. Surface the
// "please log in again" screen (DashboardLayout renders it in place of the
// page) instead of a silent hard redirect — the request itself still rejects
// normally so existing callers behave as before. Auth state is only cleared
// when the user clicks that screen's "Log out" button.
const markSessionExpired = (message: string) => {
  refreshFailed = true
  store.dispatch(setSessionExpired({ message, at: new Date().toISOString() }))
}

api.interceptors.response.use(
  (res) => {
    // a fresh sign-in: forget the earlier "refresh is dead" verdict — otherwise the new session was treated as expired until a page reload
    if (/\/auth\/(login|register|otp|verify)/i.test(res.config?.url || '')) { refreshFailed = false; isRefreshing = false }
    // Any successful create / update / delete may change what the plan has used — tell the usage badges to refresh.
    // a task / follow-up saved on someone's leave day: the server says so, we pass it on (the task is still saved)
    if ((res.data as any)?.leave_warning) toast((res.data as any).leave_warning, { icon: '🌴', duration: 8000 })
    if ((res.data as any)?.clash_warning) toast((res.data as any).clash_warning, { icon: '⏰', duration: 8000 })
    const m = String(res.config?.method ?? 'get').toLowerCase()
    if (m !== 'get' && m !== 'head' && m !== 'options' && !/\/auth\/|\/plan\/usage/.test(res.config?.url || '')) {
      window.dispatchEvent(new Event('plan-usage-stale'))
    }
    return res
  },
  async (error: AxiosError<{ message: string; error_code?: string }>) => {
    const original = error.config as typeof error.config & { _retry?: boolean; _skipPreCheck?: boolean }

    // The server refused a create because the plan limit is reached. That is not a permissions problem, so it must not
    // become the full-page "Access Denied" screen — show the "Limit exceeded" dialog and refresh the usage numbers.
    if (error.response?.status === 403 && error.response.data?.error_code === 'plan_limit_reached') {
      window.dispatchEvent(new CustomEvent('plan-limit', { detail: error.response.data }))
      window.dispatchEvent(new Event('plan-usage-stale'))
      return Promise.reject(error)
    }

    if (error.response?.status === 401 && !original?._retry && !AUTH_OPEN.test(original?.url || '')) {
      const errCode = error.response.data?.error_code

      if (errCode === 'token_expired' && !refreshFailed) {
        if (isRefreshing) {
          return new Promise((resolve, reject) => queue.push({ resolve, reject }))
            .then((token) => {
              original!.headers!.Authorization = `Bearer ${token}`
              return api(original!)
            })
        }
        original!._retry = true
        isRefreshing = true

        try {
          const newToken = await refreshOnce()
          flushQueue(null, newToken)
          original!.headers!.Authorization = `Bearer ${newToken}`
          return api(original!)
        } catch (e) {
          const refreshErr = e as AxiosError<{ message?: string }>
          flushQueue(refreshErr, null)
          if (isOutage(refreshErr)) { reportOutage(refreshErr); return Promise.reject(refreshErr) } // outage, not expiry
          markSessionExpired(
            refreshErr.response?.data?.message || 'Your session has expired. Please log in again.'
          )
          return Promise.reject(refreshErr)
        } finally {
          isRefreshing = false
        }
      }

      // Not refreshable: invalid/missing token, a deactivated user, or refresh
      // already confirmed dead earlier this session.
      markSessionExpired(
        error.response.data?.message || 'Your session has expired. Please log in again.'
      )
    }

    // ── Network failed / server down / timeout (no auth involved) → Network / Server page ──
    // A failed SAVE (POST / PUT / PATCH / DELETE) must not replace the page: that would throw away the form the person
    // just filled in. The caller's own catch shows the error as a message on the form; only reads get the full-page screen.
    const isWrite = !['get', 'head', 'options'].includes(String(error.config?.method ?? 'get').toLowerCase())
    if (isOutage(error) && !original?._skipPreCheck && !isWrite) reportOutage(error)

    // ── 403 → surface an Access Denied screen (not just a toast) ──────────────
    // A request marked `_quiet403` (a dashboard widget the person's role may not include) fails on its own
    // instead of replacing the whole page.
    // "View as" is read-only: a refused write is a short notice, not a full-page Access Denied
    if (error.response?.status === 403 && (error.response.data as any)?.error_code === 'view_as_read_only') {
      toast('Read-only view — switch back to your own account to make changes.', { icon: '👁️', id: 'view-as-ro' })
      return Promise.reject(error)
    }
    if (error.response?.status === 403 && !(error.config as any)?._quiet403) {
      const data = error.response.data as
        | { message?: string; required_permission?: string | string[]; code?: string }
        | undefined
      store.dispatch(
        setForbidden({
          message: data?.message || 'You do not have permission to perform this action.',
          requiredPermission: data?.required_permission,
          method: error.config?.method?.toUpperCase(),
          url: (error.config?.baseURL ?? '') + (error.config?.url ?? ''),
          status: 403,
          code: data?.code,
          requestId:
            (error.response.headers?.['x-request-id'] as string | undefined) ||
            (error.response.headers?.['x-trace-id'] as string | undefined),
          at: new Date().toISOString(),
        }),
      )
    }

    return Promise.reject(error)
  }
)

export default api
