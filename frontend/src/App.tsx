// src/App.tsx
import PwaPrompts from '@/components/shared/PwaPrompts'
import { BrowserRouter, Routes, Route, Navigate, useParams, useLocation } from 'react-router-dom'
import { Provider } from 'react-redux'
import { store } from '@/store'
import { ProtectedRoute } from '@/components/shared/ProtectedRoute'
import { DashboardLayout } from '@/components/layout/DashboardLayout'
import { ErrorBoundary } from '@/components/error'
import { useIsSuperAdmin, useAppSelector, usePermissionAny } from '@/store'
import { PAGE_PERMS } from '@/lib/pagePermissions'
import { Spinner } from '@/components/ui'

// Auth pages
import HomePage from '@/pages/home/HomePage'
import LoginPage from '@/pages/auth/LoginPage'
import ConnectAuthorizePage from '@/pages/connect/ConnectAuthorizePage'
import RegisterPage from '@/pages/auth/RegisterPage'
import SignupPage from '@/pages/auth/SignupPage'
import ForgotPassword from '@/pages/auth/ForgotPassword'
import ResetPassword from '@/pages/settings/ResetPassword'

// Main pages
import DashboardPage from '@/pages/dashboard/DashboardPage'
import StaffPage from '@/pages/staff/StaffPage'
import StaffDetailPage from '@/pages/staff/StaffDetailPage'
import PrivacyPolicyPage from '@/pages/legal/PrivacyPolicyPage'
import RolesPage from '@/pages/staff/RolesPage'
import StaffAccessPage from '@/pages/staff/StaffAccessPage'
import ContactsPage from '@/pages/contacts/ContactsPage'
// import FlowPage from '@/pages/flow/FlowPage'
import CampaignsPage from '@/pages/meta-ads/campaigns/CampaignsPage'
import LeadsPage from '@/pages/leads/LeadsPage'
import StaffLeadsPage from '@/pages/leads/StaffLeadsPage'
import LeadsByStaffPage from '@/pages/leads/LeadsByStaffPage'
import InstallmentsPage from '@/pages/leads/InstallmentsPage'
import LeadVerificationPage from '@/pages/leads/LeadVerificationPage'
import WidgetLeadsPage from '@/pages/wa-agent/widget/WidgetLeadsPage'
import WidgetAnalyticsPage from '@/pages/wa-agent/widget/WidgetAnalyticsPage'
import ChannelLeadsPage from '@/pages/instagram/ChannelLeadsPage'
import HeldLeadsPage from '@/pages/leads/HeldLeadsPage'
import MyHeldLeadsPage from '@/pages/leads/MyHeldLeadsPage'
import DeletedLeadsPage from '@/pages/leads/DeletedLeadsPage'
import LeadReportsPage from '@/pages/leads/LeadReportsPage'
import LeadSourcesPage from '@/pages/leads/LeadSourcesPage'
import LeadLogsPage from '@/pages/leads/LeadLogsPage'
import LeadDetailPage from '@/pages/leads/LeadDetailPage'
import DealsPage from '@/pages/crm/DealsPage'
import CrmTasksPage from '@/pages/crm/TasksPage'
import CalendarPage from '@/pages/crm/CalendarPage'
import RoutineTasksPage from '@/pages/crm/RoutineTasksPage'
import SegmentsPage from '@/pages/crm/SegmentsPage'
import AttendancePage from '@/pages/hr/AttendancePage'
import HrAttendanceAdminPage from '@/pages/hr/HrAttendanceAdminPage'
import HrAttendanceApprovalsPage from '@/pages/hr/HrAttendanceApprovalsPage'
import ExpenseClaimsPage from '@/pages/hr/ExpenseClaimsPage'
import MyDayPage from '@/pages/crm/MyDayPage'
import NotificationsPage from '@/pages/notifications/NotificationsPage'
import InboxHubPage from '@/pages/inbox/InboxHubPage'
import MyEarningsPage from '@/pages/hr/MyEarningsPage'
import DayReportPage from '@/pages/hr/DayReportPage'
import FieldVisitsPage from '@/pages/hr/FieldVisitsPage'
import TeamDayOverviewPage from '@/pages/crm/TeamDayOverviewPage'
import LeadSalesReportPage from '@/pages/accounts/leadsales/LeadSalesReportPage'
import AdmissionConfirmationsPage from '@/pages/accounts/leadsales/AdmissionConfirmationsPage'
import HrDayReportsPage from '@/pages/hr/HrDayReportsPage'
import DayReportsTeamPage from '@/pages/hr/DayReportsTeamPage'
import HrAttendanceRegisterPage from '@/pages/hr/HrAttendanceRegisterPage'
import HrPayrollPage from '@/pages/hr/HrPayrollPage'
import HrSalesActivityPage from '@/pages/hr/HrSalesActivityPage'
import HrWfhRequestsPage from '@/pages/hr/HrWfhRequestsPage'
import SalesTrackerPage from '@/pages/sales-tracker/SalesTrackerPage'
import TransferredLeadsPerformancePage from '@/pages/sales-tracker/TransferredLeadsPerformancePage'
import SalesTrackerSettingsPage from '@/pages/sales-tracker/TemplateSettingsPage'
import MyTargetPage from '@/pages/hr/MyTargetPage'
import MyPayrollPage from '@/pages/hr/MyPayrollPage'
import HrSalesIncentivesPage from '@/pages/hr/HrSalesIncentivesPage'
import HrLeaveRequestsPage from '@/pages/hr/HrLeaveRequestsPage'
import HrLeaveBalancesPage from '@/pages/hr/HrLeaveBalancesPage'
import HrLoansPage from '@/pages/hr/HrLoansPage'
import HrGoalsPage from '@/pages/hr/HrGoalsPage'
import HrChecklistsPage from '@/pages/hr/HrChecklistsPage'
import HrHolidaysPage from '@/pages/hr/HrHolidaysPage'
import HrStatutoryPage from '@/pages/hr/HrStatutoryPage'
import HrReportsPage from '@/pages/hr/HrReportsPage'
import HrTodayPage from '@/pages/hr/HrTodayPage'
import AuditLogPage from '@/pages/admin/AuditLogPage'
import IntegrationsOverviewPage from '@/pages/settings/IntegrationsOverviewPage'
import AiConnectionsPage from '@/pages/settings/AiConnectionsPage'
import OpeningBalancesPage from '@/pages/accounts/setup/OpeningBalancesPage'
import ReturnsCalendarPage from '@/pages/accounts/extras/ReturnsCalendarPage'
import { CustomersPage, SuppliersPage } from '@/pages/accounts/extras/PartiesPage'
import ChequesPage from '@/pages/accounts/extras/ChequesPage'
import ApprovalsPage from '@/pages/accounts/extras/ApprovalsPage'
import RecurringPage from '@/pages/accounts/extras/RecurringPage'
import RemindersPage from '@/pages/accounts/extras/RemindersPage'
import PurchaseOrdersPage from '@/pages/accounts/extras/PurchaseOrdersPage'
import ExportPage from '@/pages/accounts/extras/ExportPage'
import { BillsPage, DebitNotesPage, ExpensesPage } from '@/pages/accounts/extras/TypedVouchers'
import LoginActivityPage from '@/pages/admin/LoginActivityPage'
import SecurityPolicyPage from '@/pages/admin/SecurityPolicyPage'
import OrgUnitsPage from '@/pages/admin/OrgUnitsPage'
import DataExportPage from '@/pages/admin/DataExportPage'
import EmployeeProfilePage from '@/pages/hr/EmployeeProfilePage'
import LeaveCalendarPage from '@/pages/hr/LeaveCalendarPage'
import HrBreakTypesPage from '@/pages/hr/HrBreakTypesPage'
import HrLeaveTypesPage from '@/pages/hr/HrLeaveTypesPage'
import HrStaffSetupPage from '@/pages/hr/HrStaffSetupPage'
import HrOfficeDetailsPage from '@/pages/hr/HrOfficeDetailsPage'
import HrStaffAvailabilityPage from '@/pages/hr/HrStaffAvailabilityPage'
import AssignmentRulesPage from '@/pages/leads/AssignmentRulesPage'
import LeadNotificationPopup from '@/components/leads/LeadNotificationPopup'
import AiHandoffOfferPopup from '@/components/leads/AiHandoffOfferPopup'
import AnalyticsPage from '@/pages/analytics/AnalyticsPage'
import SettingsPage from '@/pages/settings/SettingsPage'
import GoogleSheetsPage from '@/pages/settings/integrations/GoogleSheetsPage'
import DrivePage from '@/pages/settings/integrations/DrivePage'
import CalendarIntegrationPage from '@/pages/settings/integrations/CalendarIntegrationPage'
import EmailIntegrationPage from '@/pages/settings/integrations/EmailPage'
import OtpPage from '@/pages/otp/OtpPage'
import MessageLogsPage from '@/pages/message-logs/MessageLogsPage'

