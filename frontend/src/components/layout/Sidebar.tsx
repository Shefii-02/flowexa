// src/components/layout/Sidebar.tsx — the shell: header, wallet badge, footer, and which menus to show for the current workspace.
// The menus themselves live in sidebar/ — one file per section (HrMenu, AccountsMenu, SalesMenu …); which workspace shows which is sidebar/workspaces.ts.
import { useState, useEffect } from 'react'
import { useNavigate, useLocation } from 'react-router-dom'
import { useAppDispatch, useAppSelector, useIsSuperAdmin, usePermission } from '@/store'
import { logoutThunk } from '@/store/slices'
import { cn, fmt } from '@/utils'
import { toast } from 'react-hot-toast'
import { SidebarPrefsContext, useSidebarPrefs } from './sidebarPrefs'
import { useWorkspace, WORKSPACE_LABELS } from '@/lib/workspace'
import { FlatLink, GroupHeader, pathInGroup } from './sidebar/primitives'
import { AccordionCtx, type AccordionId } from './sidebar/accordionContext'
import { WORKSPACE_GROUPS, showGroup, type MenuGroup } from './sidebar/workspaces'
import ChannelsMenu from './sidebar/ChannelsMenu'
import { MarketingNav } from './sidebar/MarketingNav'
import { HrNav } from './sidebar/HrNav'
import { AdminNav } from './sidebar/AdminNav'
import { AccountsNav } from './sidebar/AccountsNav'
import { AttendanceLeaveLinks } from './sidebar/CommonTabs'
import SalesMenu from './sidebar/SalesMenu'
import AccountsMenu from './sidebar/AccountsMenu'
import HrMenu from './sidebar/HrMenu'
import WorkspaceMenu from './sidebar/WorkspaceMenu'
import StaffMenu from './sidebar/StaffMenu'
import SystemMenu from './sidebar/SystemMenu'
import SuperAdminMenu from './sidebar/SuperAdminMenu'
import { SalesNav } from './sidebar/SalesShortMenu'

