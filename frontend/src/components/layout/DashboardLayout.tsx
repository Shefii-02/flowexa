import StickyNotes from '@/components/sticky/StickyNotes'
import { Outlet, useLocation, useNavigate } from 'react-router-dom'
import PlanLimitModal from '@/components/plan/PlanLimitModal'
import { Toaster } from 'react-hot-toast'
import { ConfirmHost } from '@/lib/confirmDialog'
import { CallOutcomeHost } from '@/lib/callOutcome'
import DayStartHost from '@/components/attendance/DayStartHost'
import AttendanceGateHost from '@/components/attendance/AttendanceGateHost'
import { useEffect, useState } from 'react'
import { useWorkspace } from '@/lib/workspace'
import { moduleForPath, anyModulesForPath } from '@/lib/modules'
import LockedFeature from '@/components/plan/LockedFeature'
import { usePermission, useAppDispatch, useAppSelector, useModule, useAnyModule, isSuperAdminRole } from '@/store'
import { toggleSidebar, clearForbidden, clearSessionExpired, clearConnectionError, logoutThunk, setUser } from '@/store/slices'
import { authApi } from '@/api'
import { Sidebar } from './Sidebar'
import { useCompactLayout } from '@/lib/useCompactLayout'
import { MobileBottomNav, QuickMenuSheet } from './mobile/MobileNav'
import { SessionStatusIndicator } from './SessionStatusIndicator'
import WorkspaceSwitcher from './WorkspaceSwitcher'
import NotificationBell from './NotificationBell'
import GlobalSearch from './GlobalSearch'
import { Link } from 'react-router-dom'
import LeadNotificationPopup from '@/components/leads/LeadNotificationPopup'
import AiHandoffOfferPopup from '@/components/leads/AiHandoffOfferPopup'
import PortalAssistant from '@/components/assistant/PortalAssistant'
import { connectStaffSocket, disconnectStaffSocket } from '@/socket/staffSocket'
import { ErrorBoundary, AccessDeniedScreen, ConnectionErrorScreen } from '@/components/error'
import { Spinner } from '@/components/ui'
import PlanNoticeBanner from '@/components/plan/PlanNoticeBanner'
import PlanExpiredPage from '@/components/plan/PlanExpiredPage'
import { resyncWebPush } from '@/lib/push'
import NotificationPermissionBanner from './NotificationPermissionBanner'