// SuperAdmin pages
import SuperAdminCompanies from '@/pages/superadmin/SuperAdminCompanies'
import SuperAdminPlans from '@/pages/superadmin/SuperAdminPlans'
import SuperAdminCoupons from '@/pages/superadmin/SuperAdminCoupons'
import SuperAdminRevenue from '@/pages/superadmin/SuperAdminRevenue'
import SuperAdminAddons from '@/pages/superadmin/SuperAdminAddons'
import SuperAdminExpiries from '@/pages/superadmin/SuperAdminExpiries'
import SuperAdminBilling from '@/pages/superadmin/SuperAdminBilling'
import SuperAdminStats from '@/pages/superadmin/SuperAdminStats'
import SuperAdminStaffPage from '@/pages/superadmin/SuperAdminStaffPage'
import PermissionsEditorPage from '@/pages/superadmin/PermissionsEditorPage'
import MobileModulesPage from '@/pages/superadmin/MobileModulesPage'
import CompanyPermissionsPage from '@/pages/superadmin/CompanyPermissionsPage'
import TopupPackagesPage from '@/pages/superadmin/TopupPackagesPage'
import PrebuiltTemplatesPage from '@/pages/superadmin/PrebuiltTemplatesPage'
import CompanyDetailPage from '@/pages/superadmin/CompanyDetailPage'
import ApiLogsPage from '@/pages/superadmin/ApiLogsPage'
import ErrorLogsPage from '@/pages/superadmin/ErrorLogsPage'
import SystemLogPage from '@/pages/superadmin/SystemLogPage'
import AiTestPage from '@/pages/superadmin/AiTestPage'
import DemoRequestsPage from '@/pages/superadmin/DemoRequestsPage'
import ServiceRequestsPage from '@/pages/superadmin/ServiceRequestsPage'
import ServicesPricingPage from '@/pages/services/ServicesPricingPage'
import ReviewsPage from '@/pages/reviews/ReviewsPage'
import WorkspacesPage from '@/pages/superadmin/WorkspacesPage'
import CompanyAppLayoutPage from '@/pages/superadmin/CompanyAppLayoutPage'
import ReviewFormSettingsPage from '@/pages/reviews/ReviewFormSettingsPage'
import PublicReviewPage from '@/pages/reviews/PublicReviewPage'
import SupportDeskPage from '@/pages/superadmin/SupportDeskPage'
import SenderLimitsPage from '@/pages/superadmin/SenderLimitsPage'
import SupportTicketsPage from '@/pages/support/SupportTicketsPage'
import FailedJobsPage from '@/pages/superadmin/FailedJobsPage'
import SuperAdminUsage from '@/pages/superadmin/SuperAdminUsage'
import CronJobsPage from '@/pages/superadmin/CronJobsPage'
import IndustryTemplatesPage from '@/pages/superadmin/IndustryTemplatesPage'
import AgentPlaybookTemplatesPage from '@/pages/superadmin/AgentPlaybookTemplatesPage'
import PricingCalculatorPage from '@/pages/superadmin/PricingCalculatorPage'
import PricingDeckPage from '@/pages/superadmin/PricingDeckPage'
import PricingEditorPage from '@/pages/superadmin/PricingEditorPage'
import PresentationsPage from '@/pages/superadmin/PresentationsPage'