// ── Main Sidebar ──────────────────────────────────────────────────────────────
const SidebarInner = ({ forceOpen = false }: { forceOpen?: boolean }) => {
  const dispatch = useAppDispatch()
  const navigate = useNavigate()
  const location = useLocation()
  const user = useAppSelector(s => s.auth.user)
  const sidebarOpen = useAppSelector(s => s.ui.sidebarOpen)
  const isSuperAdmin = useIsSuperAdmin()

  // ── Permission hooks (all at top level) ──────────────────────────────────────
  const canVerifyLeads = usePermission('leads.verify')
  const canManageLeads = usePermission('leads.manage')
  const canMonitorSales = usePermission('hr.sales_activity.view')
  const canViewDash = usePermission('dashboard.view')
  const canAccManage = usePermission('accounts.manage')
  const canHrManage = usePermission('hr.manage')
  const canAccPayroll = usePermission('accounts.payroll')
  const canViewAccounts = usePermission('accounts.read') || canAccManage

  const canViewWaChat = usePermission('wa_chat.sessions.view')
  const canViewChats = usePermission('wa_chat.chats.view')
  const canViewMsgSend = usePermission('wa_chat.message_sender.view')
  const canViewWebhooks = usePermission('wa_chat.webhooks.view')
  const canViewTpls = usePermission('wa_chat.templates.view')
  const canViewApiKeys = usePermission('wa_chat.api_keys.view')
  const canViewWaCloud = usePermission('wa_cloud.view')
  const canViewWaAgent = usePermission('wa_agent.ai.view')
  const canViewAuto = usePermission('wa_agent.automations.view')
  const canViewKb = usePermission('wa_agent.knowledge.view')
  const canViewPipes = usePermission('wa_agent.pipelines.view')
  const canViewAgLeads = usePermission('wa_agent.leads.view')
  const canViewMetaAds = usePermission('meta_ads.view')
  const canViewContacts = usePermission('contacts.view')
  const canViewLabels = usePermission('labels.view')
  const canViewBList = usePermission('blacklist.view')
  const canViewSupport = usePermission('support_tickets.view')
  const canViewLeads = usePermission('leads.view')
  const canViewStaff = usePermission('staff.view')
  const canManageStaff = usePermission('staff.manage')
  const canViewRoles = usePermission('roles.view')
  const canViewReports = usePermission('reports.view')
  const canViewInbox = usePermission('inbox.view')
  const canViewMsgLogs = usePermission('message_logs.view')
  const canViewCamps = usePermission('campaigns.view')
  const canViewSurveys = usePermission('surveys.view')
  const canViewOtp = usePermission('otp.view')
  const canViewSettings = usePermission('settings.view')
  const canViewBill = usePermission('wallet.view')

  // ── Wallet / config ───────────────────────────────────────────────────────────
  const walletBal = user?.company?.wallet?.balance ?? 0
  const isLow = user?.company?.wallet?.is_low ?? false
  const waConfig = user?.company?.wa_config ?? 'wallet'
  const walletInUse = waConfig === 'wallet' || (user?.company?.wa_chat_billing ?? 'wallet') === 'wallet'   // WA Cloud on the wallet, or WA Chat charged per message

  // ── Accordion state ───────────────────────────────────────────────────────────
  // Only ONE top-level accordion open at a time

  // Which top-level group owns this page. Whole path segments only: '/flow' is the legacy WA Cloud flow pages, NOT '/flow-builders' (a plain
  // startsWith opened — and highlighted — WA Cloud on the Flow Builders page).
  const detectOpen = (path: string): AccordionId => {
    const on = (...bases: string[]) => bases.some((b) => pathInGroup(path, b))
    if (on('/wa-chat')) return 'wa-chat'
    if (on('/wa-cloud', '/phone-numbers', '/flow')) return 'wa-cloud'
    if (on('/ai-agent')) return 'wa-agent'
    if (on('/meta-ads')) return 'meta-ads'
    if (on('/instagram')) return 'instagram'
    if (on('/messenger')) return 'messenger'
    if (on('/settings/integrations', '/settings/ai-connections')) return 'integrations'
    return null
  }

  const [openAccordion, setOpenAccordion] = useState<AccordionId>(() => {
    // the page's own group wins; otherwise the group that was open last time (kept in this browser)
    try { return detectOpen(location.pathname) ?? (localStorage.getItem('sidebar_open_group') as AccordionId) ?? null } catch { return detectOpen(location.pathname) }
  })
  useEffect(() => { try { openAccordion ? localStorage.setItem('sidebar_open_group', openAccordion) : localStorage.removeItem('sidebar_open_group') } catch { /* private mode */ } }, [openAccordion])

  useEffect(() => {
    const detected = detectOpen(location.pathname)
    if (detected) setOpenAccordion(detected)
  }, [location.pathname])

  const toggle = (id: AccordionId) => {
    setOpenAccordion(prev => prev === id ? null : id)
  }

  // ── Auth ──────────────────────────────────────────────────────────────────────
  const handleLogout = async () => {
    await dispatch(logoutThunk())
    navigate('/login')
  }

  const isImpersonating = !!localStorage.getItem('wa_original_token')

  const handleExitImpersonation = () => {
    const originalToken = localStorage.getItem('wa_original_token')
    if (!originalToken) return
    localStorage.setItem('wa_token', originalToken)
    localStorage.removeItem('wa_original_token')
    let back = '/superadmin/companies'
    try { back = JSON.parse(localStorage.getItem('wa_impersonation') ?? '{}').back ?? back } catch { /* keep default */ }
    localStorage.removeItem('wa_impersonation')
    toast.success('Back to your own account.')
    setTimeout(() => { window.location.href = back }, 800)
  }

  // The sidebar follows the workspace picked in the topbar (same sections as the app). Sales gets the short lead-first menu;
  // the rest show only the groups their team works in. Company Admin sees everything.
  const { active: workspace } = useWorkspace()
  const isSalesStaff = workspace === 'sales' || workspace === 'marketing' || workspace === 'hr' || workspace === 'administrators' || workspace === 'accounts'   // a company admin with no team views to switch to keeps the full tree   // both teams get a short, task-first menu with a "Show full menu" switch
  const [fullMenu, setFullMenu] = useState(() => { try { return localStorage.getItem('sidebar_full_menu') === '1' } catch { return false } })
  const canSwitchMenu = isSalesStaff && workspace !== 'sales'   // the Sales workspace always keeps its own (sales team) menu: no "Show full menu"
  const salesMenu = !isSuperAdmin && isSalesStaff && (!canSwitchMenu || !fullMenu)
  const flipMenu = () => setFullMenu(v => { const n = !v; try { localStorage.setItem('sidebar_full_menu', n ? '1' : '0') } catch { /* private mode */ } return n })
  const show = (g: MenuGroup) => showGroup(workspace, g)   // which groups this workspace shows: sidebar/workspaces.ts

  if (!sidebarOpen && !forceOpen) return null   // forceOpen: the phone / tablet drawer always shows it

  return (
    <AccordionCtx.Provider value={{ openAccordion, toggle }}>
    <aside className="w-64 flex-shrink-0 bg-white border-r border-gray-200 flex flex-col h-screen sticky top-0">
      {/* Header */}
      <div className="px-4 py-4 border-b border-gray-100 flex-shrink-0">
        <div className="flex items-center gap-2.5">
          <img src="/teamzo-icon.png" alt="Teamzo" className="w-7 h-7 rounded-lg" />
          <div className="min-w-0">
            <p className="text-sm font-semibold text-gray-900 truncate">
              {user?.company?.name ?? 'Teamzo'}
            </p>
            <p className="text-xs text-gray-400 truncate">{user?.role?.label}{workspace && workspace !== 'company_admin' && WORKSPACE_LABELS[workspace] && !(user?.role?.label ?? '').toLowerCase().includes(workspace) ? ` · ${WORKSPACE_LABELS[workspace]} view` : ''}</p>
          </div>
        </div>
      </div>

      {/* Wallet badge */}
      {!isSuperAdmin && walletInUse && canViewBill && workspace !== 'hr' && workspace !== 'accounts' && (   // the messaging wallet is not an HR or accounts person's concern
        <div
          onClick={() => navigate('/plan-purchase?section=wallet')}
          className={cn(
            'mx-3 mt-3 px-3 py-2 rounded-lg flex items-center justify-between cursor-pointer transition-colors flex-shrink-0',
            isLow ? 'bg-red-50 border border-red-200' : 'bg-brand-50 border border-brand-200'
          )}
        >
          <span className={cn('text-xs font-medium', isLow ? 'text-red-700' : 'text-brand-700')}>
            {isLow ? '⚠️ Low balance' : '💬 Messages'}
          </span>
          <span className={cn('text-xs font-semibold', isLow ? 'text-red-600' : 'text-brand-600')}>
            {fmt.number(walletBal)}
          </span>
        </div>
      )}

      {/* Nav */}
      <nav className="flex-1 overflow-y-auto px-3 py-3 space-y-0.5">

        {/* ── Impersonation banner ── */}
        {isImpersonating && (
          <div className="mx-0 mb-2 px-3 py-2 bg-purple-50 border border-purple-200 rounded-lg">
            <p className="text-xs text-purple-700 font-medium">{(() => { try { return JSON.parse(localStorage.getItem('wa_impersonation') ?? '{}').label ? `Signed in as ${JSON.parse(localStorage.getItem('wa_impersonation')!).label}` : 'Impersonating company' } catch { return 'Impersonating company' } })()}</p>
            <button onClick={handleExitImpersonation} className="text-xs text-purple-600 hover:underline mt-0.5">
              ← Switch back
            </button>
          </div>
        )}

        {!isSuperAdmin && salesMenu && (workspace === 'marketing' ? <MarketingNav /> : workspace === 'hr' ? <HrNav /> : workspace === 'administrators' ? <AdminNav /> : workspace === 'accounts' ? <AccountsNav /> : <SalesNav />)}

        {!isSuperAdmin && !salesMenu && (
          <>
            <FlatLink to="/dashboard" icon="📊" label="Dashboard" end section="dashboard" />
            {show('channels') && <ChannelsMenu />}
            {show('sales') && <SalesMenu />}
            {(show('accounts') || show('hr')) && <GroupHeader label="Business" modules={['finance', 'hr']} />}
            {show('accounts') && <AccountsMenu />}
            {show('hr') && <HrMenu />}
            {show('workspace') && <WorkspaceMenu />}
            {!show('hr') && <AttendanceLeaveLinks prefix="all" />}   {/* every staff member gets their own attendance & leave, even in Accounts / Administrators views */}
            {show('staff') && <StaffMenu />}
            {show('system') && <SystemMenu />}
          </>
        )}

        {isSuperAdmin && <SuperAdminMenu />}
      </nav>

      {!isSuperAdmin && canSwitchMenu && (
        <button onClick={flipMenu} className="mx-3 mb-1 text-xs text-gray-400 hover:text-brand-600 text-left px-2 py-1">
          {salesMenu ? 'Show full menu' : `← Back to ${workspace === 'marketing' ? 'marketing' : workspace === 'hr' ? 'HR' : workspace === 'administrators' ? 'admin' : workspace === 'accounts' ? 'accounts' : 'sales'} menu`}
        </button>
      )}

      {/* Footer */}
      <div className="px-3 py-3 border-t border-gray-100 flex-shrink-0">
        <div className="flex items-center gap-2 px-2 py-2">
          <div className="w-7 h-7 rounded-full bg-gray-200 flex items-center justify-center text-xs font-medium text-gray-600 flex-shrink-0">
            {user?.name?.charAt(0).toUpperCase()}
          </div>
          <div className="flex-1 min-w-0">
            <p className="text-xs font-medium text-gray-900 truncate">{user?.name}</p>
            <p className="text-xs text-gray-400 truncate">{user?.email}</p>
          </div>
          <button
            onClick={handleLogout}
            className="text-gray-400 hover:text-red-500 transition-colors"
            title="Logout"
          >
            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2}
                d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
            </svg>
          </button>
        </div>
      </div>
    </aside>
    </AccordionCtx.Provider>
  )
}

export const Sidebar = ({ forceOpen = false }: { forceOpen?: boolean }) => {
  const prefs = useSidebarPrefs()
  return (
    <SidebarPrefsContext.Provider value={prefs}>
      <SidebarInner forceOpen={forceOpen} />
    </SidebarPrefsContext.Provider>
  )
}