export const DashboardLayout = () => {
  const dispatch    = useAppDispatch()
  const canAddLead  = usePermission('leads.create')
  const location    = useLocation()
  const { active: workspace } = useWorkspace()
  // Phones and tablets get a bottom bar + a quick menu sheet; the side menu becomes a drawer behind "Open the full menu"
  const compact = useCompactLayout()
  const [quickOpen, setQuickOpen] = useState(false)
  const [drawerOpen, setDrawerOpen] = useState(false)
  useEffect(() => { if (!compact) { setQuickOpen(false); setDrawerOpen(false) } }, [compact])
  const navigate    = useNavigate()
  const sidebarOpen = useAppSelector((s) => s.ui.sidebarOpen)
  const user        = useAppSelector((s) => s.auth.user)
  const forbidden   = useAppSelector((s) => s.appError.forbidden)
  const sessionExpired = useAppSelector((s) => s.appError.sessionExpired)
  const connection = useAppSelector((s) => s.appError.connection)
  // Plan/trial over (past the grace days): everything except the purchase pages is replaced by the "plan expired" page.
  const planSub = (user?.company as any)?.subscription
  // The server flag, or the end date passing while the page stays open (re-evaluated on every route change).
  const planEnded = !!planSub?.locked || (!!planSub?.ends_at && new Date(planSub.ends_at).getTime() < Date.now())
  const planLocked = planEnded && !isSuperAdminRole(user?.role?.name) && !['/plan-purchase', '/support'].some((p) => location.pathname.startsWith(p))

  useEffect(() => {
    if (!user?.id) return
    void resyncWebPush()   // silent: only if already allowed. Asking is the banner's job (it needs a click, and remembers "Not now")
    // A tab can stay open for days: re-sync when it comes back into view and hourly, so this browser is always on the list (and never looks idle).
    const onVisible = () => { if (document.visibilityState === 'visible') void resyncWebPush() }
    document.addEventListener('visibilitychange', onVisible)
    const timer = setInterval(() => void resyncWebPush(), 60 * 60 * 1000)
    return () => { document.removeEventListener('visibilitychange', onVisible); clearInterval(timer) }
  }, [user?.id])

  // Permissions, access sections, plan and screens can be changed by an admin while this tab stays open: re-read the signed-in user
  // whenever the tab comes back into view (at most every 30 s), so the change applies without logging out and in again.
  useEffect(() => {
    if (!user?.id) return
    let last = Date.now()
    const refresh = () => {
      if (document.visibilityState !== 'visible' || Date.now() - last < 30_000) return
      last = Date.now()
      authApi.me().then((r) => dispatch(setUser(r.data.user))).catch(() => undefined)
    }
    window.addEventListener('focus', refresh)
    document.addEventListener('visibilitychange', refresh)
    return () => { window.removeEventListener('focus', refresh); document.removeEventListener('visibilitychange', refresh) }
  }, [user?.id, dispatch])

  useEffect(() => {
    if (user?.id && user.company?.id) {
      connectStaffSocket(user.id, user.company.id)
      return () => disconnectStaffSocket(user.id)
    }
  }, [user?.id, user?.company?.id])

  // A 403 shows the Access Denied screen; navigating anywhere clears it.
  useEffect(() => {
    if (forbidden) dispatch(clearForbidden())
    dispatch(clearConnectionError())
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [location.pathname])

  // A 401 the interceptor couldn't recover (refresh failed / not refreshable)
  // sends the user straight to /login instead of stranding them on a page
  // that needs a manual "log out" click first.
  useEffect(() => {
    if (!sessionExpired) return
    dispatch(logoutThunk())
    dispatch(clearSessionExpired())
    navigate('/login', { replace: true, state: { message: sessionExpired.message } })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [sessionExpired])

  return (
    <div className="flex h-screen overflow-hidden bg-gray-50">
      <ConfirmHost />
      <CallOutcomeHost />
      <AttendanceGateHost />
      <DayStartHost />
      <Toaster position="top-right" toastOptions={{
        style: { fontSize: '13px', borderRadius: '10px', padding: '10px 14px', whiteSpace: 'pre-line' },
        success: { iconTheme: { primary: '#1D9E75', secondary: '#fff' } },
      }} />

      {!compact && <Sidebar />}
      {compact && drawerOpen && (
        <div className="fixed inset-0 z-[80]" role="dialog" aria-modal="true" aria-label="Full menu">
          <div className="absolute inset-0 bg-black/40" onClick={() => setDrawerOpen(false)} />
          {/* a tap on any link inside closes the drawer */}
          <div className="absolute inset-y-0 left-0 w-72 max-w-[85%] overflow-y-auto bg-white shadow-2xl" onClick={(e) => { if ((e.target as HTMLElement).closest('a')) setDrawerOpen(false) }}>
            <Sidebar forceOpen />
          </div>
        </div>
      )}

      {/* Main */}
      <div className="flex-1 flex flex-col overflow-hidden">
        {/* Topbar */}
        <header className="bg-white border-b border-gray-200 px-4 py-3 flex items-center gap-3 flex-shrink-0">
          <button
            onClick={() => (compact ? setQuickOpen(true) : dispatch(toggleSidebar()))}
            aria-label={compact ? 'Open the quick menu' : 'Toggle the side menu'}
            className="p-1.5 rounded-lg text-gray-500 hover:bg-gray-100 transition-colors"
          >
            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 6h16M4 12h16M4 18h16" />
            </svg>
          </button>
          <WorkspaceSwitcher />
          <GlobalSearch />
          <div className="flex-1" />
          {canAddLead && <Link to="/crm/leads?mine=1&add=1" className="hidden sm:inline-flex items-center gap-1 rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700">+ Add lead</Link>}
          <NotificationBell />
          <SessionStatusIndicator />
        </header>

        {/* Page content */}
        <main className="flex-1 overflow-y-auto p-3 pb-24 sm:p-5 sm:pb-24 lg:p-6">
          {location.pathname.startsWith('/settings') && new URLSearchParams(location.search).get('tab') === 'push' && <NotificationPermissionBanner />}   {/* asked only on Settings → Push, where notifications are set up */}
          {!planLocked && <PlanNoticeBanner />}
          <ErrorBoundary resetKey={location.pathname}>
            {sessionExpired ? (
              <div className="min-h-[60vh] flex items-center justify-center">
                <Spinner size="lg" />
              </div>
            ) : connection ? (
              <ConnectionErrorScreen />
            ) : forbidden ? (
              <AccessDeniedScreen />
            ) : (
              <ModuleGuard />
            )}
            <PlanLimitModal />
          </ErrorBoundary>
        </main>
      </div>

      {planLocked && <PlanExpiredPage />}

      {compact && !planLocked && (
        <>
          <MobileBottomNav onMenu={() => setQuickOpen((v) => !v)} menuOpen={quickOpen} />
          <QuickMenuSheet open={quickOpen} onClose={() => setQuickOpen(false)} onFullMenu={() => { setQuickOpen(false); setDrawerOpen(true) }} />
        </>
      )}

      {/* Real-time lead notification popups */}
      <LeadNotificationPopup />
      {workspace !== 'hr' && <AiHandoffOfferPopup />}   {/* a WhatsApp chat-handover offer is for the sales / marketing team — not an HR manager */}

      {/* In-app "Ask in portal" helper (text / voice, any language) */}
      <PortalAssistant />

      {/* Personal sticky notes: a draggable circle + coloured notes, on every page */}
      <StickyNotes />
    </div>
  )
}

/** Renders the page, or the "feature not active" screen when the URL belongs to a module this company does not have. */
function ModuleGuard() {
  const { pathname } = useLocation()
  const module = moduleForPath(pathname)
  const single = useModule(module ?? '')
  const anyKeys = anyModulesForPath(pathname)
  const anyAllowed = useAnyModule(anyKeys ?? [])
  const allowed = anyKeys ? anyAllowed : single
  return module && !allowed ? <LockedFeature module={module} /> : <Outlet />
}