// Meta Ads pages
import AdAccountPage from '@/pages/meta-ads/ad-account/AdAccountPage'
import MetaCampaignsPage from '@/pages/meta-ads/campaigns/MetaCampaignsPage'
import AdSetPage from '@/pages/meta-ads/ad-sets/AdSetPage'
import AudienceSetsPage from '@/pages/meta-ads/audiences/AudienceSetsPage'
import LeadAdsPage from '@/pages/meta-ads/leads/LeadAdsPage'
import CreativeStudioPage from '@/pages/meta-ads/creatives/CreativeStudioPage'
import InstagramAccountsPage from '@/pages/instagram/InstagramAccountsPage'
import InstagramAutomationsPage from '@/pages/instagram/InstagramAutomationsPage'
import AskPortalPage from '@/pages/tools/AskPortalPage'
import StickyNotesPage from '@/pages/tools/StickyNotesPage'
import TodoPage from '@/pages/tools/TodoPage'
import TeamChatPage from '@/pages/team-chat/TeamChatPage'
import MessengerPagesPage from '@/pages/messenger/MessengerPagesPage'
import LeadStagesPage from '@/pages/leads/LeadStagesPage'
import GoPage from '@/pages/GoPage'
import LeadApiIntegrationPage from '@/pages/leads/LeadApiIntegrationPage'
import LeadPrioritiesPage from '@/pages/leads/LeadPrioritiesPage'
import FollowUpCoverPage from '@/pages/leads/FollowUpCoverPage'
import TemporaryAssignmentsPage from '@/pages/leads/TemporaryAssignmentsPage'
import LeadSettingsPage from '@/pages/leads/LeadSettingsPage'
import LeadRulesPage from '@/pages/leads/LeadRulesPage'
import LeadWaReplyPage from '@/pages/leads/LeadWaReplyPage'
import LeadIgnoredNumbersPage from '@/pages/leads/LeadIgnoredNumbersPage'
import LeadReviewShell from '@/pages/leads/components/LeadReviewShell'
import LeadSettingsShell from '@/pages/leads/components/LeadSettingsShell'
import SwitchRequestsPage from '@/pages/leads/SwitchRequestsPage'
import TransferHistoryPage from '@/pages/leads/TransferHistoryPage'
import TransferredConvertedPage from '@/pages/leads/TransferredConvertedPage'
import SwitchLeadsPage from '@/pages/leads/SwitchLeadsPage'
import HandOverLeadsPage from '@/pages/leads/HandOverLeadsPage'
import TransferLeadsPage from '@/pages/leads/TransferLeadsPage'
import StaffWorkPage from '@/pages/leads/StaffWorkPage'
import InstallmentRulesPage from '@/pages/hr/InstallmentRulesPage'
import { TasksDashboardPage, MetaAdsDashboardPage, InstagramDashboardPage, MessengerDashboardPage, AiAgentDashboardPage, CrmDashboardPage, LeadsDashboardPage, HrDashboardPage } from '@/pages/section-dashboards'
import InstagramAutoDmPage from '@/pages/instagram/InstagramAutoDmPage'
import InstagramReviewDemoPage from '@/pages/instagram/InstagramReviewDemoPage'
import InstagramDeletionStatusPage from '@/pages/instagram/InstagramDeletionStatusPage'
import InstagramFlowsPage from '@/pages/instagram/InstagramFlowsPage'
import InstagramFlowBuilderPage from '@/pages/instagram/InstagramFlowBuilderPage'
import InstagramInboxPage from '@/pages/instagram/InstagramInboxPage'
import InstagramCommentsPage from '@/pages/instagram/InstagramCommentsPage'
import InstagramInsightsPage from '@/pages/instagram/InstagramInsightsPage'
import MediaLibraryPage from '@/pages/meta-ads/media-library/MediaLibraryPage'
import AdsInsightsDashboard from '@/pages/meta-ads/insights/AdsInsightsDashboard'
import ReportsPage from '@/pages/reports/ReportsPage'

// V2 pages
import PhoneNumbersPage from '@/pages/phone-numbers/PhoneNumbersPage'
import ButtonNumberPage from '@/pages/baileys-buttons/ButtonNumberPage'
import BbFlowsPage from '@/pages/baileys-buttons/FlowsPage'
import BbFlowCanvasPage from '@/pages/baileys-buttons/FlowCanvasPage'
import BbSurveysPage from '@/pages/baileys-buttons/SurveysPage'
import BbActivityLogPage from '@/pages/baileys-buttons/ActivityLogPage'
import BbWebhookLogPage from '@/pages/baileys-buttons/WebhookLogPage'
import BbChatsPage from '@/pages/baileys-buttons/ChatsPage'
import TemplatesPage from '@/pages/template/TemplatesPage'
import PlanPurchasePage from '@/pages/plan-purchase/PlanPurchasePage'
import BlacklistPage from '@/pages/blacklist/BlacklistPage'
import ShortLinksPage from '@/pages/short-links/ShortLinksPage'
import {
  AccountsLayout, AccountsDashboardPage, QuotationsPage, InvoicesPage, CustomerCreditPage, VouchersPage,
  ReceivablePage, ReceivableAgeingPage, PayablePage, PayableAgeingPage, CustomerAdvancesPage, SupplierAdvancesPage, PaymentReportPage,
  ChartOfAccountsPage, ItemsPage, FixedAssetsPage, AdjustingEntriesPage, PettyCashPage, MonthlyPayrollPage, EmployeesPage,
  AccountsReportsPage, GstPage, YearEndPage, AccountSettingsPage, BankImportPage, BudgetsPage,
} from '@/pages/accounts'
import LabelsPage from './pages/contacts/LabelsPage'
import FlowBuildersPage from './pages/flow/FlowBuildersPage'
import FlowNodesPage from '@/pages/flow/FlowNodesPage'
import FlowCanvasPage from '@/pages/flow/FlowCanvasPage'
import InboxPage from './pages/inbox/InboxPage'
import SurveyFormsPage from './pages/survey/SurveyFormsPage'
import TemplateDetailPage from './pages/template/TemplateDetailPage'

// WA Chat (embedded from the WAHA dashboard project)
import WaChatShell, { RequireWaAdmin } from '@/pages/wa-chat/WaChatShell'
import { Sessions as WaChatSessions } from '@/pages/wa-chat/pages/Sessions'
import { Chats as WaChatChats } from '@/pages/wa-chat/pages/Chats'
import { Webhooks as WaChatWebhooks } from '@/pages/wa-chat/pages/Webhooks'
import { WebhookLogs as WaChatWebhookLogs } from '@/pages/wa-chat/pages/WebhookLogs'
import { Logs as WaChatLogs } from '@/pages/wa-chat/pages/Logs'
import { ApiKeys as WaChatApiKeys } from '@/pages/wa-chat/pages/ApiKeys'
import WaChatDashboard from '@/pages/wa-chat/pages/Dashboard'
import WaChatAnalytics from '@/pages/wa-chat/pages/Analytics'
import WaChatPlugins from '@/pages/wa-chat/pages/Plugins'
import MessageSender from '@/pages/wa-chat/pages/message-sender'
import WaChatTemplatesPage from '@/pages/wa-chat/pages/WaChatTemplates'
import WaOtpServicePage from '@/pages/wa-chat/pages/WaOtpService'
import WaDataExportPage from '@/pages/wa-chat/pages/WaDataExport'
import WaChatSettings from '@/pages/wa-chat/pages/WaChatSettings'
import SharedMediaLibraryPage from '@/pages/media-library/MediaLibraryPage'
import WaAutomationPage from '@/pages/wa-chat/pages/WaAutomation'
import WaGroupsPage from '@/pages/wa-chat/pages/WaGroups'

// Settings pages

// AI Agent module
import WaAgentShell from '@/pages/wa-agent/WaAgentShell'
import WaAgentAutomations from '@/pages/wa-agent/automations'
import WaAgentKnowledgeBase from '@/pages/wa-agent/knowledge-base'
import WaAgentPipelines from '@/pages/wa-agent/pipelines'
import WaAgentAiAgent from '@/pages/wa-agent/ai-agent'
import CatalogPage from '@/pages/wa-agent/catalog/CatalogPage'
import WidgetPage from '@/pages/wa-agent/widget/WidgetPage'
import WidgetChatsPage from '@/pages/wa-agent/widget/chats/WidgetChatsPage'
import SetupGuidePage from '@/pages/setup-guide/SetupGuidePage'
import WaAgentLogs from '@/pages/wa-agent/logs'
import LeadIntelligencePage from '@/pages/wa-agent/lead-intelligence'
import WaAgentSettingsPage from '@/pages/wa-agent/settings/AiSettingsHub'
import WaAgentPlaybookPage from '@/pages/wa-agent/playbook'

// WA Cloud pages
import WaCloudDashboardPage from '@/pages/wa-cloud/WaCloudDashboardPage'
import WaCloudTemplatesPage from '@/pages/wa-cloud/WaCloudTemplatesPage'
import WaCloudOtpPage from '@/pages/wa-cloud/WaCloudOtpPage'
import WaCloudInboxAnalytics from '@/pages/wa-cloud/WaCloudInboxAnalytics'
import WaCloudAuditLogPage from '@/pages/wa-cloud/WaCloudAuditLogPage'
import WaCloudSettingsPage from '@/pages/wa-cloud/settings/WaCloudSettingsPage'
import WaCloudAutomationsPage from '@/pages/wa-cloud/WaCloudAutomationsPage'
import WaChatAutomationsPage from '@/pages/wa-chat/pages/WaChatAutomationsPage'

// Lead Categories
import LeadCategoriesPage from '@/pages/leads/LeadCategoriesPage'
import { pid } from '@/lib/publicId'



export const DashboardRouter = () => {
  const isSuperAdmin = useIsSuperAdmin()
  return isSuperAdmin ? <SuperAdminStats /> : <DashboardPage />
}

// Guards superadmin-only pages: renders the children for superadmins,
// redirects everyone else straight to /dashboard.
const SuperAdminRoute = ({ children }: { children: React.ReactNode }) => {
  const isSuperAdmin = useIsSuperAdmin()
  const user = useAppSelector((s) => s.auth.user)
  // user not loaded yet (page opened by URL / refreshed) — wait, do not bounce to /dashboard
  if (!user) return <div className="flex justify-center py-12"><Spinner size="lg" /></div>
  if (!isSuperAdmin) {
    return <Navigate to="/dashboard" replace />
  }
  return <>{children}</>
}

// Guards a page by the same permission its menu link needs (lib/pagePermissions), so a role that cannot see the link cannot open the page by
// typing its address either. The owner always passes. Used on pages whose own screens do not check.
const PermissionRoute = ({ path, children }: { path: string; children: React.ReactNode }) => {
  const user = useAppSelector((s) => s.auth.user)
  const allowed = usePermissionAny(PAGE_PERMS[path])
  if (!user) return <div className="flex justify-center py-12"><Spinner size="lg" /></div>
  if (!allowed && user.role?.name !== 'owner') return <Navigate to="/dashboard" replace />
  return <>{children}</>
}

// Resolves the default/catch-all landing route based on role,
// instead of hardcoding /superadmin for everyone.
const RoleBasedRedirect = () => {
  const isSuperAdmin = useIsSuperAdmin()
  return <Navigate to={isSuperAdmin ? '/superadmin' : '/dashboard'} replace />
}

// /templates/:id → /wa-cloud/templates/:id (the detail page moved under the WA Cloud section)
/** /wa-agent/knowledge-base → /ai-agent/knowledge-base (the module was renamed AI Agent), keeping the query string. */
function LegacyAgentRedirect() {
  const { pathname, search, hash } = useLocation()
  return <Navigate to={pathname.replace(/^\/wa-agent/, '/ai-agent') + search + hash} replace />
}

function LegacyBuilderRedirect({ canvas = false }: { canvas?: boolean }) {
  const { builderId } = useParams()   // the old address carries whatever id form it had (plain number or code) — both open
  return <Navigate to={`/flow-builders/${builderId}${canvas ? '/canvas' : ''}`} replace />
}

/** Old ?builder=7 links open the same builder at /flow-builders/7 (no id: back to the list). */
function LegacyFlowRedirect() {
  const { search } = useLocation()
  const id = Number(new URLSearchParams(search).get('builder'))
  return <Navigate to={id ? `/flow-builders/${pid(id)}` : '/flow-builders'} replace />
}

function LegacyTemplateRedirect() {
  const { id } = useParams()
  return <Navigate to={`/wa-cloud/templates/${pid(id)}`} replace />
}

// /contacts, /labels, /blacklist and /leads/* moved under /crm — send old bookmarks and links there. (Short links live at /short-links.)
function LegacyCrmRedirect() {
  const { pathname, search, hash } = useLocation()
  return <Navigate to={`/crm${pathname}${search}${hash}`} replace />
}

export default function App() {
  return (
    <Provider store={store}>
      <PwaPrompts />
      <BrowserRouter>
        <ErrorBoundary>
          <Routes>
            {/* Public routes */}
            <Route path="/" element={<HomePage />} />
            <Route path="/instagram/deletion-status" element={<InstagramDeletionStatusPage />} />
            <Route path="/privacy-policy" element={<PrivacyPolicyPage />} />
            <Route path="/login" element={<LoginPage />} />
            <Route path="/connect/authorize" element={<ConnectAuthorizePage />} />
            <Route path="/register" element={<RegisterPage />} />
            <Route path="/review/:token" element={<PublicReviewPage />} />
            <Route path="/signup" element={<SignupPage />} />
            <Route path="/forgot-password" element={<ForgotPassword />} />
            <Route path="/reset-password" element={<ResetPassword />} />

            {/* Protected routes — inside dashboard layout */}
            <Route
              element={
                <ProtectedRoute>
                  <DashboardLayout />
                </ProtectedRoute>
              }
            >
              {/* Main app */}
              <Route path="dashboard" element={<DashboardRouter />} />
              <Route path="ask" element={<AskPortalPage />} />
              <Route path="sticky-notes" element={<StickyNotesPage />} />
              <Route path="todo" element={<TodoPage />} />
              <Route path="team-chat" element={<TeamChatPage />} />

              {/* WA Chat module (embedded WAHA dashboard → unichatwa.univexa.in) */}
              <Route path="wa-chat" element={<WaChatShell />}>
                <Route index element={<Navigate to="automations" replace />} />
                <Route path="dashboard" element={<WaChatDashboard />} />
                <Route path="analytics" element={<WaChatAnalytics />} />
                <Route path="sessions" element={<WaChatSessions />} />
                <Route path="chats" element={<WaChatChats />} />
                <Route path="message-sender" element={<MessageSender />} />
                <Route path="message-sender/history" element={<MessageSender />} />
                <Route path="plugins" element={<WaChatPlugins />} />
                <Route path="webhooks" element={<WaChatWebhooks />} />
                <Route path="webhook-logs" element={<WaChatWebhookLogs />} />
                <Route path="templates" element={<WaChatTemplatesPage />} />
                <Route path="logs" element={<WaChatLogs />} />
                <Route path="otp-service" element={<WaOtpServicePage />} />
                <Route path="api-services" element={<WaOtpServicePage />} />
                <Route path="export" element={<WaDataExportPage />} />
                <Route path="settings" element={<WaChatSettings />} />
                <Route path="api-keys" element={<RequireWaAdmin><WaChatApiKeys /></RequireWaAdmin>} />
                <Route path="automation" element={<WaAutomationPage />} />
                <Route path="groups" element={<WaGroupsPage />} />
              </Route>

              <Route path="catalog" element={<Navigate to="/crm/catalog" replace />} />   {/* old URL */}
              <Route path="website-widget" element={<WidgetPage />} />
              <Route path="website-widget/chats" element={<WidgetChatsPage />} />
              <Route path="website-widget/leads" element={<WidgetLeadsPage />} />
              <Route path="website-widget/analytics" element={<PermissionRoute path="/website-widget/analytics"><WidgetAnalyticsPage /></PermissionRoute>} />
              <Route path="instagram/leads" element={<ChannelLeadsPage channel="instagram" />} />
              <Route path="messenger/leads" element={<ChannelLeadsPage channel="facebook" />} />
              <Route path="website-widget/:widget/chats" element={<WidgetChatsPage />} />   {/* e.g. /website-widget/main-site/chats — the widget's name as a slug (its number or key work too) */}
              {/* AI Agent module */}
              <Route path="wa-agent/*" element={<LegacyAgentRedirect />} />   {/* old URL → /ai-agent/... */}
              <Route path="ai-agent" element={<WaAgentShell />}>

                <Route index element={<Navigate to="dashboard" replace />} />
                <Route path="dashboard" element={<AiAgentDashboardPage />} />
                <Route path="automations" element={<WaAgentAutomations />} />
                <Route path="automation" element={<Navigate to="/ai-agent/automations" replace />} />
                <Route path="knowledge-base" element={<WaAgentKnowledgeBase />} />
                <Route path="pipelines" element={<WaAgentPipelines />} />
                <Route path="catalog" element={<Navigate to="/crm/catalog" replace />} />   {/* moved to Sales */}
                <Route path="agent" element={<WaAgentAiAgent />} />
                <Route path="ai-agent" element={<Navigate to="/ai-agent/agent" replace />} />
                {/* AI Schedule now lives as a section inside each channel's own automation page
                    (WA Chat Automation → AI Schedule tab, WA Cloud Automations, Instagram
                    Automations) rather than a separate page — redirect old links there. */}
                <Route path="ai-schedule" element={<Navigate to="/wa-chat/automations" replace />} />
                <Route path="playbook" element={<WaAgentPlaybookPage />} />
                <Route path="lead-intelligence" element={<LeadIntelligencePage />} />
                <Route path="meta-ai" element={<Navigate to="/ai-agent/settings?section=intelligence" replace />} />
                <Route path="logs" element={<WaAgentLogs />} />
                <Route path="settings" element={<WaAgentSettingsPage />} />
              </Route>

              <Route path="setup-guide" element={<SetupGuidePage />} />
              <Route path="staff/index" element={<StaffPage />} />
              <Route path="staff/view/:id" element={<StaffDetailPage />} />
              <Route path="staff/roles" element={<RolesPage />} />
              <Route path="staff/access" element={<StaffAccessPage />} />
              <Route path="staff/account-access" element={<Navigate to="/staff/access" replace />} />
              <Route path="crm/dashboard" element={<CrmDashboardPage />} />
              <Route path="crm/leads/dashboard" element={<LeadsDashboardPage />} />
              <Route path="crm/leads/stages" element={<LeadSettingsShell><LeadStagesPage /></LeadSettingsShell>} />
              <Route path="go" element={<GoPage />} />
              <Route path="crm/leads/api" element={<LeadSettingsShell><LeadApiIntegrationPage /></LeadSettingsShell>} />
              <Route path="crm/leads/api/docs" element={<LeadSettingsShell><LeadApiIntegrationPage /></LeadSettingsShell>} />
              <Route path="crm/leads/api/leads" element={<LeadSettingsShell><LeadApiIntegrationPage /></LeadSettingsShell>} />
              <Route path="crm/leads/priorities" element={<LeadSettingsShell><LeadPrioritiesPage /></LeadSettingsShell>} />
              <Route path="crm/leads/temporary-assignments" element={<LeadReviewShell><TemporaryAssignmentsPage /></LeadReviewShell>} />
              <Route path="crm/leads/follow-up-cover" element={<LeadReviewShell><FollowUpCoverPage /></LeadReviewShell>} />
              <Route path="crm/leads/settings" element={<LeadSettingsShell><LeadSettingsPage /></LeadSettingsShell>} />
              <Route path="crm/leads/settings/rules" element={<LeadSettingsShell><LeadRulesPage /></LeadSettingsShell>} />
              <Route path="crm/leads/settings/wa-reply" element={<LeadSettingsShell><LeadWaReplyPage /></LeadSettingsShell>} />
              <Route path="crm/leads/settings/ignored-numbers" element={<LeadSettingsShell><LeadIgnoredNumbersPage /></LeadSettingsShell>} />
              <Route path="crm/leads/transfer-history" element={<TransferHistoryPage />} />
              <Route path="crm/leads/transfers" element={<TransferLeadsPage />} />
              <Route path="crm/leads/transfers/permanent" element={<TransferLeadsPage kind="permanent" />} />
              <Route path="crm/leads/transfers/temporary" element={<TransferLeadsPage kind="temporary" />} />
              <Route path="crm/leads/transfers/assignment" element={<TransferLeadsPage kind="assignment" />} />
              <Route path="crm/leads/transfers/reassign" element={<TransferLeadsPage kind="reassign" />} />
              <Route path="crm/leads/hand-over" element={<LeadReviewShell><HandOverLeadsPage /></LeadReviewShell>} />
              <Route path="crm/leads/switch-leads" element={<SwitchLeadsPage />} />
              <Route path="crm/leads/transferred-converted" element={<LeadReviewShell><TransferredConvertedPage /></LeadReviewShell>} />
              <Route path="crm/leads/switch-requests" element={<LeadReviewShell><SwitchRequestsPage /></LeadReviewShell>} />
              <Route path="hr/dashboard" element={<HrDashboardPage />} />
              <Route path="crm/contacts" element={<ContactsPage />} />
              <Route path="crm/catalog" element={<CatalogPage />} />
              <Route path="crm/labels" element={<LabelsPage />} />
              {/* <Route path="flow" element={<FlowPage />} /> */}
              {/* Flow Builder lives outside WA Cloud now: /flow-builders — the old /wa-cloud/… addresses forward here */}
              <Route path="/flow-builders" element={<FlowBuildersPage />} />
              <Route path="/flow-builders/:builderId" element={<FlowNodesPage />} />
              <Route path="/flow-builders/:builderId/canvas" element={<FlowCanvasPage />} />
              <Route path="/wa-cloud/flow-builders" element={<Navigate to="/flow-builders" replace />} />
              <Route path="/wa-cloud/flow/builder/:builderId" element={<LegacyBuilderRedirect />} />
              <Route path="/wa-cloud/flow/builder/:builderId/canvas" element={<LegacyBuilderRedirect canvas />} />
              {/* old bookmarks: /flow?builder=7 and /wa-cloud/flow?builder=7 -> /wa-cloud/flow/builder/7 */}
              <Route path="/wa-cloud/flow" element={<LegacyFlowRedirect />} />
              <Route path="/flow" element={<LegacyFlowRedirect />} />

              <Route path="crm/leads" element={<LeadsPage />} />
              <Route path="crm/leads/by-staff" element={<LeadsByStaffPage />} />
              <Route path="crm/installments" element={<InstallmentsPage />} />
              <Route path="hr/admin/installment-rules" element={<InstallmentRulesPage />} />
              <Route path="crm/installments/rules" element={<InstallmentRulesPage />} />   {/* the same page, reachable without the HR service */}
              <Route path="crm/leads/logs" element={<LeadLogsPage />} />
              <Route path="crm/leads/verification" element={<LeadReviewShell><LeadVerificationPage /></LeadReviewShell>} />
              <Route path="crm/leads/held" element={<LeadReviewShell><HeldLeadsPage /></LeadReviewShell>} />
              <Route path="crm/leads/review" element={<MyHeldLeadsPage />} />
              <Route path="crm/leads/deleted" element={<LeadReviewShell><DeletedLeadsPage /></LeadReviewShell>} />
              <Route path="crm/leads/reports" element={<LeadReportsPage />} />
              <Route path="crm/leads/sources" element={<LeadSettingsShell><LeadSourcesPage /></LeadSettingsShell>} />
              <Route path="crm/leads/staff/:staffId" element={<StaffLeadsPage />} />
              <Route path="crm/leads/staff/:staffId/work" element={<StaffWorkPage />} />
              <Route path="crm/leads/:id" element={<LeadDetailPage />} />
              <Route path="crm/leads/summary" element={<Navigate to="/crm/leads/reports?tab=leadsSummary" replace />} />
              <Route path="crm/leads/report" element={<Navigate to="/crm/leads/reports?tab=custom" replace />} />
              <Route path="crm/leads/assignments" element={<Navigate to="/crm/leads/reports?tab=queues" replace />} />
              <Route path="crm/leads/staff-availability" element={<Navigate to="/hr/admin/staff-availability" replace />} />
              <Route path="crm/leads/assignment-rules" element={<PermissionRoute path="/crm/leads/assignment-rules"><LeadSettingsShell><AssignmentRulesPage /></LeadSettingsShell></PermissionRoute>} />
              <Route path="wallet" element={<Navigate to="/plan-purchase?section=wallet" replace />} />
              <Route path="analytics" element={<AnalyticsPage />} />
              <Route path="settings/index" element={<SettingsPage />} />
              <Route path="settings/integrations" element={<IntegrationsOverviewPage />} />
              <Route path="settings/ai-connections" element={<AiConnectionsPage section="connect" />} />
              <Route path="settings/ai-connections/guide" element={<AiConnectionsPage section="guide" />} />
              <Route path="settings/ai-connections/features" element={<AiConnectionsPage section="features" />} />
              <Route path="settings/ai-connections/logs" element={<AiConnectionsPage section="logs" />} />
              <Route path="settings/integrations/google-sheets" element={<GoogleSheetsPage />} />
              <Route path="settings/integrations/drive" element={<DrivePage />} />
              <Route path="settings/integrations/calendar" element={<CalendarIntegrationPage />} />
              <Route path="settings/integrations/email" element={<EmailIntegrationPage />} />
              <Route path="settings/api-keys" element={<Navigate to="/ai-agent/settings" replace />} />

              {/* V2 routes */}
              <Route path="wa-cloud/phone-numbers" element={<PhoneNumbersPage />} />
              {/* Flow Chat Button (WA Chat): the Baileys button number, its own flows / surveys, and an activity log */}
              <Route path="wa-chat/flow-button/number" element={<ButtonNumberPage />} />
              <Route path="wa-chat/flow-button/chats" element={<BbChatsPage />} />
              <Route path="wa-chat/flow-button/flows" element={<BbFlowsPage />} />
              <Route path="wa-chat/flow-button/flows/:id" element={<BbFlowCanvasPage />} />
              <Route path="wa-chat/flow-button/surveys" element={<BbSurveysPage />} />
              <Route path="wa-chat/flow-button/activity" element={<BbActivityLogPage />} />
              <Route path="wa-chat/flow-button/webhook-log" element={<BbWebhookLogPage />} />
              <Route path="wa-cloud/baileys-buttons" element={<Navigate to="/wa-chat/flow-button/number" replace />} />
              <Route path="templates" element={<TemplatesPage />} />
              {/* Template detail now lives under /wa-cloud — keep old /templates/:id links working */}
              <Route path="templates/:id" element={<LegacyTemplateRedirect />} />
              <Route path="plan-purchase" element={<PermissionRoute path="/plan-purchase"><PlanPurchasePage /></PermissionRoute>} />
              <Route path="crm/blacklist" element={<BlacklistPage />} />
              <Route path="media-library" element={<SharedMediaLibraryPage />} />   {/* one library for every module */}
              <Route path="wa-chat/media-library" element={<SharedMediaLibraryPage scope="wa-chat" />} />   {/* the same library, opened on WA Chat's folders — has its own entry in the WA Chat sidebar */}
              <Route path="short-links" element={<ShortLinksPage />} />
              <Route path="crm/short-links" element={<Navigate to="/short-links" replace />} />   {/* old URL */}
              {/* Accounts — one page per route under /accounts/… (files: src/pages/accounts/<area>/<Page>.tsx) */}
              <Route path="accounts" element={<AccountsLayout />}>
                <Route index element={<AccountsDashboardPage />} />

                <Route path="sales/quotations" element={<QuotationsPage />} />
                <Route path="sales/invoices" element={<InvoicesPage />} />
                <Route path="sales/credit" element={<CustomerCreditPage />} />

                <Route path="vouchers" element={<VouchersPage />} />
                <Route path="opening-balances" element={<OpeningBalancesPage />} />
                <Route path="returns-calendar" element={<ReturnsCalendarPage />} />
                <Route path="customers" element={<CustomersPage />} />
                <Route path="lead-sales" element={<LeadSalesReportPage />} />
                <Route path="lead-sales/staff/:staffId" element={<LeadSalesReportPage />} />
                <Route path="confirmations" element={<AdmissionConfirmationsPage />} />
                <Route path="suppliers" element={<SuppliersPage />} />
                <Route path="cheques" element={<ChequesPage />} />
                <Route path="approvals" element={<ApprovalsPage />} />
                <Route path="recurring" element={<RecurringPage />} />
                <Route path="reminders" element={<RemindersPage />} />
                <Route path="purchases/purchase-orders" element={<PurchaseOrdersPage />} />
                <Route path="purchases/bills" element={<BillsPage />} />
                <Route path="purchases/debit-notes" element={<DebitNotesPage />} />
                <Route path="purchases/expenses" element={<ExpensesPage />} />
                <Route path="export" element={<ExportPage />} />

                <Route path="payments/receivable" element={<ReceivablePage />} />
                <Route path="payments/receivable-ageing" element={<ReceivableAgeingPage />} />
                <Route path="payments/payable" element={<PayablePage />} />
                <Route path="payments/payable-ageing" element={<PayableAgeingPage />} />
                <Route path="payments/customer-advances" element={<CustomerAdvancesPage />} />
                <Route path="payments/supplier-advances" element={<SupplierAdvancesPage />} />
                <Route path="payments/report" element={<PaymentReportPage />} />

                <Route path="ledgers" element={<ChartOfAccountsPage />} />
                <Route path="items" element={<ItemsPage />} />
                <Route path="assets" element={<FixedAssetsPage />} />
                <Route path="adjusting" element={<AdjustingEntriesPage />} />
                <Route path="petty-cash" element={<PettyCashPage />} />

                <Route path="payroll/runs" element={<MonthlyPayrollPage />} />
                <Route path="payroll/employees" element={<EmployeesPage />} />

                <Route path="reports" element={<AccountsReportsPage />} />
                <Route path="gst" element={<GstPage />} />
                <Route path="bank-import" element={<BankImportPage />} />
                <Route path="budgets" element={<BudgetsPage />} />
                <Route path="year-end" element={<YearEndPage />} />
                <Route path="settings" element={<AccountSettingsPage />} />

                {/* old single-page addresses land on the first page of their group */}
                <Route path="sales" element={<Navigate to="/accounts/sales/quotations" replace />} />
                <Route path="payments" element={<Navigate to="/accounts/payments/receivable" replace />} />
                <Route path="payroll" element={<Navigate to="/accounts/payroll/runs" replace />} />
                <Route path="*" element={<Navigate to="/accounts" replace />} />
              </Route>
              <Route path="crm/leads/categories" element={<LeadSettingsShell><LeadCategoriesPage /></LeadSettingsShell>} />

              {/* Old CRM / lead URLs (before everything lived under /crm) keep working: /leads/12 → /crm/leads/12 */}
              {['contacts', 'labels', 'blacklist', 'leads'].map(seg => (
                <Route key={seg} path={`${seg}/*`} element={<LegacyCrmRedirect />} />
              ))}

              {/* Advanced CRM */}
              <Route path="crm/deals" element={<PermissionRoute path="/crm/deals"><DealsPage /></PermissionRoute>} />
              <Route path="tasks/dashboard" element={<TasksDashboardPage />} />
              <Route path="tasks" element={<CrmTasksPage key="tasks" mode="tasks" />} />
              <Route path="my-day" element={<MyDayPage />} />
              <Route path="notifications" element={<NotificationsPage />} />
              <Route path="crm/team-day" element={<TeamDayOverviewPage />} />
              <Route path="inbox" element={<InboxHubPage />} />
              <Route path="tasks/followups" element={<CrmTasksPage key="followups" mode="followups" />} />
              <Route path="tasks/calendar" element={<CalendarPage />} />
              <Route path="tasks/routine" element={<RoutineTasksPage />} />
              {/* old CRM URLs */}
              <Route path="crm/tasks" element={<Navigate to="/tasks" replace />} />
              <Route path="crm/followups" element={<Navigate to="/tasks/followups" replace />} />
              <Route path="crm/calendar" element={<Navigate to="/tasks/calendar" replace />} />
              <Route path="crm/segments" element={<SegmentsPage />} />

              {/* HR */}
              <Route path="hr/attendance" element={<AttendancePage />} />
              <Route path="hr/expense-claims" element={<ExpenseClaimsPage />} />
              <Route path="hr/target" element={<MyTargetPage />} />
              <Route path="hr/payroll" element={<MyPayrollPage />} />
              <Route path="hr/earnings" element={<MyEarningsPage />} />
              <Route path="hr/day-report" element={<DayReportPage />} />
              <Route path="hr/visits" element={<FieldVisitsPage />} />
              <Route path="hr/admin/day-reports" element={<HrDayReportsPage />} />
              <Route path="hr/sales-day-reports" element={<DayReportsTeamPage />} />
              <Route path="hr/admin" element={<Navigate to="/hr/admin/attendance" replace />} />
              <Route path="hr/admin/attendance" element={<HrAttendanceAdminPage />} />
              <Route path="hr/admin/attendance-register" element={<HrAttendanceRegisterPage />} />
              <Route path="hr/admin/attendance-approvals" element={<HrAttendanceApprovalsPage />} />
              <Route path="hr/admin/payroll" element={<HrPayrollPage />} />
              <Route path="hr/admin/sales" element={<HrSalesIncentivesPage />} />
              <Route path="hr/admin/targets" element={<HrSalesIncentivesPage />} />
              <Route path="hr/sales-activity" element={<HrSalesActivityPage />} />
              <Route path="sales-tracker" element={<PermissionRoute path="/sales-tracker"><SalesTrackerPage /></PermissionRoute>} />
              <Route path="sales-tracker/transferred-leads" element={<PermissionRoute path="/sales-tracker/transferred-leads"><TransferredLeadsPerformancePage /></PermissionRoute>} />
              <Route path="sales-tracker/settings" element={<PermissionRoute path="/sales-tracker/settings"><SalesTrackerSettingsPage /></PermissionRoute>} />
              <Route path="hr/admin/incentives" element={<HrSalesIncentivesPage />} />
              <Route path="hr/admin/leave" element={<HrLeaveRequestsPage />} />
              <Route path="hr/admin/wfh" element={<HrWfhRequestsPage />} />
              <Route path="hr/leave-balances" element={<HrLeaveBalancesPage />} />
              <Route path="hr/loans" element={<HrLoansPage />} />
              <Route path="hr/goals" element={<HrGoalsPage />} />
              <Route path="hr/onboarding" element={<HrChecklistsPage kind="onboarding" />} />
              <Route path="hr/exits" element={<HrChecklistsPage kind="exit" />} />
              <Route path="hr/holidays" element={<HrHolidaysPage />} />
              <Route path="hr/statutory" element={<HrStatutoryPage />} />
              <Route path="hr/reports" element={<HrReportsPage />} />
              <Route path="hr/today" element={<HrTodayPage />} />
              <Route path="admin/audit-log" element={<AuditLogPage />} />
              <Route path="admin/logins" element={<LoginActivityPage />} />
              <Route path="admin/security" element={<SecurityPolicyPage />} />
              <Route path="admin/org" element={<OrgUnitsPage />} />
              <Route path="admin/export" element={<DataExportPage />} />
              <Route path="hr/employees/:id" element={<EmployeeProfilePage />} />
              <Route path="hr/leave-calendar" element={<LeaveCalendarPage />} />
              <Route path="hr/admin/break-types" element={<HrBreakTypesPage />} />
              <Route path="hr/admin/leave-types" element={<HrLeaveTypesPage />} />
              <Route path="hr/admin/staff-setup" element={<HrStaffSetupPage />} />
              <Route path="hr/admin/staff-availability" element={<HrStaffAvailabilityPage />} />
              <Route path="hr/admin/office" element={<HrOfficeDetailsPage />} />

              {/* WA Cloud routes */}
              <Route path="wa-cloud/dashboard" element={<WaCloudDashboardPage />} />
              <Route path="wa-cloud/templates" element={<TemplatesPage />} />
              <Route path="wa-cloud/templates/:id" element={<TemplateDetailPage />} />
              <Route path="wa-cloud/api-service" element={<WaCloudOtpPage />} />
              <Route path="wa-cloud/otp-service" element={<Navigate to="/wa-cloud/api-service" replace />} />
              <Route path="wa-cloud/otp-services" element={<Navigate to="/wa-cloud/api-service" replace />} />
              <Route path="wa-cloud/settings" element={<WaCloudSettingsPage />} />
              <Route path="wa-cloud/automations" element={<WaCloudAutomationsPage />} />
              <Route path="wa-cloud/inbox" element={<InboxPage />} />
              <Route path="wa-cloud/analytics" element={<WaCloudInboxAnalytics />} />
              <Route path="wa-cloud/inbox-analytics" element={<Navigate to="/wa-cloud/analytics" replace />} />
              <Route path="wa-cloud/phone-numbers" element={<PhoneNumbersPage />} />
              <Route path="wa-chat/automations" element={<WaChatAutomationsPage />} />
              <Route path="wa-cloud/audit-log" element={<WaCloudAuditLogPage />} />
              <Route path="/wa-cloud/campaigns" element={<CampaignsPage />} />
              <Route path="/wa-cloud/survey-forms" element={<SurveyFormsPage />} />
              <Route path="/wa-cloud/otp" element={<OtpPage />} />
              <Route path="/wa-cloud/message-logs" element={<MessageLogsPage lockChannel="meta" />} />
              <Route path='/wa-cloud/inbox' element={<InboxPage />} />


              {/* Meta Ads Manager */}
              <Route path="meta-ads" element={<Navigate to="/meta-ads/campaigns" replace />} />
              <Route path="meta-ads/dashboard" element={<MetaAdsDashboardPage />} />
              <Route path="meta-ads/accounts" element={<AdAccountPage />} />
              <Route path="meta-ads/campaigns" element={<MetaCampaignsPage />} />
              <Route path="meta-ads/campaigns/:campaignId" element={<AdSetPage />} />
              <Route path="meta-ads/audiences" element={<AudienceSetsPage />} />
              <Route path="meta-ads/lead-ads" element={<LeadAdsPage />} />
              <Route path="meta-ads/creatives" element={<CreativeStudioPage />} />
              <Route path="meta-ads/media" element={<MediaLibraryPage />} />
              <Route path="meta-ads/insights" element={<AdsInsightsDashboard />} />

              <Route path="instagram" element={<Navigate to="/instagram/accounts" replace />} />
              <Route path="instagram/dashboard" element={<InstagramDashboardPage />} />
              <Route path="instagram/accounts" element={<InstagramAccountsPage />} />
              <Route path="instagram/autodm" element={<InstagramAutoDmPage />} />
              <Route path="messenger" element={<Navigate to="/messenger/pages" replace />} />
              <Route path="messenger/dashboard" element={<MessengerDashboardPage />} />
              <Route path="messenger/pages" element={<MessengerPagesPage />} />
              <Route path="messenger/autodm" element={<InstagramAutoDmPage channel="facebook" />} />
              <Route path="messenger/flows" element={<InstagramFlowsPage channel="facebook" />} />
              <Route path="messenger/flows/:id" element={<InstagramFlowBuilderPage />} />
              <Route path="messenger/inbox" element={<InstagramInboxPage channel="facebook" />} />
              <Route path="instagram/review-demo" element={<InstagramReviewDemoPage />} />
              <Route path="instagram/automations" element={<InstagramAutomationsPage />} />
              <Route path="instagram/flows" element={<InstagramFlowsPage />} />
              <Route path="instagram/flows/:id" element={<InstagramFlowBuilderPage />} />
              <Route path="instagram/inbox" element={<InstagramInboxPage />} />
              <Route path="instagram/comments" element={<InstagramCommentsPage />} />
              <Route path="instagram/insights" element={<InstagramInsightsPage />} />

              {/* SuperAdmin — each route redirects non-superadmins to /dashboard */}
              <Route
                path="superadmin"
                element={<SuperAdminRoute><SuperAdminStats /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/companies"
                element={<SuperAdminRoute><SuperAdminCompanies /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/plans"
                element={<SuperAdminRoute><SuperAdminPlans /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/coupons"
                element={<SuperAdminRoute><SuperAdminCoupons /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/revenue"
                element={<SuperAdminRoute><SuperAdminRevenue /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/addons"
                element={<SuperAdminRoute><SuperAdminAddons /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/expiries"
                element={<SuperAdminRoute><SuperAdminExpiries /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/usage"
                element={<SuperAdminRoute><SuperAdminUsage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/stats"
                element={<SuperAdminRoute><SuperAdminStats /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/billing"
                element={<SuperAdminRoute><SuperAdminBilling /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/staff"
                element={<SuperAdminRoute><SuperAdminStaffPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/mobile-modules"
                element={<SuperAdminRoute><MobileModulesPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/permissions"
                element={<SuperAdminRoute><PermissionsEditorPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/companies/:id/permissions"
                element={<SuperAdminRoute><CompanyPermissionsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/companies/:id"
                element={<SuperAdminRoute><CompanyDetailPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/topup"
                element={<SuperAdminRoute><TopupPackagesPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/prebuilt-templates"
                element={<SuperAdminRoute><PrebuiltTemplatesPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/reports"
                element={<SuperAdminRoute><ReportsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/api-logs"
                element={<SuperAdminRoute><ApiLogsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/errors"
                element={<SuperAdminRoute><ErrorLogsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/system-log"
                element={<SuperAdminRoute><SystemLogPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/ai-test"
                element={<SuperAdminRoute><AiTestPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/sender-limits"
                element={<SuperAdminRoute><SenderLimitsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/support"
                element={<SuperAdminRoute><SupportDeskPage /></SuperAdminRoute>}
              />
              <Route path="support" element={<SupportTicketsPage />} />
              <Route path="services-pricing" element={<ServicesPricingPage />} />
              <Route path="reviews" element={<ReviewsPage />} />
              <Route path="reviews/form" element={<ReviewFormSettingsPage />} />
              <Route
                path="superadmin/demo-requests"
                element={<SuperAdminRoute><DemoRequestsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/service-requests"
                element={<SuperAdminRoute><ServiceRequestsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/cron-jobs"
                element={<SuperAdminRoute><CronJobsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/failed-jobs"
                element={<SuperAdminRoute><FailedJobsPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/industry-templates"
                element={<SuperAdminRoute><IndustryTemplatesPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/agent-playbook-templates"
                element={<SuperAdminRoute><AgentPlaybookTemplatesPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/pricing-calculator"
                element={<SuperAdminRoute><PricingCalculatorPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/pricing-deck"
                element={<SuperAdminRoute><PricingDeckPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/app-layout"
                element={<SuperAdminRoute><CompanyAppLayoutPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/workspaces"
                element={<SuperAdminRoute><WorkspacesPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/pricing-editor"
                element={<SuperAdminRoute><PricingEditorPage /></SuperAdminRoute>}
              />
              <Route
                path="superadmin/presentations"
                element={<SuperAdminRoute><PresentationsPage /></SuperAdminRoute>}
              />
            </Route>

            {/* Catch-all */}
            <Route path="*" element={<RoleBasedRedirect />} />
          </Routes>
        </ErrorBoundary>
      </BrowserRouter>
    </Provider>
  )
}