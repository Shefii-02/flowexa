<?php

use App\Http\Controllers\ExtensionController;
use App\Modules\Analytics\Http\Controllers\AdvancedAnalyticsController;
use Illuminate\Support\Facades\Route;

use App\Modules\Analytics\Http\Controllers\AnalyticsController;
use App\Modules\Auth\Http\Controllers\AuthController;
use App\Modules\Auth\Http\Controllers\CompanyController;
use App\Modules\Auth\Http\Controllers\PushNotificationController;
use App\Modules\Blacklist\Http\Controllers\BlacklistController;
use App\Modules\Accounts\Http\Controllers\AccountsController;
use App\Modules\Accounts\Http\Controllers\FinanceController;
use App\Modules\ShortLink\Http\Controllers\ShortLinkController;
use App\Modules\Campaign\Http\Controllers\CampaignContactController;
use App\Modules\Campaign\Http\Controllers\CampaignController;
use App\Modules\Contact\Http\Controllers\ContactController;
use App\Modules\Contact\Http\Controllers\LabelController;
use App\Modules\Conversation\Http\Controllers\ConversationController;
use App\Modules\Flow\Http\Controllers\FlowAnalyticsController;
use App\Modules\Flow\Http\Controllers\FlowBuilderController;
use App\Modules\Flow\Http\Controllers\FlowController;
use App\Modules\Flow\Http\Controllers\FlowImportExportController;
use App\Modules\Flow\Http\Controllers\FlowNodeController;
use App\Modules\Lead\Http\Controllers\LeadController;
use App\Modules\Lead\Http\Controllers\LeadCategoryController;
use App\Modules\Lead\Http\Controllers\LeadNoteController;
use App\Modules\Lead\Http\Controllers\LeadReportController;
use App\Modules\Lead\Http\Controllers\WorkingHoursController;
use App\Modules\Crm\Http\Controllers\DealController;
use App\Modules\Crm\Http\Controllers\TaskController;
use App\Modules\Crm\Http\Controllers\SegmentController;
use App\Modules\Hr\Http\Controllers\AttendanceController;
use App\Modules\Hr\Http\Controllers\LeaveController;
use App\Modules\Hr\Http\Controllers\HrConfigController;
use App\Modules\Hr\Http\Controllers\PayrollController;
use App\Modules\Hr\Http\Controllers\IncentiveController;
use App\Modules\Lead\Http\Controllers\LeadAssignmentController;
use App\Modules\Otp\Http\Controllers\OtpController;
use App\Modules\PhoneNumber\Http\Controllers\PhoneNumberController;
use App\Modules\PlanPurchase\Http\Controllers\PlanPurchaseController;
use App\Modules\Report\Http\Controllers\ReportController;
use App\Modules\Settings\Http\Controllers\AgentPlaybookTemplateAdminController;
use App\Modules\Settings\Http\Controllers\IndustryTemplateAdminController;
use App\Modules\Settings\Http\Controllers\MessageLogController;
use App\Modules\Settings\Http\Controllers\PrebuiltTemplateController;
use App\Modules\Settings\Http\Controllers\SettingsController;
use App\Modules\Settings\Http\Controllers\SuperAdminController;
use App\Modules\Staff\Http\Controllers\RoleController;
use App\Modules\Staff\Http\Controllers\StaffAccountAccessController;
use App\Modules\Staff\Http\Controllers\StaffAccessController;
use App\Modules\Staff\Http\Controllers\StaffController;
use App\Modules\SuperadminStaff\Http\Controllers\SuperadminStaffController;
use App\Modules\Template\Http\Controllers\TemplateController;
use App\Modules\Wallet\Http\Controllers\PaymentController;
use App\Modules\Wallet\Http\Controllers\WalletController;
use App\Modules\Webhook\Http\Controllers\WebhookController;

use App\Modules\MetaAds\Http\Controllers\{
    MetaAdAccountController,
    MetaCampaignController,
    MetaAdSetController,
    MetaAudienceSetController,
    MetaLeadController,
    MetaAdsAiController,
    McpController,
    MetaCreativeController,
    MetaAdController,
    MetaInsightController,
    MetaMediaController,
    MetaWebhookController,
};
use App\Modules\Survey\Http\Controllers\SurveyFormController;
use App\Modules\WaChat\Http\Controllers\WahaSessionController;
use App\Modules\WaChat\Http\Controllers\WahaContactController;
use App\Modules\WaChat\Http\Controllers\WaChatAnalyticsController;
use App\Modules\WaChat\Http\Controllers\WahaWebhookConfigController;
use App\Modules\WaChat\Http\Controllers\MessageSenderController;
use App\Modules\WaChat\Http\Controllers\MediaLibraryController;
use App\Modules\WaChat\Http\Controllers\MediaFolderController;
use App\Modules\WaChat\Http\Controllers\WaChatTemplateController;
use App\Modules\WaChat\Http\Controllers\WaOtpServiceController;
use App\Modules\WaChat\Http\Controllers\WaOtpPublicController;
use App\Modules\WaCloud\Http\Controllers\WaCloudApiServiceController;
use App\Modules\WaCloud\Http\Controllers\WaCloudApiConfigController;
use App\Modules\WaCloud\Http\Controllers\WaCloudApiPublicController;
use App\Modules\WaCloud\Http\Controllers\WaCloudInboxAnalyticsController;
use App\Modules\WaCloud\Http\Controllers\WaCloudAutomationController;
use App\Modules\WaCloud\Http\Controllers\WaCloudReplyRouteController;
use App\Modules\WaChat\Http\Controllers\WaExportController;
use App\Modules\WaChat\Http\Controllers\AutomationController;
use App\Modules\WaChat\Http\Controllers\KnowledgeBaseController;
use App\Modules\WaChat\Http\Controllers\PipelineController;
use App\Modules\WaChat\Http\Controllers\AiAgentController;
use App\Modules\WaChat\Http\Controllers\AgentPlaybookController;
use App\Modules\WaChat\Http\Controllers\AiScheduleController;
use App\Modules\WaChat\Http\Controllers\AgentPlaybookTemplateController;
use App\Http\Controllers\CompanyApiKeyController;
use App\Http\Controllers\MetaAiController;
use App\Http\Controllers\PortalAssistantController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| Auth Module Routes
|--------------------------------------------------------------------------
*/

// {staff} is always a numeric id, so /staff/availability etc. fall through to their own routes
// instead of being swallowed by /staff/{staff} (which has an int-typed controller argument).
Route::pattern('staff', '[0-9]+');

// The AI connector's file hand-over: the one-time token in the URL is the credential (issued by the request_file_upload tool).
Route::match(['PUT', 'POST'], 'v1/mcp-uploads/{token}', [\App\Mcp\Http\UploadController::class, 'store'])->middleware('throttle:60,1');

Route::prefix('v1/public/leads')->group(function () {   // the Lead API — authenticated by the token, not by a login
    $c = \App\Modules\Lead\Http\Controllers\LeadPublicApiController::class;
    Route::get('meta',           [$c, 'meta'])->middleware('lead.api:read');
    Route::get('/',              [$c, 'index'])->middleware('lead.api:read');
    Route::get('{id}',           [$c, 'show'])->middleware('lead.api:read')->whereNumber('id');
    Route::post('/',             [$c, 'store'])->middleware('lead.api:write');
    Route::patch('{id}',         [$c, 'update'])->middleware('lead.api:write')->whereNumber('id');
    Route::post('{id}/notes',    [$c, 'addNote'])->middleware('lead.api:write')->whereNumber('id');
});

Route::prefix('v1')->group(function () {

    // ── Public ──────────────────────────────────────────────────────────────
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::get('captcha',   [\App\Modules\Auth\Http\Controllers\CaptchaController::class, 'show'])->middleware('throttle:30,1')->name('captcha');
        Route::post('login',    [AuthController::class, 'login'])->name('login');
        Route::post('coupons/validate', [\App\Modules\PlanPurchase\Http\Controllers\CouponController::class, 'publicCheck'])->middleware('throttle:20,1')->name('coupons.validate');
        Route::post('demo-requests', [\App\Http\Controllers\DemoRequestController::class, 'store'])->middleware('throttle:5,1')->name('demo-requests.store');
        Route::post('web-sessions/remove', [AuthController::class, 'removeWebSession'])->name('web-sessions.remove');
        Route::post('mobile-devices/remove', [AuthController::class, 'removeMobileDevice'])->middleware('throttle:20,1')->name('mobile-devices.remove');
    });

    // ── Mobile app QR / PIN device login (public — the challenge is the credential) ──
    Route::prefix('device-auth')->group(function () {
        Route::post('check',          [\App\Modules\Auth\Http\Controllers\DeviceAuthController::class, 'check']);
        Route::post('claim',          [\App\Modules\Auth\Http\Controllers\DeviceAuthController::class, 'claim']);
        Route::post('remove-device',  [\App\Modules\Auth\Http\Controllers\DeviceAuthController::class, 'removeDevice']);

        Route::middleware('jwt.auth')->group(function () {
            Route::get('status',    [\App\Modules\Auth\Http\Controllers\DeviceAuthController::class, 'status']);
            Route::post('heartbeat', [\App\Modules\Auth\Http\Controllers\DeviceAuthController::class, 'heartbeat']);
            Route::post('logout',    [\App\Modules\Auth\Http\Controllers\DeviceAuthController::class, 'logout']);
        });
    });

    // Deliberately outside `jwt.auth`: that middleware calls authenticate(), which hard-401s
    // an expired token before this route would ever run — defeating the whole point of a
    // refresh endpoint, since the standard case for calling it IS an expired-but-still-
    // within-refresh-TTL token (see AuthService::refresh(), which reads the raw token via
    // JWTAuth::getToken() and lets jwt-auth's own refresh() decide if it's still refreshable).
    // Both the web app's 401 interceptor and the mobile app's splash-screen check rely on
    // this actually working for an expired token, not just a still-valid one.
    Route::post('auth/refresh', [AuthController::class, 'refresh'])->name('auth.refresh');

    // MCP connector consent screen (SPA). jwt.auth only: not tied to a module screen, and approve does its own plan/switch/access checks.
    Route::middleware('jwt.auth')->prefix('oauth')->group(function () {
        Route::get('client',   [\App\Mcp\OAuth\ConsentController::class, 'client']);
        Route::post('approve', [\App\Mcp\OAuth\ConsentController::class, 'approve'])->middleware('throttle:30,1');
        Route::post('deny',    [\App\Mcp\OAuth\ConsentController::class, 'deny']);
    });

    Route::middleware(['jwt.auth', 'module.gate', 'screen.gate'])->group(function () {

        require __DIR__ . '/app.php';   // the Flutter app's own endpoints (/api/v1/app/*)

        Route::get('mobile-modules/hidden', [\App\Http\Controllers\MobileModulesController::class, 'hidden']);
        Route::get('home/sales/team', [\App\Http\Controllers\SalesTeamHomeController::class, 'show']);          // Sales Team control panel (team leads only)
        Route::get('home/sales/team/list', [\App\Http\Controllers\SalesTeamHomeController::class, 'list']);    // drill-down lists behind each Team card
        Route::get('home/sales/feed', [\App\Http\Controllers\WorkspaceHomeController::class, 'salesFeed']);   // the Sales dashboard's tabbed lists, 10 at a time
        // ── AI connections (MCP connector): company switch, feature switches, connections + revoke, activity log. Plan module `ai_connector`
        //    (module.gate maps the prefix). Admin = owner, or settings.manage + company-wide. DELETE mine/{id} has no permission: middleware on purpose
        //    (CheckPermission maps DELETE to `.delete`; revoking your own connection needs no delete permission).
        Route::prefix('mcp-connections')->group(function () {
            $c = \App\Mcp\Http\McpConnectionsController::class;
            $admin = ['permission:settings.manage', 'company.wide'];
            Route::get('settings',          [$c, 'settings']);
            Route::put('settings',          [$c, 'updateSettings'])->middleware($admin);
            Route::get('tools',             [$c, 'tools']);
            Route::put('tools',             [$c, 'updateTools'])->middleware($admin);
            Route::post('keys',             [$c, 'createKey'])->middleware('throttle:20,1');
            Route::get('mine',              [$c, 'mine']);
            Route::get('mine/{id}/key',     [$c, 'showKey'])->whereNumber('id')->middleware('throttle:30,1');
            Route::delete('mine/{id}',      [$c, 'revokeMine'])->whereNumber('id');
            Route::get('activity',          [$c, 'activity']);
            Route::get('activity/export',   [$c, 'exportActivity'])->middleware($admin);
            Route::get('activity/{id}',     [$c, 'activityDetail'])->whereNumber('id');
            Route::get('/',                 [$c, 'index'])->middleware($admin);
            Route::delete('{id}',           [$c, 'revoke'])->whereNumber('id')->middleware($admin);
        });

        // ── Administrators view: overview, audit log, sign-in history & sessions, security policy, departments & branches, user hand-over, data export ──
        Route::prefix('admin')->middleware('company.active')->group(function () {
            $ns = '\\App\\Http\\Controllers\\Admin\\';
            Route::get('overview',                [$ns . 'AdminOverviewController', '__invoke']);
            Route::get('audit-log',               [$ns . 'AuditLogController', 'index']);
            Route::get('audit-log/export',        [$ns . 'AuditLogController', 'export']);
            Route::get('login-activity',          [$ns . 'LoginActivityController', 'index']);
            Route::get('sessions',                [$ns . 'LoginActivityController', 'sessions']);
            Route::post('sessions/{id}/revoke',   [$ns . 'LoginActivityController', 'revoke'])->whereNumber('id');
            Route::post('users/{id}/logout-all',  [$ns . 'LoginActivityController', 'logoutAll'])->whereNumber('id');
            Route::get('security-policy',         [$ns . 'SecurityPolicyController', 'show']);
            Route::put('security-policy',         [$ns . 'SecurityPolicyController', 'update']);
            Route::get('org-units',               [$ns . 'OrgUnitController', 'index']);
            Route::post('org-units',              [$ns . 'OrgUnitController', 'store']);
            Route::delete('org-units/{id}',       [$ns . 'OrgUnitController', 'destroy'])->whereNumber('id');
            Route::get('users/{id}/handover',     [$ns . 'UserLifecycleController', 'preview'])->whereNumber('id');
            Route::post('users/{id}/transfer',    [$ns . 'UserLifecycleController', 'transfer'])->whereNumber('id');
            Route::post('users/{id}/remove-section', [$ns . 'UserLifecycleController', 'removeSection'])->whereNumber('id');
            Route::post('export',                 [$ns . 'DataExportController', '__invoke']);
        });
        Route::get('company/overview', \App\Http\Controllers\CompanyOverviewController::class);   // Company Admin home: one summary row per team
        Route::get('integrations/status', fn () => response()->json(['data' => \App\Support\IntegrationStatus::tiles((int) auth()->user()->company_id)]))->middleware('permission:integrations.view');   // overview of every integration
        Route::get('inbox/counts', \App\Http\Controllers\InboxCountsController::class);
        Route::get('inbox/conversations', \App\Http\Controllers\InboxConversationsController::class);   // one combined list across the channels (Inbox page)   // waiting messages per channel (Inbox hub)
        Route::get('search', \App\Http\Controllers\GlobalSearchController::class)->middleware('throttle:60,1');   // top-bar search: leads + contacts by name or phone
        Route::get('marketing/overview', [\App\Http\Controllers\MarketingOverviewController::class, 'show']);   // Marketing home: KPIs, trends, funnel, campaigns, sources, heatmap, health
        Route::get('home/{workspace}', [\App\Http\Controllers\WorkspaceHomeController::class, 'show'])->where('workspace', 'sales|hr|administrators|marketing|accounts');   // one workspace's Home content in one call
        Route::get('company-package', [\App\Http\Controllers\CompanyPackageController::class, 'show'])->middleware('permission:dashboard.view');   // dashboard "Active package" panel
        Route::get('web-config', [\App\Http\Controllers\MobileAppConfigController::class, 'web']);   // web menu sections to hide for me
        Route::get('mobile-config', [\App\Http\Controllers\MobileAppConfigController::class, 'show']);   // the company's own mobile layout

        Route::prefix('auth')->name('auth.')->group(function () {
            Route::get('me',       [AuthController::class, 'me'])->name('me');
            Route::post('logout',  [AuthController::class, 'logout'])->name('logout');
        });

        // ── Personal sticky notes (floating widget on every page) — per USER, never shared ──
        Route::prefix('sticky-notes')->group(function () {
            Route::get('/',          [\App\Http\Controllers\StickyNoteController::class, 'index']);
            Route::get('/settings',  [\App\Http\Controllers\StickyNoteController::class, 'showSettings']);
            Route::put('/settings',  [\App\Http\Controllers\StickyNoteController::class, 'updateSettings']);
            Route::post('/',         [\App\Http\Controllers\StickyNoteController::class, 'store']);
            Route::put('/{id}',      [\App\Http\Controllers\StickyNoteController::class, 'update']);
            Route::delete('/{id}',   [\App\Http\Controllers\StickyNoteController::class, 'destroy']);
        });

        // ── Linked devices (web management) ──────────────────────────────────
        Route::prefix('devices')->group(function () {
            Route::get('/',                          [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'index']);
            Route::get('/staff',                     [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'staff']);
            Route::get('/user/{userId}',             [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'userDevices']);
            Route::post('/login-challenge',          [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'createChallenge']);
            Route::get('/login-challenge/{id}',      [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'challengeStatus']);
            Route::post('/login-challenge/{id}/cancel', [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'cancelChallenge']);
            Route::post('/unlink-all',               [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'unlinkAll']);
            // Must be registered before /{id} — both are single-segment paths, and Laravel
            // matches route patterns in registration order when segment counts tie.
            Route::delete('/history',                [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'clearHistory']);
            Route::delete('/history/{id}',           [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'destroyHistory']);
            Route::delete('/{id}',                   [\App\Modules\Auth\Http\Controllers\DeviceController::class, 'destroy']);
        });

        Route::prefix('superadmin')->name('superadmin.')->group(function () {

            Route::middleware(['superadmin'])->group(function () {

                Route::get('pricing',         [\App\Modules\Settings\Http\Controllers\SalesPricingController::class, 'show']);
                Route::get('workspaces',      [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'show']);
                Route::get('companies/{company}/app-layout',              [\App\Http\Controllers\CompanyAppLayoutController::class, 'show'])->whereNumber('company');
                Route::put('companies/{company}/app-layout/{target}',    [\App\Http\Controllers\CompanyAppLayoutController::class, 'save'])->whereNumber('company')->where('target', '[a-z_]+');
                Route::delete('companies/{company}/app-layout/{target}', [\App\Http\Controllers\CompanyAppLayoutController::class, 'reset'])->whereNumber('company')->where('target', '[a-z_]+');
                Route::get('pricing/history', [\App\Modules\Settings\Http\Controllers\SalesPricingController::class, 'history']);

                Route::get('service-requests',         [\App\Http\Controllers\ServiceRequestController::class, 'index']);
                Route::put('service-requests/{id}',    [\App\Http\Controllers\ServiceRequestController::class, 'update'])->whereNumber('id');
                Route::delete('service-requests/{id}', [\App\Http\Controllers\ServiceRequestController::class, 'destroy'])->whereNumber('id');

                Route::get('demo-requests',         [\App\Http\Controllers\DemoRequestController::class, 'index']);
                Route::put('demo-requests/{id}',    [\App\Http\Controllers\DemoRequestController::class, 'update']);
                Route::delete('demo-requests/{id}', [\App\Http\Controllers\DemoRequestController::class, 'destroy']);

                Route::get('topup-packages',    [PlanPurchaseController::class, 'topupPackages']);

                Route::get('addons',            [PlanPurchaseController::class, 'superAdminAddons']);
                Route::get('dashboard',                        [SuperAdminController::class, 'dashboard'])->name('dashboard');
                Route::get('companies',                        [SuperAdminController::class, 'companies'])->name('companies.index');
                Route::post('companies',                       [SuperAdminController::class, 'createCompany'])->name('companies.store');
                Route::get('companies/{company}',              [SuperAdminController::class, 'showCompany'])->name('companies.show');
                Route::put('companies/{company}',              [SuperAdminController::class, 'updateCompany'])->name('companies.update');
                Route::delete('companies/{company}',           [SuperAdminController::class, 'deleteCompany'])->name('companies.destroy');
                Route::post('companies/{company}/top-up',      [SuperAdminController::class, 'topUp'])->name('companies.top-up');
                Route::post('companies/{company}/reset-api-key', [SuperAdminController::class, 'resetApiKey'])->name('companies.reset-api-key');
                Route::post('companies/{company}/module-toggle', [SuperAdminController::class, 'toggleModule'])->name('companies.module-toggle');
                Route::post('companies/{company}/extend-plan', [SuperAdminController::class, 'extendPlan'])->name('companies.extend-plan');
                Route::post('companies/{company}/extend-complimentary', [SuperAdminController::class, 'extendComplimentary'])->name('companies.extend-complimentary');
                Route::get('companies/{company}/plan-overview', [SuperAdminController::class, 'planOverview'])->name('companies.plan-overview');
                Route::get('companies/{company}/config',       [SuperAdminController::class, 'showCompanyConfig'])->name('companies.config.show');
                Route::put('companies/{company}/config',       [SuperAdminController::class, 'updateCompanyConfig'])->name('companies.config.update');
                Route::get('companies/{company}/wa-chat/status',    [SuperAdminController::class, 'waChatStatus'])->name('companies.wa-chat.status');
                Route::post('companies/{company}/wa-chat/provision', [SuperAdminController::class, 'waChatProvision'])->name('companies.wa-chat.provision');
                Route::get('companies/{company}/ai-settings',       [SuperAdminController::class, 'companyAiSettings'])->name('companies.ai-settings');
                Route::post('ai-test',                              [SuperAdminController::class, 'aiTest'])->name('ai-test');

                // Failed queue jobs
                Route::get('cron',                     [\App\Modules\Settings\Http\Controllers\CronMonitorController::class, 'index'])->name('cron.index');
                Route::post('cron/run',                [\App\Modules\Settings\Http\Controllers\CronMonitorController::class, 'run'])->name('cron.run');
                Route::get('cron/history',             [\App\Modules\Settings\Http\Controllers\CronMonitorController::class, 'history'])->name('cron.history');
                Route::delete('cron/history',          [\App\Modules\Settings\Http\Controllers\CronMonitorController::class, 'clear'])->name('cron.clear');
                Route::get('failed-jobs',              [SuperAdminController::class, 'failedJobs'])->name('failed-jobs.index');
                Route::delete('failed-jobs',            [SuperAdminController::class, 'flushFailedJobs'])->name('failed-jobs.flush');
                Route::post('failed-jobs/{uuid}/retry', [SuperAdminController::class, 'retryFailedJob'])->name('failed-jobs.retry');
                Route::delete('failed-jobs/{uuid}',     [SuperAdminController::class, 'deleteFailedJob'])->name('failed-jobs.destroy');

                // Observability: API request/activity log, error log, raw system log file
                Route::get('api-logs',            [SuperAdminController::class, 'apiLogs'])->name('api-logs.index');
                Route::get('usage-analytics',             [\App\Modules\Settings\Http\Controllers\UsageAnalyticsController::class, 'index'])->name('usage.index');
                Route::get('usage-analytics/{company}',   [\App\Modules\Settings\Http\Controllers\UsageAnalyticsController::class, 'company'])->whereNumber('company')->name('usage.company');
                Route::get('api-logs/stats',      [SuperAdminController::class, 'apiLogStats'])->name('api-logs.stats');
                Route::get('errors',              [SuperAdminController::class, 'errorLogs'])->name('errors.index');
                Route::delete('errors',           [SuperAdminController::class, 'clearErrorLogs'])->name('errors.clear');
                Route::get('errors/{id}',         [SuperAdminController::class, 'showError'])->name('errors.show');
                Route::get('system-log/files',    [SuperAdminController::class, 'systemLogFiles'])->name('system-log.files');
                Route::get('system-log',          [SuperAdminController::class, 'systemLog'])->name('system-log.show');
                Route::delete('system-log',       [SuperAdminController::class, 'clearSystemLog'])->name('system-log.clear');
                Route::post('companies/{company}/impersonate', [SuperAdminController::class, 'impersonate'])->name('companies.impersonate');
                Route::patch('companies/{company}/status',     [SuperAdminController::class, 'updateStatus'])->name('companies.status');
                // Plan CRUD lives in PlanPurchaseController (sa.plans.* below) — it saves modules, complimentary features, limits.
                Route::get('users',                            [SuperAdminController::class, 'users'])->name('users.index');
                Route::get('stats',                            [SuperAdminController::class, 'stats'])->name('stats');
                Route::get('billing',                          [SuperAdminController::class, 'billing'])->name('billing');

                // Staff
                Route::get('staff',           [SuperadminStaffController::class, 'index']); //->name('staff.index');
                Route::post('staff',          [SuperadminStaffController::class, 'store']); //->name('staff.store');
                Route::put('staff/{id}',      [SuperadminStaffController::class, 'update'])->name('staff.update');
                Route::delete('staff/{id}',   [SuperadminStaffController::class, 'destroy'])->name('staff.destroy');
                Route::patch('staff/{id}/toggle', [SuperadminStaffController::class, 'toggle'])->name('staff.toggle');

                // Platform-staff phone-app linked devices (same QR / PIN feature as company staff)
                Route::get('staff/{id}/devices',                 [SuperadminStaffController::class, 'devices'])->name('staff.devices');
                Route::post('staff/{id}/device-challenge',       [SuperadminStaffController::class, 'deviceChallenge'])->name('staff.device-challenge');
                Route::delete('staff/{id}/devices/{deviceId}',   [SuperadminStaffController::class, 'revokeDevice'])->name('staff.device-revoke');

                // Reports
                Route::get('reports/platform',          [ReportController::class, 'platformReport'])->name('reports.platform');
                Route::get('reports/company/{company}', [ReportController::class, 'companyReport'])->name('reports.company');
                Route::get('reports/purchases',         [ReportController::class, 'purchaseReport'])->name('reports.purchases');

                // Mobile app Explore-tile visibility (web unaffected)
                Route::get('mobile-modules', [\App\Http\Controllers\MobileModulesController::class, 'show']);
                Route::put('mobile-modules', [\App\Http\Controllers\MobileModulesController::class, 'update']);

                // Role permissions editor
                Route::get('permissions',         [SuperAdminController::class, 'permissions'])->name('permissions');
                Route::put('permissions/{roleId}', [SuperAdminController::class, 'updatePermissions'])->name('permissions.update');

                // Per-company permission management
                Route::get('companies/{company}/permissions',                 [SuperAdminController::class, 'companyPermissions']);
                Route::put('companies/{company}/roles/{roleId}/permissions',   [SuperAdminController::class, 'updateCompanyRolePermissions']);
                Route::post('companies/{company}/permissions/resync',          [SuperAdminController::class, 'resyncCompanyPermissions']);

                // Agent playbook category templates (LMS, Real Estate, Services…)
                Route::get('playbook-templates',         [AgentPlaybookTemplateController::class, 'index'])->name('playbook-templates.index');
                Route::post('playbook-templates',        [AgentPlaybookTemplateController::class, 'store'])->name('playbook-templates.store');
                Route::patch('playbook-templates/{id}',  [AgentPlaybookTemplateController::class, 'update'])->name('playbook-templates.update');
                Route::delete('playbook-templates/{id}', [AgentPlaybookTemplateController::class, 'destroy'])->name('playbook-templates.destroy');

                // Prebuilt WhatsApp template library (auth / utility / other)
                Route::get('prebuilt-templates',         [PrebuiltTemplateController::class, 'index'])->name('prebuilt-templates.index');
                Route::post('prebuilt-templates',        [PrebuiltTemplateController::class, 'store'])->name('prebuilt-templates.store');
                Route::patch('prebuilt-templates/{id}',  [PrebuiltTemplateController::class, 'update'])->name('prebuilt-templates.update');
                Route::delete('prebuilt-templates/{id}', [PrebuiltTemplateController::class, 'destroy'])->name('prebuilt-templates.destroy');

                // Support desk: tickets raised by companies
                $sa = \App\Modules\Support\Http\Controllers\SupportTicketAdminController::class;
                Route::prefix('support')->name('support.')->group(function () use ($sa) {
                    Route::middleware('permission:support_admin.view')->group(function () use ($sa) {
                        Route::get('meta',                 [$sa, 'meta']);
                        Route::get('stats',                [$sa, 'stats']);
                        Route::get('tickets',              [$sa, 'index']);
                        Route::get('tickets/{id}',         [$sa, 'show'])->whereNumber('id');
                        Route::get('tickets/{id}/attachments/{attachmentId}', [$sa, 'attachment']);
                        Route::get('departments',          [$sa, 'departments']);
                    });
                    Route::middleware('permission:support_admin.reply')->group(function () use ($sa) {
                        Route::post('tickets/{id}/reply',  [$sa, 'reply']);
                        Route::patch('tickets/{id}',       [$sa, 'update']);
                    });
                    Route::middleware('permission:support_admin.manage')->group(function () use ($sa) {
                        Route::delete('tickets/{id}',      [$sa, 'destroy']);
                        Route::post('departments',         [$sa, 'storeDepartment']);
                        Route::put('departments/{id}',     [$sa, 'updateDepartment']);
                        Route::delete('departments/{id}',  [$sa, 'destroyDepartment']);
                    });
                });

                // Exit impersonation
                Route::post('exit-impersonation', [SuperAdminController::class, 'exitImpersonation'])->name('exit-impersonation');
            });

            // Only superadmin (not superadmin_staff):
            Route::middleware(['superadmin.only'])->group(function () {
                Route::put('pricing',                 [\App\Modules\Settings\Http\Controllers\SalesPricingController::class, 'update']);
                Route::put('workspaces/sections/{key}',    [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'saveSection'])->where('key', '[a-z_]+');
                Route::delete('workspaces/sections/{key}', [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'resetSection'])->where('key', '[a-z_]+');
                Route::put('workspaces/sections/{key}/visibility', [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'setSectionVisibility'])->where('key', '[a-z_]+');
                Route::put('workspaces/roles/{name}/enabled', [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'setRoleEnabled']);
                Route::put('workspaces/roles/{name}',      [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'saveRole']);
                Route::delete('workspaces/roles/{name}',   [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'resetRole']);
                Route::post('workspaces/apply-roles',      [\App\Modules\Settings\Http\Controllers\WorkspacePermissionController::class, 'applyRoles']);
                Route::post('pricing/restore/{id}',   [\App\Modules\Settings\Http\Controllers\SalesPricingController::class, 'restore'])->whereNumber('id');
                Route::post('pricing/reset',          [\App\Modules\Settings\Http\Controllers\SalesPricingController::class, 'reset']);
                Route::post('companies/{id}/impersonate', [SuperAdminController::class, 'impersonate']);
                Route::delete('plans/{id}',               [SuperAdminController::class, 'deletePlan']);
                Route::post('staff',                      [SuperadminStaffController::class, 'store']);
                Route::delete('staff/{id}',               [SuperadminStaffController::class, 'destroy']);
                Route::put('permissions/{roleId}',        [SuperAdminController::class, 'updatePermissions']);
                Route::get('message-sender-limits', [\App\Modules\WaChat\Http\Controllers\SenderLimitsAdminController::class, 'show']);
                Route::put('message-sender-limits', [\App\Modules\WaChat\Http\Controllers\SenderLimitsAdminController::class, 'update']);
            });
        });



        // Data cleanup — back up, clear and restore parts of the company's data (owner / company admin only; every change re-asks the password)
        Route::prefix('data-management')->name('data-management.')->group(function () {
            $c = \App\Modules\Settings\Http\Controllers\DataManagementController::class;
            Route::get('sections',         [$c, 'index']);
            Route::post('export',          [$c, 'export']);
            Route::post('clear',           [$c, 'clear']);
            Route::post('import/validate', [$c, 'validateImport']);
            Route::post('import',          [$c, 'import']);
        });

        // Access denied — every 403 the staff hit, for the company owner / admin (Settings → Access denied)
        Route::prefix('permission-denials')->name('permission-denials.')->group(function () {
            $c = \App\Modules\Settings\Http\Controllers\PermissionDenialController::class;
            Route::get('/',            [$c, 'index']);
            Route::post('status',      [$c, 'setStatus']);
            Route::post('bulk-delete', [$c, 'bulkDelete']);
        });

        // Company profile (owner/admin)
        Route::prefix('company')->name('company.')->middleware('permission:settings.manage')->group(function () {
            Route::get('/',                  [CompanyController::class, 'show'])->name('show');
            Route::put('/',                  [CompanyController::class, 'update'])->name('update');
            Route::post('wa-credentials',    [CompanyController::class, 'updateWaCredentials'])->name('wa-credentials');
            Route::post('regenerate-token',  [CompanyController::class, 'regenerateToken'])->name('regenerate-token');
        });

        // ── Company Settings (owner/admin) ───────────────────────────────────────
        Route::prefix('settings')->name('settings.')->middleware('permission:settings.manage')->group(function () {
            // (the mobile app / web menu layout is now set by the superadmin per company: superadmin/companies/{id}/app-layout)
            Route::get('/',                   [SettingsController::class, 'index'])->name('index');
            Route::put('/',                   [SettingsController::class, 'update'])->name('update');
            Route::post('wa-credentials',     [SettingsController::class, 'updateWaCredentials'])->name('wa-credentials');
            Route::post('regenerate-token',   [SettingsController::class, 'regenerateToken'])->name('regenerate-token');
            Route::post('logo',               [SettingsController::class, 'uploadLogo'])->name('logo');
            Route::get('otp-credentials',     [SettingsController::class, 'getOtpCredentials'])->name('otp-credentials');

            Route::get('verify-wa',    [SettingsController::class, 'verifyWa']);
            Route::post('test-send',   [SettingsController::class, 'testSend']);
            Route::get('webhook-logs', [SettingsController::class, 'webhookLogs']);
        });

        // ── Message Logs ─────────────────────────────────────────────────────────
        Route::get('message-logs/stats', [MessageLogController::class, 'stats'])->name('message-logs.stats');
        Route::get('message-logs', [MessageLogController::class, 'index'])->name('message-logs.index');
        Route::get('message-logs/{log}', [MessageLogController::class, 'show'])->name('message-logs.show');
        // ── Roles ─────────────────────────────────────────────────────────────────
        Route::prefix('roles')->name('roles.')->group(function () {
            // READ — the people who manage staff / roles (a salesperson has no use for the full roles and permissions list)
            Route::get('/',           [RoleController::class, 'index'])->middleware('permission:roles.view,roles.manage,staff.view,staff.manage')->name('index');
            // /permissions MUST come before /{role} to avoid route conflict
            Route::get('/permissions',[RoleController::class, 'allPermissions'])->middleware('permission:roles.view,roles.manage,staff.view,staff.manage')->name('permissions');
            Route::get('/{role}',     [RoleController::class, 'show'])->middleware('permission:roles.view,roles.manage,staff.view,staff.manage')->name('show');

            // WRITE — restricted to role managers
            Route::middleware('permission:roles.manage')->group(function () {
                Route::post('/',                         [RoleController::class, 'store'])->middleware('plan.limit:roles')->name('store');
                Route::post('/sync-catalogue',           [RoleController::class, 'syncCatalogue'])->name('sync-catalogue');
                Route::put('/{role}',                    [RoleController::class, 'update'])->name('update');
                Route::delete('/{role}',                 [RoleController::class, 'destroy'])->name('destroy');
                Route::post('/{role}/reset-permissions', [RoleController::class, 'resetToDefaults'])->name('reset-permissions');
            });
        });

        // ── Staff ────────────────────────────────────────────────────────────────
        Route::prefix('staff')->name('staff.')->group(function () {

            // NB: create/edit/delete below all gate on the single real catalogue permission
            // 'staff.manage' (see PermissionsSeeder) — they used to reference
            // 'staff.create'/'staff.edit'/'staff.delete', which were never real Permission
            // rows (a legacy seeder once wrote them straight into owner's JSON permissions
            // column without a catalogue entry backing them). They worked by accident
            // until the first "reset to defaults"/"sync catalogue" run, which would have
            // permanently 403'd every staff-management action for every role, owner included.

            // View staff (team_lead, admin, owner)
            Route::middleware('permission:staff.view')->group(function () {
                Route::get('/',              [StaffController::class, 'index'])->name('index');
                Route::get('/performance',   [StaffController::class, 'performance'])->name('performance');
                Route::get('/departments',   [StaffController::class, 'departments'])->name('departments');
                Route::get('/{staff}',       [StaffController::class, 'show'])->name('show');
            });

            // Bulk import from a CSV file — "check" first, then import; the sample file shows the format
            Route::get('/import/sample', [\App\Modules\Staff\Http\Controllers\StaffImportController::class, 'sample'])->middleware('permission:staff.manage');
            Route::post('/import', [\App\Modules\Staff\Http\Controllers\StaffImportController::class, 'import'])->middleware('permission:staff.manage');

            // Create staff (admin, owner)
            Route::post('/{staff}/login-as', [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'loginAs'])->middleware('permission:staff.login_as');
            Route::post('/', [StaffController::class, 'store'])
                ->middleware(['permission:staff.manage', 'plan.limit:users'])
                ->name('store');

            // Edit staff (admin, owner)
            Route::put('/{staff}', [StaffController::class, 'update'])
                ->middleware('permission:staff.manage')
                ->name('update');

            // Optional profile photo (admin, owner)
            Route::post('/{staff}/avatar', [StaffController::class, 'avatar'])
                ->middleware('permission:staff.manage')
                ->name('avatar');

            // Toggle active status (admin, owner)
            Route::patch('/{staff}/toggle-active', [StaffController::class, 'toggleActive'])
                ->middleware('permission:staff.manage')
                ->name('toggle-active');

            Route::post('/{staff}/invite', [StaffController::class, 'invite'])->middleware('permission:staff.manage')->whereNumber('staff')->name('invite');

            // Reset password (admin, owner)
            Route::patch('/{staff}/reset-password', [StaffController::class, 'resetPassword'])
                ->middleware('permission:staff.manage')
                ->name('reset-password');

            // Delete staff (owner only)
            Route::delete('/{staff}', [StaffController::class, 'destroy'])
                ->middleware('permission:staff.manage')
                ->name('destroy');

            // Account access — which specific WA Chat sessions / WA Cloud numbers /
            // Instagram accounts a staff member can see (StaffAccountAccess).
            Route::middleware('permission:staff.manage')->group(function () {
                Route::get('/access/sections',         [StaffAccessController::class, 'sections'])->name('access.sections');
                Route::get('/{staff}/access',          [StaffAccessController::class, 'show'])->name('access.show');
                Route::put('/{staff}/access',          [StaffAccessController::class, 'update'])->name('access.update');
                Route::get('/account-access/options', [StaffAccountAccessController::class, 'options'])->name('account-access.options');
                Route::get('/{staff}/account-access',  [StaffAccountAccessController::class, 'show'])->name('account-access.show');
                Route::put('/{staff}/account-access',  [StaffAccountAccessController::class, 'update'])->name('account-access.update');

                // Profile extras: designations, document types, documents, designation / joining date / accessible users
                Route::get('/extras/designations',          [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'designations']);
                Route::post('/extras/designations',         [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'storeDesignation']);
                Route::delete('/extras/designations/{id}',  [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'destroyDesignation'])->whereNumber('id');
                Route::get('/extras/document-types',        [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'documentTypes']);
                Route::post('/extras/document-types',       [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'storeDocumentType']);
                Route::delete('/extras/document-types/{id}', [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'destroyDocumentType'])->whereNumber('id');
                Route::get('/{staff}/documents',            [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'documents'])->whereNumber('staff');
                Route::post('/{staff}/documents',           [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'uploadDocument'])->whereNumber('staff');
                Route::delete('/{staff}/documents/{id}',   [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'destroyDocument'])->whereNumber('staff')->whereNumber('id');
                Route::get('/{staff}/salary',    [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'salary'])->whereNumber('staff');
                Route::put('/{staff}/salary',    [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'updateSalary'])->whereNumber('staff');
                Route::get('/{staff}/targets',   [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'targets'])->whereNumber('staff');
                Route::put('/{staff}/targets',   [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'setTarget'])->whereNumber('staff');
                Route::delete('/{staff}/targets/{id}', [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'destroyTarget'])->whereNumber('staff')->whereNumber('id');
                Route::put('/{staff}/category-targets',  [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'setCategoryTarget'])->whereNumber('staff');
                Route::delete('/{staff}/category-targets/{id}', [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'destroyCategoryTarget'])->whereNumber('staff')->whereNumber('id');
                Route::get('/{staff}/personal',  [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'personal'])->whereNumber('staff');
                Route::put('/{staff}/personal',  [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'updatePersonal'])->whereNumber('staff');
                Route::get('/{staff}/leads',        [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'leadsSummary'])->whereNumber('staff');
                Route::get('/{staff}/performance',  [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'performance'])->whereNumber('staff');
                Route::get('/{staff}/activity',     [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'activity'])->whereNumber('staff');
                Route::get('/{staff}/overview',  [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'overview'])->whereNumber('staff');
                Route::get('/{staff}/extras',               [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'show'])->whereNumber('staff');
                Route::put('/{staff}/extras',               [\App\Modules\Staff\Http\Controllers\StaffExtrasController::class, 'update'])->whereNumber('staff');
            });
        });



        // ── Services & Pricing (company owner/admin → platform): the price list with a Request button ─────
        Route::middleware(['jwt.auth', 'company.active'])->group(function () {
            Route::get('service-catalog',   [\App\Http\Controllers\ServiceRequestController::class, 'catalog']);
            Route::get('service-requests',  [\App\Http\Controllers\ServiceRequestController::class, 'mine']);
            Route::post('service-requests', [\App\Http\Controllers\ServiceRequestController::class, 'store']);
        });

        // ── Customer reviews (after a lead is enrolled): the form, the share link, and the reviews list. Gated to the Leads module by its "reviews" prefix ──
        Route::prefix('reviews')->middleware(['jwt.auth', 'company.active'])->group(function () {
            $f = \App\Modules\Review\Http\Controllers\ReviewFormController::class;
            $r = \App\Modules\Review\Http\Controllers\ReviewRequestController::class;
            $l = \App\Modules\Review\Http\Controllers\ReviewListController::class;
            Route::get('form', [$f, 'show']);
            Route::put('form', [$f, 'update']);
            Route::get('leads/{lead}/request',  [$r, 'show'])->whereNumber('lead');
            Route::post('leads/{lead}/request', [$r, 'store'])->whereNumber('lead');
            Route::get('summary',      [$l, 'summary']);
            Route::get('not-reviewed', [$l, 'notReviewed']);
            Route::get('/',            [$l, 'index']);
        });

        // The customer's review page — no login; the unguessable link is the key and it works once.
        Route::prefix('public/review')->middleware('throttle:30,1')->group(function () {
            Route::get('{token}',  [\App\Modules\Review\Http\Controllers\PublicReviewController::class, 'show']);
            Route::post('{token}', [\App\Modules\Review\Http\Controllers\PublicReviewController::class, 'submit']);
        });

        // ── Support tickets (company → platform) ─────────────────────────────────
        Route::prefix('support-tickets')->name('support-tickets.')->middleware(['jwt.auth', 'company.active'])->group(function () {
            Route::middleware('permission:support_tickets.view')->group(function () {
                Route::get('meta',  [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'meta']);
                Route::get('/',     [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'index']);
                Route::get('/{id}', [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'show'])->whereNumber('id');
                Route::get('/{id}/attachments/{attachmentId}', [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'attachment']);
            });
            Route::middleware('permission:support_tickets.create')->group(function () {
                Route::post('/',             [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'store']);
                Route::post('/{id}/reply',   [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'reply']);
                Route::post('/{id}/close',   [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'close']);
                Route::post('/{id}/reopen',  [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'reopen']);
                Route::post('/{id}/rate',    [\App\Modules\Support\Http\Controllers\SupportTicketController::class, 'rate']);
            });
        });

        // ── Sales Tracker (CRM): monthly sales sheets built from an admin-chosen template ─────────────────
        Route::prefix('sales-tracker')->middleware(['jwt.auth', 'company.active'])->group(function () {
            Route::get('catalogue',            [\App\Modules\SalesTracker\Http\Controllers\TemplateController::class, 'catalogue']);
            Route::get('templates',            [\App\Modules\SalesTracker\Http\Controllers\TemplateController::class, 'index']);
            Route::post('templates',           [\App\Modules\SalesTracker\Http\Controllers\TemplateController::class, 'store']);
            Route::put('templates/{id}',       [\App\Modules\SalesTracker\Http\Controllers\TemplateController::class, 'update'])->whereNumber('id');
            Route::delete('templates/{id}',    [\App\Modules\SalesTracker\Http\Controllers\TemplateController::class, 'destroy'])->whereNumber('id');
            Route::post('templates/{id}/default', [\App\Modules\SalesTracker\Http\Controllers\TemplateController::class, 'makeDefault'])->whereNumber('id');
            Route::get('months/{month}',                    [\App\Modules\SalesTracker\Http\Controllers\SheetController::class, 'show']);
            Route::put('months/{month}/template',           [\App\Modules\SalesTracker\Http\Controllers\SheetController::class, 'chooseTemplate']);
            Route::post('months/{month}/update-template',   [\App\Modules\SalesTracker\Http\Controllers\SheetController::class, 'updateTemplate']);
            Route::put('months/{month}/targets/{userId}',   [\App\Modules\SalesTracker\Http\Controllers\SheetController::class, 'setTarget'])->whereNumber('userId');
            Route::get('google',                     [\App\Modules\SalesTracker\Http\Controllers\GoogleController::class, 'show']);
            Route::put('google',                     [\App\Modules\SalesTracker\Http\Controllers\GoogleController::class, 'update']);
            Route::post('months/{month}/resync',     [\App\Modules\SalesTracker\Http\Controllers\GoogleController::class, 'resync']);
            Route::get('months/{month}/entries',    [\App\Modules\SalesTracker\Http\Controllers\EntryController::class, 'index']);
            Route::post('months/{month}/entries',   [\App\Modules\SalesTracker\Http\Controllers\EntryController::class, 'store']);
            Route::put('entries/{id}',              [\App\Modules\SalesTracker\Http\Controllers\EntryController::class, 'update'])->whereNumber('id');
            Route::delete('entries/{id}',           [\App\Modules\SalesTracker\Http\Controllers\EntryController::class, 'destroy'])->whereNumber('id');
            Route::post('entries/{id}/verify',      [\App\Modules\SalesTracker\Http\Controllers\EntryController::class, 'verify'])->whereNumber('id');
            Route::post('entries/{id}/not-duplicate', [\App\Modules\SalesTracker\Http\Controllers\EntryController::class, 'notDuplicate'])->whereNumber('id');
        });

        // 'company.active'
        Route::prefix('analytics')->name('analytics.')->middleware(['jwt.auth',])->group(function () {
            Route::get('overview',  [AnalyticsController::class, 'overview'])->name('overview');
            Route::get('campaigns', [AnalyticsController::class, 'campaigns'])->name('campaigns');
            Route::get('flows',     [AnalyticsController::class, 'flows'])->name('flows');
            Route::get('staff',     [AnalyticsController::class, 'staff'])->name('staff');
            Route::get('wallet',    [AnalyticsController::class, 'wallet'])->name('wallet');
            Route::get('wa-cloud-home', [AnalyticsController::class, 'waCloudHome'])->name('wa-cloud-home');
            Route::get('leads-home', [AnalyticsController::class, 'leadsHome'])->name('leads-home');
            Route::get('sales-team', [AnalyticsController::class, 'salesTeam'])->name('sales-team');
            Route::get('campaigns-home', [AnalyticsController::class, 'campaignsHome'])->name('campaigns-home');
            Route::get('leads',     [AnalyticsController::class, 'leads'])->name('leads');
            Route::get('messages',  [AnalyticsController::class, 'messages'])->name('messages');
        });

        // NB: create/edit/delete/launch below all gate on 'campaigns.manage' — they used
        // to reference 'campaigns.create'/'campaigns.edit'/'campaigns.delete'/'campaigns.launch',
        // none of which were ever real Permission rows (same legacy-seeder leftover pattern
        // as the old 'staff.create'/'staff.edit'/'staff.delete'). Owner/admin still worked by
        // accident via a stale JSON leftover; team_lead — seeded fresh from the real catalogue
        // — has never actually been able to create, edit, delete, or launch a campaign despite
        // holding 'campaigns.manage', because that's not the key these routes checked.
        Route::prefix('campaigns')->name('campaigns.')->group(function () {

            Route::middleware('permission:campaigns.view')->group(function () {
                Route::get('/',              [CampaignController::class, 'index'])->name('index');
                Route::get('/background-queue', [CampaignController::class, 'backgroundQueue'])->name('background-queue');
                Route::get('/{campaign}',    [CampaignController::class, 'show'])->name('show');
                Route::get('/{campaign}/contacts', [CampaignContactController::class, 'index'])->name('contacts');
                Route::get('/{campaign}/stats',    [CampaignController::class, 'stats'])->name('stats');
            });

            Route::post('/', [CampaignController::class, 'store'])
                ->middleware(['permission:campaigns.manage', 'plan.limit:campaigns', 'plan.monthly_limit:campaigns_month'])->name('store');

            Route::put('/{campaign}', [CampaignController::class, 'update'])
                ->middleware('permission:campaigns.manage')->name('update');

            Route::delete('/{campaign}', [CampaignController::class, 'destroy'])
                ->middleware('permission:campaigns.manage')->name('destroy');

            Route::middleware('permission:campaigns.manage')->group(function () {
                Route::post('/test-send',               [CampaignController::class, 'testSend'])->name('test-send');
                Route::post('/retry',                   [CampaignController::class, 'retryContact'])->name('retry');
                Route::post('/{campaign}/launch',       [CampaignController::class, 'launch'])->name('launch');
                Route::post('/{campaign}/pause',        [CampaignController::class, 'pause'])->name('pause');
                Route::post('/{campaign}/resume',       [CampaignController::class, 'resume'])->name('resume');
                Route::post('/{campaign}/resend-failed', [CampaignController::class, 'resendFailed'])->name('resend-failed');
                Route::post('/{campaign}/auto-retry',   [CampaignController::class, 'autoRetry'])->name('auto-retry');
            });
        });

        Route::prefix('otp')->middleware('otp.auth')->group(function () {
            Route::post('send',   [OtpController::class, 'send'])->name('otp.send');
            Route::post('verify', [OtpController::class, 'verify'])->name('otp.verify');
        });

        Route::prefix('lead-categories')->name('lead-categories.')->group(function () {
            Route::get('/',           [LeadCategoryController::class, 'index'])->name('index');
            Route::post('/',          [LeadCategoryController::class, 'store'])->middleware('plan.limit:lead_categories')->name('store');
            // fixed paths first — otherwise POST /lead-categories/sync-from-nodes is matched by GET /{category} and answers 405
            Route::post('/reorder',         [LeadCategoryController::class, 'reorder'])->name('reorder');
            Route::post('/assign',          [LeadCategoryController::class, 'assignLead'])->name('assign');
            Route::post('/sync-from-nodes', [LeadCategoryController::class, 'syncFromNodes'])->name('sync-from-nodes');
            Route::get('/{category}', [LeadCategoryController::class, 'show'])->name('show');
            Route::get('/{category}/contacts',            [LeadCategoryController::class, 'contacts'])->name('contacts');
            Route::post('/{category}/contacts',           [LeadCategoryController::class, 'addContacts'])->name('contacts.add');
            Route::get('/{category}/flow-hits',           [\App\Modules\Lead\Http\Controllers\LeadCategoryFlowController::class, 'index'])->name('flow-hits');
            Route::post('/{category}/assign-leads',       [\App\Modules\Lead\Http\Controllers\LeadCategoryFlowController::class, 'assign'])->middleware('permission:leads.manage')->name('assign-leads');
            Route::post('/{category}/flow-hits/convert',  [\App\Modules\Lead\Http\Controllers\LeadCategoryFlowController::class, 'convert'])->name('flow-hits.convert');
            Route::delete('/{category}/contacts/{contact}', [LeadCategoryController::class, 'removeContact'])->name('contacts.remove');
            Route::put('/{category}', [LeadCategoryController::class, 'update'])->name('update');
            Route::delete('/{category}', [LeadCategoryController::class, 'destroy'])->name('destroy');
        });

        Route::middleware('permission:inbox.view')->group(function () {
            Route::get('conversations', [ConversationController::class, 'index']);
            Route::get('conversations/contact/{contact}', [ConversationController::class, 'forContact']);
            Route::get('conversations/{id}/messages', [ConversationController::class, 'messages']);
            Route::put('conversations/{id}/star', [ConversationController::class, 'star']);
        });
        Route::middleware('permission:inbox.manage')->group(function () {
            Route::post('conversations/{id}/close', [ConversationController::class, 'close']);
            Route::post('conversations/{id}/reopen', [ConversationController::class, 'reopen']);
            Route::post('conversations/new', [ConversationController::class, 'startChat']);
            Route::post('conversations/{id}/claim', [ConversationController::class, 'claim']);
            Route::post('conversations/{id}/release', [ConversationController::class, 'release']);
            Route::post('conversations/{id}/messages', [ConversationController::class, 'send']);
            Route::post('conversations/{id}/media', [ConversationController::class, 'sendMedia']);
            Route::post('conversations/{id}/messages/{messageId}/react', [ConversationController::class, 'react'])->whereNumber(['id', 'messageId']);
        });

        Route::prefix('survey-forms')->group(function () {
            Route::post('/seed-samples',    [\App\Http\Controllers\SampleDataController::class, 'surveyForms']);
            Route::get('/',                 [SurveyFormController::class, 'index']);
            Route::post('/',                [SurveyFormController::class, 'store'])->middleware('plan.limit:surveys');
            Route::get('/{id}',             [SurveyFormController::class, 'show']);
            Route::put('/{id}',             [SurveyFormController::class, 'update']);
            Route::delete('/{id}',          [SurveyFormController::class, 'destroy']);
            Route::post('/{id}/duplicate',  [SurveyFormController::class, 'duplicate']);
            Route::post('/{id}/publish-flow', [SurveyFormController::class, 'publishFlow']);
            Route::get('/{id}/analytics',   [SurveyFormController::class, 'analytics']);
            Route::get('/{id}/responses',   [SurveyFormController::class, 'responses']);
            Route::get('/{id}/responses/export',   [SurveyFormController::class, 'exportResponses']);
            Route::post('/{id}/responses/to-label', [SurveyFormController::class, 'responsesToLabel']);
            Route::post('/{id}/responses/to-leads', [SurveyFormController::class, 'responsesToLeads']);
        });



        // ── The signed-in person's own notification inbox (the bell, web + app) ──
        Route::prefix('notifications')->middleware(['company.active'])->group(function () {
            Route::get('/',             [\App\Http\Controllers\UserNotificationController::class, 'index']);
            Route::get('unread-count',  [\App\Http\Controllers\UserNotificationController::class, 'unreadCount']);
            Route::get('tones',         fn () => response()->json(['data' => \App\Support\NotificationTone::all()]));   // which sound each kind plays (files in public/tones)
            Route::post('read',         [\App\Http\Controllers\UserNotificationController::class, 'read']);
            Route::post('clear',        [\App\Http\Controllers\UserNotificationController::class, 'clear']);
        });

        // ── Company admin: who receives each company-wide notification (push + bell) + a test that reaches only them ──
        Route::prefix('company-notifications')->middleware(['company.active', 'permission:settings.manage', 'company.wide'])->group(function () {
            $c = \App\Http\Controllers\CompanyNotificationController::class;
            Route::get('/',              [$c, 'index']);
            Route::put('{type}',         [$c, 'update']);
            Route::post('{type}/test',   [$c, 'test']);
        });

        // ── Notification preferences (mobile app + web, self-service) ─────────
        Route::prefix('notification-preferences')->middleware(['company.active'])->group(function () {
            Route::get('me', [\App\Http\Controllers\NotificationPreferenceController::class, 'me']);
            Route::put('me', [\App\Http\Controllers\NotificationPreferenceController::class, 'update']);
            Route::get('devices', [\App\Http\Controllers\NotificationPreferenceController::class, 'devices']);
            Route::put('devices/{id}', [\App\Http\Controllers\NotificationPreferenceController::class, 'updateDevice'])->whereNumber('id');
            Route::delete('devices/{id}', [\App\Http\Controllers\NotificationPreferenceController::class, 'removeDevice'])->whereNumber('id');
        });

        // ── Team chat (internal 1:1 + groups; mobile "Chats" tab) ────────────
        Route::prefix('team-chat')->middleware(['company.active', 'permission:team_chat.view'])->group(function () {
            $c = \App\Modules\TeamChat\Http\Controllers\TeamChatController::class;
            Route::get('users',                          [$c, 'users']);
            Route::get('mentions',                       [$c, 'mentions']);
            Route::get('search',                         [$c, 'search']);
            Route::get('chats',                          [$c, 'chats']);
            Route::post('chats',                         [$c, 'create']);
            Route::get('chats/{id}',                     [$c, 'show']);
            Route::patch('chats/{id}',                   [$c, 'update']);
            Route::delete('chats/{id}',                  [$c, 'destroy']);
            Route::post('chats/{id}/clear',              [$c, 'clear']);   // clear chat — for me only
            Route::get('recycle',                        [$c, 'recycle']);         // what can still be brought back (30 days)
            Route::post('chats/{id}/restore-mine',       [$c, 'restoreMine']);     // bring back what I deleted / cleared for myself
            Route::post('recycle/{id}/restore',          [$c, 'restoreChat']);     // bring back a conversation deleted for everyone
            Route::post('chats/{id}/hide',               [$c, 'hide']);    // delete conversation — for me only
            Route::post('chats/{id}/members',            [$c, 'addMembers']);
            Route::delete('chats/{id}/members/{userId}', [$c, 'removeMember']);
            Route::post('chats/{id}/members/{userId}/role', [$c, 'setRole']);
            Route::post('chats/{id}/mute',               [$c, 'mute']);
            Route::post('chats/{id}/avatar',             [$c, 'avatar']);
            Route::get('chats/{id}/media',               [$c, 'media']);
            Route::post('chats/{id}/read',               [$c, 'read']);
            Route::post('chats/{id}/delivered',          [$c, 'delivered']);
            Route::get('chats/{id}/messages',            [$c, 'messages']);
            Route::get('chats/{id}/messages-by-ids',     [$c, 'byIds']);
            Route::post('chats/{id}/messages',           [$c, 'send']);
            Route::patch('messages/{mid}',               [$c, 'edit']);
            Route::delete('messages/{mid}',              [$c, 'deleteMessage']);
            Route::post('messages/{mid}/react',          [$c, 'react']);
            Route::post('messages/{mid}/forward',        [$c, 'forward']);
            Route::get('messages/{mid}/info',            [$c, 'info']);
            Route::post('messages/{mid}/star',           [$c, 'star']);
            Route::post('messages/{mid}/pin',            [$c, 'pin']);
            Route::get('messages/{mid}/reactions',       [$c, 'reactions']);
            Route::get('starred',                        [$c, 'starred']);
            Route::get('chats/{id}/pins',                [$c, 'pins']);
            Route::get('messages/{mid}/original',        [$c, 'original']);
            Route::post('messages/{mid}/report',         [$c, 'report']);
            // Company moderation (owner / staff managers): reports + every group, including ones they have left
            Route::get('admin/reports',                  [$c, 'reports']);
            Route::post('admin/reports/{id}/resolve',    [$c, 'resolveReport']);
            Route::get('admin/storage',                  [$c, 'adminStorage']);
            Route::get('admin/chats',                    [$c, 'adminChats']);
            Route::get('admin/chats/{id}/messages',      [$c, 'adminMessages']);
            Route::get('admin/groups',                   [$c, 'adminGroups']);
            Route::get('admin/groups/{id}',              [$c, 'adminGroup']);
            Route::delete('admin/groups/{id}/members/{userId}', [$c, 'adminRemoveMember']);
            Route::delete('admin/groups/{id}',           [$c, 'adminDeleteGroup']);
            Route::delete('admin/chats/{id}',            [$c, 'adminDeleteGroup']);
        });

        // ── HR — Attendance / Breaks / Leave (mobile app + web) ──────────────
        Route::prefix('hr')->middleware(['company.active'])->group(function () {
            // Self service — every staff member manages their own attendance/leave, no permission needed.
            Route::get('attendance/me',          [AttendanceController::class, 'me']);
            Route::get('attendance/me/history',  [AttendanceController::class, 'myHistory']);
            Route::post('attendance/late-note',  [AttendanceController::class, 'addLateNote']);
            Route::post('attendance/gate/dismiss', [AttendanceController::class, 'dismissGate']);
            Route::post('attendance/clock-in',   [AttendanceController::class, 'clockIn']);
            Route::post('attendance/clock-out',  [AttendanceController::class, 'clockOut']);
            Route::post('attendance/break/start', [AttendanceController::class, 'breakStart']);
            Route::post('attendance/break/end',  [AttendanceController::class, 'breakEnd']);
            // Dry run (no DB write) — lets the app ask for a late/radius reason
            // before the real punch instead of reacting to a failed one.
            Route::post('attendance/precheck',   [AttendanceController::class, 'precheck']);
            // Per-day status for a month (present/absent/on_leave/half_day/weekly_off/upcoming) —
            // powers the mobile Attendance screen's calendar strip + month tile counts.
            Route::get('attendance/me/calendar', [AttendanceController::class, 'myCalendar']);
            // "I accidentally clocked out" — one clock-in/out per day is enforced everywhere
            // else, so this is the only door back in, and it always needs a manager's approval.
            Route::post('attendance/request-reopen', [AttendanceController::class, 'requestReopen']);
            Route::post('attendance/regularize', [AttendanceController::class, 'regularize']);
            Route::get('attendance/regularizations', [AttendanceController::class, 'regularizations']);   // mine; ?scope=team for approvers
            Route::post('attendance/regularizations/{id}/review', [AttendanceController::class, 'reviewRegularization'])->middleware('permission:hr.manage,hr.attendance.edit');

            // Home screen aggregate (mobile app + web) — attendance + sales target + streak +
            // rank + leads/pipeline/follow-ups/tasks in one round trip. Self-scoped.
            Route::get('dashboard/me', [\App\Modules\Hr\Http\Controllers\DashboardController::class, 'me']);
            Route::get('earnings/me', [\App\Modules\Hr\Http\Controllers\SalesStaffDashboardController::class, 'earnings']);   // my incentives, read-only
            Route::get('day-report',  [\App\Modules\Hr\Http\Controllers\DayReportController::class, 'mine']);
            Route::post('day-report', [\App\Modules\Hr\Http\Controllers\DayReportController::class, 'submit']);
            Route::get('team-day',    [\App\Modules\Hr\Http\Controllers\DayReportController::class, 'overview']);
            Route::get('leave-balances', [\App\Modules\Hr\Http\Controllers\LeaveBalanceController::class, 'show']);   // allowance / used / left per person and leave type
            Route::get('loans',            [\App\Modules\Hr\Http\Controllers\HrLoanController::class, 'index']);
            Route::post('loans',           [\App\Modules\Hr\Http\Controllers\HrLoanController::class, 'store']);
            Route::patch('loans/{id}',     [\App\Modules\Hr\Http\Controllers\HrLoanController::class, 'update'])->whereNumber('id');
            Route::delete('loans/{id}',    [\App\Modules\Hr\Http\Controllers\HrLoanController::class, 'destroy'])->whereNumber('id');
            Route::get('goals',            [\App\Modules\Hr\Http\Controllers\HrGoalController::class, 'index']);
            Route::post('goals',           [\App\Modules\Hr\Http\Controllers\HrGoalController::class, 'store']);
            Route::patch('goals/{id}',     [\App\Modules\Hr\Http\Controllers\HrGoalController::class, 'update'])->whereNumber('id');
            Route::delete('goals/{id}',    [\App\Modules\Hr\Http\Controllers\HrGoalController::class, 'destroy'])->whereNumber('id');
            Route::get('checklists',       [\App\Modules\Hr\Http\Controllers\HrChecklistController::class, 'index']);
            Route::post('checklists',      [\App\Modules\Hr\Http\Controllers\HrChecklistController::class, 'store']);
            Route::patch('checklists/{id}', [\App\Modules\Hr\Http\Controllers\HrChecklistController::class, 'update'])->whereNumber('id');
            Route::delete('checklists/{id}', [\App\Modules\Hr\Http\Controllers\HrChecklistController::class, 'destroy'])->whereNumber('id');
            Route::get('employees/{id}',   [\App\Modules\Hr\Http\Controllers\EmployeeProfileController::class, 'show'])->whereNumber('id');
            Route::patch('employees/{id}', [\App\Modules\Hr\Http\Controllers\EmployeeProfileController::class, 'update'])->whereNumber('id');
            Route::get('payroll/runs/{id}/statutory', [\App\Modules\Hr\Http\Controllers\StatutoryReportController::class, 'show'])->whereNumber('id');
            Route::get('payroll/runs/{id}/ecr',       [\App\Modules\Hr\Http\Controllers\StatutoryReportController::class, 'ecr'])->whereNumber('id');
            Route::get('payroll/runs/{id}/esi',       [\App\Modules\Hr\Http\Controllers\StatutoryReportController::class, 'esi'])->whereNumber('id');
            Route::post('checklists/{id}/settlement', [\App\Modules\Hr\Http\Controllers\HrChecklistController::class, 'settlement'])->whereNumber('id');
            Route::get('overview',    [\App\Modules\Hr\Http\Controllers\HrOverviewController::class, 'show']);   // HR Home in one call
            Route::get('reports', [\App\Modules\Hr\Http\Controllers\HrReportsController::class, 'catalog']);   // HR Reports hub: the catalog …
            Route::get('reports/{key}', [\App\Modules\Hr\Http\Controllers\HrReportsController::class, 'show'])->where('key', '[a-z-]+');   // … and one report (self-scoped unless HR)
            Route::get('staff-insights', [\App\Modules\Hr\Http\Controllers\HrStaffInsightsController::class, 'show']);   // staff-wise HR block on the HR dashboard (self-scoped unless HR)
            Route::get('day-reports', [\App\Modules\Hr\Http\Controllers\DayReportController::class, 'team']);
            Route::get('day-summary', [\App\Modules\Hr\Http\Controllers\DayReportController::class, 'hrSummary']);   // the HR (attendance) day report
            Route::get('my-day', [\App\Modules\Hr\Http\Controllers\SalesStaffDashboardController::class, 'myDay']);   // overdue + today + tomorrow in one list
            Route::get('dashboard/sales-me', [\App\Modules\Hr\Http\Controllers\SalesStaffDashboardController::class, 'me']);   // a sales person's own overview

            // My documents (ID proof, certificates…) — self service
            Route::get('documents/me',          [\App\Modules\Hr\Http\Controllers\StaffDocumentController::class, 'index']);
            Route::post('documents/me',         [\App\Modules\Hr\Http\Controllers\StaffDocumentController::class, 'store']);
            Route::delete('documents/me/{id}',  [\App\Modules\Hr\Http\Controllers\StaffDocumentController::class, 'destroy'])->whereNumber('id');
            Route::get('dashboard', [\App\Modules\Analytics\Http\Controllers\SectionDashboardController::class, 'hr']);   // HR section dashboard

            // Sales activity — daily / monthly calls, follow-ups and conversions vs targets (team leader+ sees everyone; anyone sees themselves)
            Route::get('sales-activity/me',            [\App\Modules\Hr\Http\Controllers\SalesActivityController::class, 'me']);
            Route::get('sales-activity/team',          [\App\Modules\Hr\Http\Controllers\SalesActivityController::class, 'team']);
            Route::get('sales-activity/staff/{id}',    [\App\Modules\Hr\Http\Controllers\SalesActivityController::class, 'staff'])->whereNumber('id');
            Route::get('sales-activity/targets',       [\App\Modules\Hr\Http\Controllers\SalesActivityController::class, 'targets']);
            Route::put('sales-activity/targets',       [\App\Modules\Hr\Http\Controllers\SalesActivityController::class, 'saveTargets']);
            Route::delete('sales-activity/targets/{userId}', [\App\Modules\Hr\Http\Controllers\SalesActivityController::class, 'resetTargets'])->whereNumber('userId');

            // Target screen — own progress, weekly breakdown, remaining/days-left + team standing.
            Route::get('sales/me', [\App\Modules\Hr\Http\Controllers\SalesController::class, 'me']);

            // Payroll — the caller's own released payslips (drafts stay admin-only).
            Route::get('payroll/me',         [PayrollController::class, 'me']);
            Route::get('payroll/me/history', [PayrollController::class, 'meHistory']);

            // Team / admin — route middleware now mirrors each controller's own in-controller
            // OR-check exactly (previously enforced only in PHP, with no route middleware at all).
            Route::middleware('permission:hr.manage,hr.attendance.view_all,staff.view')->group(function () {
                Route::get('staff-options',          \App\Modules\Hr\Http\Controllers\StaffOptionsController::class);   // names only — HR pickers work without staff.view
                Route::get('attendance',             [AttendanceController::class, 'index']);
                Route::get('attendance/payroll',     [AttendanceController::class, 'payroll']);
                Route::post('attendance',            [AttendanceController::class, 'storeEntry'])
                    ->middleware('permission:hr.manage,hr.attendance.edit');
                Route::patch('attendance/{id}',      [AttendanceController::class, 'update'])
                    ->middleware('permission:hr.manage,hr.attendance.edit');
                Route::delete('attendance/{id}',     [AttendanceController::class, 'destroy'])->whereNumber('id')
                    ->middleware('permission:hr.manage,hr.attendance.edit');
                Route::get('attendance/export',      [AttendanceController::class, 'export']);
                Route::get('attendance/register',    [AttendanceController::class, 'register']);
                Route::post('attendance/import',     [AttendanceController::class, 'importCsv'])
                    ->middleware('permission:hr.manage,hr.attendance.edit');
                Route::get('attendance/overtime',    [AttendanceController::class, 'overtimeList']);
                Route::get('attendance/reopen-requests', [AttendanceController::class, 'reopenRequests']);
                Route::post('attendance/{id}/reopen', [AttendanceController::class, 'reviewReopen']);
            });
            Route::post('attendance/overtime/bulk', [AttendanceController::class, 'bulkOvertime'])
                ->middleware('permission:hr.leave.approve,hr.manage');
            Route::post('attendance/{id}/overtime', [AttendanceController::class, 'reviewOvertime'])
                ->middleware('permission:hr.leave.approve,hr.manage');

            // Incentives
            Route::middleware('permission:hr.manage,hr.leave.approve')->group(function () {
                Route::get('incentive-categories',   [IncentiveController::class, 'categories']);
                Route::get('incentive-rules',        [IncentiveController::class, 'rules']);
                Route::post('incentive-rules',       [IncentiveController::class, 'storeRule']);
                Route::patch('incentive-rules/{id}', [IncentiveController::class, 'updateRule']);
                Route::delete('incentive-rules/{id}', [IncentiveController::class, 'destroyRule']);
                Route::get('incentives',             [IncentiveController::class, 'index']);
                Route::post('incentives',            [IncentiveController::class, 'store']);
                Route::patch('incentives/{id}',      [IncentiveController::class, 'update']);
                Route::delete('incentives/{id}',     [IncentiveController::class, 'destroy']);

                // Payroll
                Route::get('payroll/runs',              [PayrollController::class, 'runs']);
                Route::post('payroll/runs',             [PayrollController::class, 'generate']);
                Route::post('payroll/runs/supplementary', [PayrollController::class, 'supplementary']);
                Route::get('payroll/runs/{id}',         [PayrollController::class, 'show']);
                Route::patch('payroll/runs/{id}',       [PayrollController::class, 'updateRun'])->whereNumber('id');
                Route::delete('payroll/runs/{id}',      [PayrollController::class, 'destroyRun'])->whereNumber('id');
                Route::post('payroll/runs/{id}/reopen', [PayrollController::class, 'reopen'])->whereNumber('id');
                Route::get('payroll/runs/{id}/report',  [PayrollController::class, 'report']);
                Route::get('payroll/runs/{id}/compare-accounts', [PayrollController::class, 'compareAccounts'])->whereNumber('id');
                Route::post('payroll/runs/{id}/review', [PayrollController::class, 'review'])->whereNumber('id');
                Route::post('payroll/runs/{id}/release', [PayrollController::class, 'release']);
                Route::patch('payroll/items/{id}',      [PayrollController::class, 'updateItem']);
            });

            // Sales — catalog item sold / admission taken → auto-posts an incentive
            Route::middleware('permission:hr.manage,leads.view_all')->group(function () {
                Route::get('sales',          [\App\Modules\Hr\Http\Controllers\SalesController::class, 'index']);
                Route::get('sales/summary',  [\App\Modules\Hr\Http\Controllers\SalesController::class, 'summary']);
                Route::get('sales/targets',  [\App\Modules\Hr\Http\Controllers\SalesController::class, 'targetsIndex']);
                Route::put('sales/targets',  [\App\Modules\Hr\Http\Controllers\SalesController::class, 'targetsSave']);
                Route::delete('sales/targets', [\App\Modules\Hr\Http\Controllers\SalesController::class, 'targetsClear']);
                Route::post('sales',         [\App\Modules\Hr\Http\Controllers\SalesController::class, 'store']);
                Route::patch('sales/{id}',   [\App\Modules\Hr\Http\Controllers\SalesController::class, 'update'])->whereNumber('id');
                Route::delete('sales/{id}',  [\App\Modules\Hr\Http\Controllers\SalesController::class, 'destroy']);
            });

            // Leave — types/index/store/cancel are self-service; review is the manage action.
            // Work from home — self service to ask; approvers (same permission as leave) decide
            Route::get('wfh',                [\App\Modules\Hr\Http\Controllers\WfhController::class, 'index']);
            Route::get('wfh/summary',        [\App\Modules\Hr\Http\Controllers\WfhController::class, 'summary']);
            Route::post('wfh',               [\App\Modules\Hr\Http\Controllers\WfhController::class, 'store']);
            Route::post('wfh/{id}/cancel',   [\App\Modules\Hr\Http\Controllers\WfhController::class, 'cancel'])->whereNumber('id');
            Route::post('wfh/{id}/review',   [\App\Modules\Hr\Http\Controllers\WfhController::class, 'review'])->whereNumber('id');
            Route::get('leave/types',   [LeaveController::class, 'types']);
            Route::get('leave/calendar', [LeaveController::class, 'calendar']);
            Route::get('leave/encashments', [LeaveController::class, 'encashments']);
            Route::post('leave/encashments', [LeaveController::class, 'requestEncashment']);
            Route::post('leave/encashments/{id}/review', [LeaveController::class, 'reviewEncashment'])->middleware('permission:hr.leave.approve,hr.manage');
            Route::get('comp-off', [LeaveController::class, 'compOffs']);
            Route::post('comp-off', [LeaveController::class, 'requestCompOff']);
            Route::post('comp-off/{id}/review', [LeaveController::class, 'reviewCompOff'])->middleware('permission:hr.leave.approve,hr.manage');
            Route::get('leave',         [LeaveController::class, 'index']);
            Route::post('leave',        [LeaveController::class, 'store']);
            Route::post('leave/{id}/cancel', [LeaveController::class, 'cancel']);
            Route::post('leave/{id}/review', [LeaveController::class, 'review'])
                ->middleware('permission:hr.leave.approve,hr.manage');

            // Config
            Route::middleware('permission:hr.manage,staff.manage')->group(function () {
                Route::get('settings',      [HrConfigController::class, 'showSettings']);
                Route::put('settings',      [HrConfigController::class, 'updateSettings']);
                Route::get('shifts',        [HrConfigController::class, 'shifts']);
                Route::post('shifts',       [HrConfigController::class, 'storeShift']);
                Route::patch('shifts/{id}', [HrConfigController::class, 'updateShift'])->whereNumber('id');
                Route::delete('shifts/{id}', [HrConfigController::class, 'destroyShift'])->whereNumber('id');
                Route::get('break-types',   [HrConfigController::class, 'breakTypes']);
                Route::post('break-types',  [HrConfigController::class, 'storeBreakType']);
                Route::patch('break-types/{id}',  [HrConfigController::class, 'updateBreakType']);
                Route::delete('break-types/{id}', [HrConfigController::class, 'destroyBreakType']);
                Route::get('leave-types',   [HrConfigController::class, 'leaveTypes']);
                Route::post('leave-types',  [HrConfigController::class, 'storeLeaveType']);
                Route::patch('leave-types/{id}',  [HrConfigController::class, 'updateLeaveType']);
                Route::delete('leave-types/{id}', [HrConfigController::class, 'destroyLeaveType']);
                Route::get('staff-profiles',          [HrConfigController::class, 'staffProfiles']);
                Route::put('staff-profiles/{userId}', [HrConfigController::class, 'updateStaffProfile']);
            });
        });

        // ── Advanced CRM — Deals / Tasks / Segments ──────────────────────────
        // Tasks module — its own URL prefix so the Tasks plan feature is gated separately from CRM (same controller as crm/tasks, which stays for the To-do page and sticky notes).
        Route::prefix('tasks')->middleware(['company.active'])->group(function () {
            // Calendar / appointments live in the Tasks section too (same controller as crm/calendar-events).
            Route::get('calendar-events',                [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'index']);
            Route::post('calendar-events',               [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'store'])->middleware('plan.feature:calendar');
            Route::patch('calendar-events/{id}',         [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'update']);
            Route::post('calendar-events/{id}/complete', [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'complete']);
            Route::post('calendar-events/{id}/no-show',  [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'noShow']);
            Route::delete('calendar-events/{id}',        [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'destroy']);
            // Routine tasks (templates → each person's daily tasks); the controller limits them to admins / team leads
            Route::get('templates',              [\App\Modules\Crm\Http\Controllers\TaskTemplateController::class, 'index'])->middleware('permission:tasks.view,contacts.view,leads.view');
            Route::post('templates',             [\App\Modules\Crm\Http\Controllers\TaskTemplateController::class, 'store'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::post('templates/run',         [\App\Modules\Crm\Http\Controllers\TaskTemplateController::class, 'run'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::put('templates/{id}',         [\App\Modules\Crm\Http\Controllers\TaskTemplateController::class, 'update'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::post('templates/{id}/toggle', [\App\Modules\Crm\Http\Controllers\TaskTemplateController::class, 'toggle'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::delete('templates/{id}',      [\App\Modules\Crm\Http\Controllers\TaskTemplateController::class, 'destroy'])->middleware('permission:tasks.delete,contacts.view,leads.view');
            Route::get('dashboard',      [\App\Modules\Analytics\Http\Controllers\SectionDashboardController::class, 'tasks'])->middleware('permission:tasks.view,contacts.view,leads.view');   // before the {id} routes
            Route::get('/',              [TaskController::class, 'index'])->middleware('permission:tasks.view,contacts.view,leads.view');
            Route::post('/',             [TaskController::class, 'store'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::post('bulk',          [TaskController::class, 'bulk'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::patch('{id}',         [TaskController::class, 'update'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::post('{id}/toggle',   [TaskController::class, 'toggle'])->middleware('permission:tasks.manage,contacts.view,leads.view');
            Route::delete('{id}',        [TaskController::class, 'destroy'])->middleware('permission:tasks.delete,contacts.view,leads.view');   // the controller only lets the creator / a monitor delete
        });

        Route::prefix('crm')->middleware(['company.active'])->group(function () {
            Route::get('dashboard', [\App\Modules\Analytics\Http\Controllers\SectionDashboardController::class, 'crm'])->middleware('permission:contacts.view');   // before any {id} route
            Route::middleware(['permission:contacts.view', 'company.wide'])->group(function () {   // the Deals board is the company's pipeline, not one person's — managers / admins only
                Route::post('deals/sample',      [DealController::class, 'addSample']);      // before deals/{id}
                Route::delete('deals/sample',    [DealController::class, 'removeSample']);
                Route::get('deals/board',        [DealController::class, 'board']);
                Route::get('deals',              [DealController::class, 'index']);
                Route::post('deals',             [DealController::class, 'store']);
                Route::get('deals/{id}',         [DealController::class, 'show']);
                Route::patch('deals/{id}',       [DealController::class, 'update']);
                Route::patch('deals/{id}/stage', [DealController::class, 'moveStage']);
                Route::delete('deals/{id}',      [DealController::class, 'destroy']);
            });

            Route::get('tasks',              [TaskController::class, 'index']);
            Route::post('tasks',             [TaskController::class, 'store']);
            Route::patch('tasks/{id}',       [TaskController::class, 'update']);
            Route::post('tasks/{id}/toggle', [TaskController::class, 'toggle']);
            Route::delete('tasks/{id}',      [TaskController::class, 'destroy']);

            // Appointments / followups — mirrors to Google Calendar when connected (see
            // /google integration below), but booking itself never requires that connection.
            Route::get('calendar-events',                [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'index']);
            Route::post('calendar-events',                [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'store'])->middleware('plan.feature:calendar');
            Route::patch('calendar-events/{id}',          [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'update']);
            Route::post('calendar-events/{id}/complete',  [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'complete']);
            Route::post('calendar-events/{id}/no-show',   [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'noShow']);
            Route::delete('calendar-events/{id}',         [\App\Modules\Calendar\Http\Controllers\CalendarController::class, 'destroy']);

            Route::middleware('permission:contacts.view')->group(function () {
                Route::post('segments/sample',   [SegmentController::class, 'addSample']);   // before segments/{id}
                Route::delete('segments/sample', [SegmentController::class, 'removeSample']);
                Route::get('segments',           [SegmentController::class, 'index']);
                Route::post('segments',          [SegmentController::class, 'store']);
                Route::post('segments/preview',  [SegmentController::class, 'preview']);
                Route::patch('segments/{id}',    [SegmentController::class, 'update']);
                Route::delete('segments/{id}',   [SegmentController::class, 'destroy']);
            });
        });

        // Installments — the follow-up page, payments, and HR's rules / corrections. Access is decided inside the controller (HR vs. who is set to follow up).
        Route::prefix('installments')->group(function () {
            Route::get('/',                      [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'index']);
            Route::post('/bulk-assign',          [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'bulkAssign']);
            Route::get('/settings',              [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'settings']);
            Route::put('/settings',              [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'saveSettings']);
            Route::post('/{id}/pay',             [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'pay'])->whereNumber('id');
            Route::post('/{id}/followup',        [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'followup'])->whereNumber('id');
            Route::patch('/{id}',                [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'edit'])->whereNumber('id');
            Route::post('/{id}/waive',           [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'waive'])->whereNumber('id');
            Route::post('/payments/{paymentId}/reverse', [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'reverse'])->whereNumber('paymentId');
        });

        Route::prefix('leads')->name('leads.')->group(function () {

            // Reads — every action below requires at least leads.view (previously ungated).
            Route::get('/dashboard',  [\App\Modules\Analytics\Http\Controllers\SectionDashboardController::class, 'leads'])->middleware('permission:leads.view');   // Leads section dashboard
            Route::post('/call-sync', \App\Modules\Lead\Http\Controllers\CallSyncController::class)->middleware('permission:leads.view');
            Route::get('/visits/route',             [\App\Modules\Lead\Http\Controllers\LeadVisitController::class, 'route'])->middleware('permission:leads.view');
            Route::post('/{lead}/visits',           [\App\Modules\Lead\Http\Controllers\LeadVisitController::class, 'store'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::get('/quick-messages',           [\App\Modules\Lead\Http\Controllers\QuickMessageController::class, 'index'])->middleware('permission:leads.view');
            Route::post('/quick-messages',          [\App\Modules\Lead\Http\Controllers\QuickMessageController::class, 'store'])->middleware('permission:leads.view');
            Route::put('/quick-messages/{id}',      [\App\Modules\Lead\Http\Controllers\QuickMessageController::class, 'update'])->middleware('permission:leads.view')->whereNumber('id');
            Route::delete('/quick-messages/{id}',   [\App\Modules\Lead\Http\Controllers\QuickMessageController::class, 'destroy'])->middleware('permission:leads.view')->whereNumber('id');
            Route::post('/{lead}/voice-notes',            [\App\Modules\Lead\Http\Controllers\LeadVoiceNoteController::class, 'store'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::get('/{lead}/voice-notes/{event}',    [\App\Modules\Lead\Http\Controllers\LeadVoiceNoteController::class, 'show'])->middleware('permission:leads.view')->whereNumber(['lead', 'event']);
            Route::get('/staff-options',            [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'staffOptions'])->middleware('permission:leads.view');
            Route::get('/switch-targets',           [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'targets'])->middleware('permission:leads.view');
            Route::get('/switch-requests',          [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'index'])->middleware('permission:leads.view');
            Route::post('/switch-requests',         [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'store'])->middleware('permission:leads.view');
            Route::post('/switch-requests/{id}/review', [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'review'])->middleware('permission:leads.manage');
            Route::delete('/switch-requests/{id}',  [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'cancel'])->middleware('permission:leads.view');
            Route::post('/rebalance',               [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'rebalance'])->middleware('permission:leads.manage');
            Route::post('/hand-over',               [\App\Modules\Lead\Http\Controllers\LeadSwitchRequestController::class, 'handOver'])->middleware('permission:leads.manage');
            Route::get('/follow-up-cover',          [\App\Modules\Lead\Http\Controllers\FollowUpCoverController::class, 'index'])->middleware('permission:leads.manage');
            Route::get('/rules',                    [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'rulesShow'])->middleware('permission:leads.view');
            Route::put('/rules',                    [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'rulesUpdate'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/deleted/verify',          [LeadController::class, 'verifyDeleted'])->middleware('permission:leads.verify');
            Route::get('/wa-reply',                 [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'waReplyShow'])->middleware('permission:leads.view');
            Route::put('/wa-reply',                 [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'waReplyUpdate'])->middleware('permission:leads.manage');
            Route::get('/contact-actions',          [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'show'])->middleware('permission:leads.view');
            Route::get('/ignored-numbers',          [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'ignoredIndex'])->middleware('permission:leads.view');
            Route::post('/ignored-numbers',         [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'ignoredStore'])->middleware('permission:leads.manage');
            Route::put('/ignored-numbers/{id}',     [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'ignoredUpdate'])->middleware('permission:leads.manage')->whereNumber('id');
            Route::delete('/ignored-numbers/{id}',  [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'ignoredDestroy'])->middleware('permission:leads.manage')->whereNumber('id');
            Route::put('/contact-actions',          [\App\Modules\Lead\Http\Controllers\LeadContactActionsController::class, 'update'])->middleware('permission:leads.manage');
            Route::post('/follow-up-cover/switch',  [\App\Modules\Lead\Http\Controllers\FollowUpCoverController::class, 'switch'])->middleware(['permission:leads.manage', 'company.wide']);
            // temporary cover (with recall) and permanent transfers — fixed paths before any /{lead} route
            Route::get('/admissions/team',          [\App\Modules\Lead\Http\Controllers\AdmissionSummaryController::class, 'team'])->middleware('permission:leads.view');
            Route::get('/temporary-assignments', [\App\Modules\Lead\Http\Controllers\CoverRequestController::class, 'index'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/cover-requests/{id}/approve', [\App\Modules\Lead\Http\Controllers\CoverRequestController::class, 'approve'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/cover-requests/{id}/reject', [\App\Modules\Lead\Http\Controllers\CoverRequestController::class, 'reject'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::get('/transferred-converted',    [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'convertedSplits'])->middleware('permission:leads.view');
            Route::get('/handovers',                [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'list'])->middleware('permission:leads.view');
            Route::get('/handover-candidates',      [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'candidates'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/handover-bulk',           [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'bulk'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/handovers/bulk-undo',     [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'bulkUndo'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/handovers/return-to-original-bulk', [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'returnToOriginalBulk'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/handovers/return-to-original', [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'returnToOriginal'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/handovers/{id}/rollback', [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'rollback'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::get('/handovers/active',         [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'active'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/handovers/cover-user',    [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'coverUser'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/handovers/{id}/recall',   [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'recall'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/handovers/{id}/return-decision', [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'returnDecision'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/handovers/{id}/extend',   [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'extend'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            // incentive & commission: policy, ledger, payouts, performance, allocation, audit history (fixed paths before /{lead})
            Route::get('/payout/policy', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'policy'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/payout/policy', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'publishPolicy'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::get('/payout/leaderboard', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'leaderboard'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::get('/payout/me', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'me'])->middleware('permission:leads.view');
            Route::get('/payout/staff/{id}', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'staff'])->middleware('permission:leads.view')->whereNumber('id');
            Route::get('/payout/ledger', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'ledger'])->middleware('permission:leads.view');
            Route::get('/payout/ledger/{id}/history', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'history'])->middleware('permission:leads.view')->whereNumber('id');
            Route::post('/payout/ledger/{id}/status', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'transition'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/payout/ledger/{id}/reverse', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'reverse'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/payout/adjust', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'adjust'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::get('/payout/payouts', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'payouts'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/payout/payouts', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'createPayout'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/payout/payouts/{id}/authorize', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'authorizePayout'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/payout/payouts/{id}/paid', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'payPayout'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::get('/payout/reports/{key}', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'report'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::get('/payout/audit-history', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'auditHistory'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::get('/{lead}/contribution', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'contribution'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::post('/{lead}/contribution/override', [\App\Modules\Lead\Http\Controllers\PayoutController::class, 'override'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('lead');
            Route::get('/payout/splits', [\App\Modules\Lead\Http\Controllers\LeadJourneyController::class, 'queue'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::get('/{lead}/journey', [\App\Modules\Lead\Http\Controllers\LeadJourneyController::class, 'show'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::post('/{lead}/split/approve', [\App\Modules\Lead\Http\Controllers\LeadJourneyController::class, 'approve'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('lead');
            Route::post('/{lead}/split/apply',  [\App\Modules\Lead\Http\Controllers\LeadJourneyController::class, 'apply'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('lead');
            Route::post('/{lead}/split/reject', [\App\Modules\Lead\Http\Controllers\LeadJourneyController::class, 'reject'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('lead');
            Route::post('/{lead}/split/request', [\App\Modules\Lead\Http\Controllers\LeadJourneyController::class, 'request'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('lead');
            // who holds which role on a lead (owner / follow-up / closer / receiver)
            Route::post('/roles/{id}/reassign',    [\App\Modules\Lead\Http\Controllers\LeadRolesController::class, 'reassign'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/roles/{id}/primary',     [\App\Modules\Lead\Http\Controllers\LeadRolesController::class, 'primary'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::delete('/roles/{id}',           [\App\Modules\Lead\Http\Controllers\LeadRolesController::class, 'destroy'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::get('/{lead}/roles',            [\App\Modules\Lead\Http\Controllers\LeadRolesController::class, 'index'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::post('/{lead}/roles',           [\App\Modules\Lead\Http\Controllers\LeadRolesController::class, 'store'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('lead');
            Route::get('/{lead}/handovers',         [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'index'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::post('/{lead}/handovers',        [\App\Modules\Lead\Http\Controllers\LeadHandoverController::class, 'store'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('lead');
            // company-managed lead stages — fixed paths, registered before any /{lead} route
            // API integration: bearer tokens other systems use to push / read leads (see /api/v1/public/leads)
            Route::get('/api-tokens',               [\App\Modules\Lead\Http\Controllers\LeadApiTokenController::class, 'index'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::get('/api-tokens/leads',         [\App\Modules\Lead\Http\Controllers\LeadApiTokenController::class, 'leads'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::post('/api-tokens',              [\App\Modules\Lead\Http\Controllers\LeadApiTokenController::class, 'store'])->middleware(['permission:leads.manage', 'company.wide']);
            Route::patch('/api-tokens/{id}',        [\App\Modules\Lead\Http\Controllers\LeadApiTokenController::class, 'update'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::post('/api-tokens/{id}/regenerate', [\App\Modules\Lead\Http\Controllers\LeadApiTokenController::class, 'regenerate'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::delete('/api-tokens/{id}',       [\App\Modules\Lead\Http\Controllers\LeadApiTokenController::class, 'destroy'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::get('/api-tokens/{id}/logs',     [\App\Modules\Lead\Http\Controllers\LeadApiTokenController::class, 'logs'])->middleware(['permission:leads.manage', 'company.wide'])->whereNumber('id');
            Route::get('/priorities',         [\App\Modules\Lead\Http\Controllers\LeadPriorityController::class, 'index'])->middleware('permission:leads.view');
            Route::post('/priorities',        [\App\Modules\Lead\Http\Controllers\LeadPriorityController::class, 'store'])->middleware('permission:leads.manage');
            Route::put('/priorities/order',   [\App\Modules\Lead\Http\Controllers\LeadPriorityController::class, 'reorder'])->middleware('permission:leads.manage');
            Route::patch('/priorities/{id}',  [\App\Modules\Lead\Http\Controllers\LeadPriorityController::class, 'update'])->middleware('permission:leads.manage')->whereNumber('id');
            Route::delete('/priorities/{id}', [\App\Modules\Lead\Http\Controllers\LeadPriorityController::class, 'destroy'])->middleware('permission:leads.manage')->whereNumber('id');
            Route::get('/stages',          [\App\Modules\Lead\Http\Controllers\LeadStageController::class, 'index'])->middleware('permission:leads.view');
            Route::post('/stages',         [\App\Modules\Lead\Http\Controllers\LeadStageController::class, 'store'])->middleware('permission:leads.manage');
            Route::put('/stages/order',    [\App\Modules\Lead\Http\Controllers\LeadStageController::class, 'reorder'])->middleware('permission:leads.manage');
            Route::patch('/stages/{id}',   [\App\Modules\Lead\Http\Controllers\LeadStageController::class, 'update'])->middleware('permission:leads.manage')->whereNumber('id');
            Route::delete('/stages/{id}',  [\App\Modules\Lead\Http\Controllers\LeadStageController::class, 'destroy'])->middleware('permission:leads.manage')->whereNumber('id');
            Route::get('/',           [LeadController::class, 'index'])->middleware('permission:leads.view')->name('index');
            Route::get('/analytics',  [LeadController::class, 'analytics'])->middleware('permission:leads.view')->name('analytics');
            Route::get('/sidebar-counts', [LeadController::class, 'sidebarCounts'])->middleware('permission:leads.view')->name('sidebar_counts');
            Route::get('/logs',       [LeadController::class, 'logs'])->middleware(['permission:leads.view', 'advanced:leads.manage'])->name('logs');   // Lead Logs is a team-head screen
            // verification of converted / closed leads — fixed paths, registered before any /{lead} route
            // the contacts handed to ME to check (any staff member who can see leads): confirm as a lead, or say why not
            Route::get('/held/{id}/related',  [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'related'])->middleware('permission:leads.view')->whereNumber('id')->name('held.related');
            Route::get('/held/mine',          [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'mine'])->middleware('permission:leads.view')->name('held.mine');
            Route::post('/held/mine/move',    [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'mineMove'])->middleware('permission:leads.view')->name('held.mine.move');
            Route::post('/held/mine/discard', [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'mineDiscard'])->middleware('permission:leads.view')->name('held.mine.discard');
            Route::post('/held/assign',  [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'assign'])->middleware('permission:leads.manage')->name('held.assign');
            Route::get('/held',          [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'index'])->middleware('permission:leads.manage')->name('held.index');
            Route::post('/held/move',    [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'move'])->middleware('permission:leads.manage')->name('held.move');
            Route::post('/held/reject-discard', [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'rejectDiscard'])->middleware('permission:leads.manage')->name('held.reject-discard');
            Route::post('/held/discard', [\App\Modules\Lead\Http\Controllers\HeldLeadController::class, 'discard'])->middleware('permission:leads.manage')->name('held.discard');
            Route::get('/verification',          [\App\Modules\Lead\Http\Controllers\LeadVerificationController::class, 'index'])->middleware('permission:leads.verify')->name('verification.index');
            Route::post('/verification/approve', [\App\Modules\Lead\Http\Controllers\LeadVerificationController::class, 'approve'])->middleware('permission:leads.verify')->name('verification.approve');
            Route::post('/verification/reject',  [\App\Modules\Lead\Http\Controllers\LeadVerificationController::class, 'reject'])->middleware('permission:leads.verify')->name('verification.reject');
            Route::post('/verification/revoke',  [\App\Modules\Lead\Http\Controllers\LeadVerificationController::class, 'revoke'])->middleware('permission:leads.verify')->name('verification.revoke');
            Route::get('/staff-overview',         [LeadController::class, 'staffOverview'])->middleware('permission:leads.view_all')->name('staff-overview');
            Route::get('/staff-overview/summary', [\App\Modules\Lead\Http\Controllers\StaffWorkController::class, 'summary'])->middleware('permission:leads.view_all')->name('staff-summary');
            Route::get('/staff-overview/{staff}/work', [\App\Modules\Lead\Http\Controllers\StaffWorkController::class, 'show'])->middleware('permission:leads.view_all')->whereNumber('staff')->name('staff-work');
            Route::get('/staff-overview/{staff}', [LeadController::class, 'staffDetail'])->middleware('permission:leads.view_all')->whereNumber('staff')->name('staff-detail');
            Route::get('/sources',    [LeadController::class, 'sources'])->middleware('permission:leads.view')->name('sources');
            Route::get('/origins',    [LeadController::class, 'origins'])->middleware('permission:leads.view')->name('origins');
            // Unpaginated id/name/phone list for a filter — feeds wa-chat message-sender's
            // "Lead" recipient tab. Declared before /{lead}.
            Route::get('/recipients', [LeadController::class, 'recipients'])->middleware('permission:leads.view')->name('recipients');
            // Writes below previously checked leads.create/leads.edit/leads.assign/leads.delete —
            // none of those keys exist in the PermissionsSeeder catalogue, so every one of these
            // was unusable by any role (owner included) purely due to the key mismatch. Consolidated
            // onto the real catalogue key, leads.manage, matching how "Sales Agent" is actually seeded.
            Route::post('/import', [LeadController::class, 'import'])->middleware(['permission:leads.manage', 'plan.monthly_limit:leads']);
            Route::get('/import/sample',      [LeadController::class, 'importSample'])->middleware('permission:leads.view');
            // Report pack: scheduled follow-ups calendar, staff, rejected, detailed summary, campaign-wise
            Route::get('/reports/scheduled', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'scheduled'])->middleware('permission:leads.view');
            Route::get('/reports/staff',     [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'staff'])->middleware('permission:leads.view');
            Route::get('/reports/rejected',  [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'rejected'])->middleware('permission:leads.view');
            Route::get('/reports/summary',   [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'summary'])->middleware('permission:leads.view');
            Route::get('/reports/campaigns', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'campaigns'])->middleware('permission:leads.view');
            Route::get('/reports/sources', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'sources'])->middleware('permission:leads.view');
            Route::get('/reports/funnel', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'funnel'])->middleware('permission:leads.view');
            Route::get('/reports/lost-reasons', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'lostReasons'])->middleware('permission:leads.view');
            Route::get('/reports/discipline', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'discipline'])->middleware('permission:leads.view');
            Route::get('/reports/performance', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'performance'])->middleware('permission:leads.view');
            Route::get('/reports/source-revenue', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'sourceRevenue'])->middleware('permission:leads.view');
            Route::get('/reports/verification', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'verification'])->middleware('permission:leads.view');
            Route::get('/reports/deleted', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'deleted'])->middleware('permission:leads.view');
            Route::get('/reports/channels', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'channels'])->middleware('permission:leads.view');
            Route::get('/reports/trends', [\App\Modules\Lead\Http\Controllers\LeadReportsController::class, 'trends'])->middleware('permission:leads.view');
            // Deleted leads — list, restore, purge (before the /{lead} routes)
            Route::get('/deleted',            [LeadController::class, 'deleted'])->middleware('permission:leads.manage');
            Route::get('/deleted/{id}',       [LeadController::class, 'deletedShow'])->middleware('permission:leads.manage')->whereNumber('id');
            Route::post('/deleted/restore',   [LeadController::class, 'restoreDeleted'])->middleware('permission:leads.manage');
            Route::post('/deleted/purge',     [LeadController::class, 'purgeDeleted'])->middleware('permission:leads.manage');
            Route::get('/export',  [LeadController::class, 'export'])->middleware('permission:leads.view_all');

            // Leads → Summary (Basic) + Report (Advanced). Declared before /{lead}.
            Route::get('/summary', [LeadReportController::class, 'summary'])->middleware('permission:leads.view')->name('summary');
            Route::get('/report',  [LeadReportController::class, 'report'])->middleware('permission:leads.view')->name('report');
            Route::get('/saved-reports',        [LeadReportController::class, 'savedReports'])->middleware('permission:leads.view');
            Route::post('/saved-reports',       [LeadReportController::class, 'storeSavedReport'])->middleware('permission:leads.manage');
            Route::patch('/saved-reports/{id}', [LeadReportController::class, 'updateSavedReport'])->middleware('permission:leads.manage');
            Route::delete('/saved-reports/{id}',[LeadReportController::class, 'destroySavedReport'])->middleware('permission:leads.manage');

            Route::get('/call-logs', [\App\Modules\Lead\Http\Controllers\LeadActivityController::class, 'callLogs'])->middleware('permission:leads.view')->name('call-logs');
            Route::get('/{lead}',     [LeadController::class, 'show'])->middleware('permission:leads.view')->name('show');

            Route::post('/', [LeadController::class, 'store'])->middleware(['permission:leads.manage', 'plan.monthly_limit:leads'])->name('store');

            Route::put('/{lead}', [LeadController::class, 'update'])->middleware('permission:leads.manage')->name('update');

            Route::post('/{lead}/assign', [LeadController::class, 'assign'])->middleware(['permission:leads.manage', 'company.wide'])->name('assign');

            Route::post('/bulk-assign', [LeadController::class, 'bulkAssign'])->middleware(['permission:leads.manage', 'company.wide'])->name('bulk-assign');
            Route::put('/{lead}/referrer',    [\App\Modules\Lead\Http\Controllers\LeadReferralController::class, 'set'])->middleware('permission:leads.manage')->whereNumber('lead')->name('referrer');
            Route::get('/{lead}/chats',       [\App\Modules\Lead\Http\Controllers\LeadChannelChatController::class, 'show'])->middleware('permission:leads.view')->whereNumber('lead')->name('chats');
            Route::get('/{lead}/installments',  [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'show'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::post('/{lead}/installments/plan', [\App\Modules\Lead\Http\Controllers\InstallmentController::class, 'createPlan'])->middleware('permission:leads.view')->whereNumber('lead');
            Route::get('/{lead}/wa-chat',     [\App\Modules\Lead\Http\Controllers\LeadWaChatController::class, 'show'])->middleware('permission:leads.view')->whereNumber('lead')->name('wa-chat');
            Route::post('/{lead}/wa-chat/send', [\App\Modules\Lead\Http\Controllers\LeadWaChatController::class, 'send'])->middleware('permission:leads.view')->whereNumber('lead')->name('wa-chat.send');
            Route::post('/{lead}/wa-chat/send-media', [\App\Modules\Lead\Http\Controllers\LeadWaChatController::class, 'sendMedia'])->middleware('permission:leads.view')->whereNumber('lead')->name('wa-chat.send-media');
            Route::get('/{lead}/wa-chat/media', [\App\Modules\Lead\Http\Controllers\LeadWaChatController::class, 'mediaFile'])->middleware('permission:leads.view')->whereNumber('lead')->name('wa-chat.media');
            Route::post('/{lead}/wa-chat/react', [\App\Modules\Lead\Http\Controllers\LeadWaChatController::class, 'react'])->middleware('permission:leads.view')->whereNumber('lead')->name('wa-chat.react');
            Route::get('/{lead}/campaigns',   [\App\Modules\Lead\Http\Controllers\LeadActivityController::class, 'campaigns'])->middleware('permission:leads.view')->whereNumber('lead')->name('campaigns');
            Route::get('/{lead}/activities',  [\App\Modules\Lead\Http\Controllers\LeadActivityController::class, 'index'])->middleware('permission:leads.view')->whereNumber('lead')->name('activities.index');
            Route::post('/{lead}/activities', [\App\Modules\Lead\Http\Controllers\LeadActivityController::class, 'store'])->middleware('permission:leads.view')->whereNumber('lead')->name('activities.store');
            Route::put('/{lead}/categories',  [LeadController::class, 'setCategories'])->middleware('permission:leads.manage')->whereNumber('lead')->name('categories');
            Route::post('/{lead}/claim',      [LeadController::class, 'claim'])->middleware('permission:leads.view')->whereNumber('lead')->name('claim');
            Route::put('/{lead}/star',        [LeadController::class, 'star'])->middleware('permission:leads.view')->whereNumber('lead')->name('star');
            Route::put('/{lead}/cost',        [\App\Modules\Lead\Http\Controllers\LeadActivityController::class, 'cost'])->middleware('permission:leads.manage')->whereNumber('lead')->name('cost');
            Route::post('/recall', [LeadController::class, 'recall'])->middleware('permission:leads.recall')->name('recall');
            Route::post('/auto-assign', [LeadController::class, 'autoAssign'])->middleware(['permission:leads.manage', 'company.wide'])->name('auto-assign');
            Route::post('/bulk-reassign', [LeadController::class, 'bulkReassign'])->middleware(['permission:leads.manage', 'company.wide'])->name('bulk-reassign');

            Route::post('/{lead}/crm-sync', [LeadController::class, 'crmSync'])->middleware('permission:lead_assignment.manage')->name('crm-sync');

            Route::delete('/{lead}', [LeadController::class, 'destroy'])->middleware('permission:leads.manage')->name('destroy');
            Route::post('/bulk-status', [LeadController::class, 'bulkStatus'])->middleware('permission:leads.manage')->name('bulk-status');
            Route::post('/bulk-delete', [LeadController::class, 'bulkDelete'])->middleware('permission:leads.manage')->name('bulk-delete');

            Route::get('/{lead}/notes',    [LeadNoteController::class, 'index'])->name('notes.index');
            // Notes
            Route::get('/{lead}/events',    [LeadNoteController::class, 'events'])->name('events.index');
            Route::post('/{lead}/notes',   [LeadNoteController::class, 'store'])->name('notes.store');
            Route::delete('/{lead}/notes/{event}', [LeadNoteController::class, 'destroy'])->name('notes.destroy');
        });


        // ── Lead Assignments ─────────────────────────────────────────────────────
        Route::prefix('lead-assignments')->name('lead-assignments.')->middleware('permission:leads.view')->group(function () {
            Route::get('/',          [LeadAssignmentController::class, 'index'])->name('index');
            Route::get('/stats',     [LeadAssignmentController::class, 'stats'])->name('stats');
            Route::post('/transfer-bulk', [LeadAssignmentController::class, 'transferBulk'])->name('transfer-bulk');   // before the /{id} routes
            Route::get('/{id}',      [LeadAssignmentController::class, 'show'])->name('show');
            Route::post('/',         [LeadAssignmentController::class, 'store'])->name('store');
            Route::put('/{id}',      [LeadAssignmentController::class, 'update'])->name('update');
            Route::post('/{id}/accept',   [LeadAssignmentController::class, 'accept'])->name('accept');
            Route::post('/{id}/decline',  [LeadAssignmentController::class, 'decline'])->name('decline');
            Route::post('/{id}/complete', [LeadAssignmentController::class, 'complete'])->name('complete');
            Route::post('/{id}/transfer', [LeadAssignmentController::class, 'transfer'])->name('transfer');
            Route::post('/{id}/restore',  [LeadAssignmentController::class, 'restore'])->name('restore');
        });

        Route::prefix('lead-assignment-rules')->name('lead-assignment-rules.')->middleware('permission:lead_assignment.manage')->group(function () {
            Route::get('/',  [LeadAssignmentController::class, 'getRule'])->name('show');
            Route::post('/', [LeadAssignmentController::class, 'saveRule'])->name('save');
            Route::post('/run-now',        [LeadAssignmentController::class, 'runNow'])->name('run-now');
            Route::get('/runs',            [LeadAssignmentController::class, 'runs'])->name('runs');
            Route::get('/attend',          [\App\Modules\Lead\Http\Controllers\LeadAttendRulesController::class, 'show'])->name('attend.show');
            Route::put('/attend',          [\App\Modules\Lead\Http\Controllers\LeadAttendRulesController::class, 'save'])->name('attend.save');
            Route::get('/attend/moves',    [\App\Modules\Lead\Http\Controllers\LeadAttendRulesController::class, 'moves'])->name('attend.moves');
            Route::get('/eligibility',     [LeadAssignmentController::class, 'eligibility'])->name('eligibility');
            Route::patch('/staff/{staff}/limits', [LeadAssignmentController::class, 'updateStaffLimits'])->whereNumber('staff')->name('staff-limits');
            Route::get('/sheet',           [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'sheet'])->name('sheet.show');
            Route::put('/sheet',           [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'updateSheet'])->name('sheet.update');
            Route::get('/sources',         [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'index'])->name('sources.index');
            Route::put('/sources',         [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'update'])->name('sources.update');
            Route::get('/sources/campaigns', [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'campaigns'])->name('sources.campaigns.index');
            Route::put('/sources/campaigns/bulk', [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'bulkCampaigns'])->name('sources.campaigns.bulk');
            Route::put('/sources/campaigns', [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'updateCampaign'])->name('sources.campaigns.update');
            Route::put('/sources/accounts', [\App\Modules\Lead\Http\Controllers\LeadSourceController::class, 'updateAccount'])->name('sources.accounts.update');
            Route::get('/routing',         [LeadAssignmentController::class, 'routingIndex'])->name('routing.index');
            Route::post('/routing',        [LeadAssignmentController::class, 'routingStore'])->name('routing.store');
            Route::put('/routing/{id}',    [LeadAssignmentController::class, 'routingUpdate'])->name('routing.update');
            Route::delete('/routing/{id}', [LeadAssignmentController::class, 'routingDestroy'])->name('routing.destroy');
        });

        // Per-weekday working hours + holiday overrides (used by the assignment engine)
        Route::prefix('working-hours')->group(function () {
            Route::get('/',  [WorkingHoursController::class, 'index']);
            Route::put('/',  [WorkingHoursController::class, 'update']);
            Route::post('/holidays',       [WorkingHoursController::class, 'storeHoliday']);
            Route::delete('/holidays/{id}', [WorkingHoursController::class, 'destroyHoliday']);
        });

        Route::prefix('staff')->name('staff.availability.')->group(function () {
            Route::get('/availability',        [LeadAssignmentController::class, 'staffAvailability'])->name('index');
            Route::post('/availability/toggle', [LeadAssignmentController::class, 'toggleAvailability'])->name('toggle');
        });

        // ── Plan usage: what the company has used vs what its plan allows (drives the limit badges in the UI) ──
        Route::get('plan/usage', [\App\Http\Controllers\PlanUsageController::class, 'show']);
        Route::get('plan/notices', [\App\Http\Controllers\PlanUsageController::class, 'notices']);

        // ── Accounts: double-entry books, vouchers, GST, reports ────────────────
        // Staff expense claims — open to every signed-in staff member (their own); reviewing needs accounts.manage / hr.manage (checked inside)
        Route::prefix('expense-claims')->middleware(['company.active'])->group(function () {
            Route::get('/',                      [\App\Modules\Accounts\Http\Controllers\ExpenseClaimController::class, 'index']);
            Route::post('/',                     [\App\Modules\Accounts\Http\Controllers\ExpenseClaimController::class, 'store']);
            Route::get('/{id}/receipts/{n}',   [\App\Modules\Accounts\Http\Controllers\ExpenseClaimController::class, 'receipt'])->whereNumber(['id', 'n']);
            Route::post('/{id}/review',         [\App\Modules\Accounts\Http\Controllers\ExpenseClaimController::class, 'review']);
            Route::post('/{id}/cancel',         [\App\Modules\Accounts\Http\Controllers\ExpenseClaimController::class, 'cancel']);
        });

        Route::prefix('accounts')->middleware(['company.active'])->group(function () {
            $read   = 'permission:accounts.read,accounts.manage';
            $manage = 'permission:accounts.manage';

            Route::get('settings',  [AccountsController::class, 'settings'])->middleware($read);
            Route::put('settings',  [AccountsController::class, 'saveSettings'])->middleware($manage);
            Route::get('dashboard', [AccountsController::class, 'dashboard'])->middleware($read);
            Route::get('home',      \App\Modules\Accounts\Http\Controllers\AccountsHomeController::class)->middleware($read);
            Route::get('lead-sales',    [\App\Modules\Accounts\Http\Controllers\LeadSalesController::class, 'index'])->middleware($read);      // what the sales team converted: collected, owed, due, confirmed
            Route::get('customer-dues', [\App\Modules\Accounts\Http\Controllers\LeadSalesController::class, 'dues'])->middleware($read);   // customers paying in installments: overdue, upcoming, follow-ups
            Route::get('gst-calendar',          [\App\Modules\Accounts\Http\Controllers\GstFilingController::class, 'calendar'])->middleware($read);
            Route::post('gst-filings',          [\App\Modules\Accounts\Http\Controllers\GstFilingController::class, 'file'])->middleware($manage);
            Route::delete('gst-filings/{id}',   [\App\Modules\Accounts\Http\Controllers\GstFilingController::class, 'unfile'])->whereNumber('id')->middleware($manage);
            Route::post('gst-due-date',         [\App\Modules\Accounts\Http\Controllers\GstFilingController::class, 'extend'])->middleware($manage);

            $ac = '\\App\\Modules\\Accounts\\Http\\Controllers\\';
            Route::get('parties',                       [$ac . 'PartiesController', '__invoke'])->middleware($read);                 // customers / suppliers
            Route::get('cheques',                       [$ac . 'ChequeController', 'index'])->middleware($read);                     // cheque & post-dated cheque register
            Route::post('cheques',                      [$ac . 'ChequeController', 'store'])->middleware($manage);
            Route::post('cheques/{id}/{action}',        [$ac . 'ChequeController', 'act'])->whereNumber('id')->middleware($manage);
            Route::delete('cheques/{id}',               [$ac . 'ChequeController', 'destroy'])->whereNumber('id')->middleware($manage);
            Route::get('approvals',                     [$ac . 'ApprovalController', 'index'])->middleware($read);                   // vouchers waiting for approval
            Route::post('vouchers/{id}/approve',        [$ac . 'ApprovalController', 'approve'])->whereNumber('id')->middleware($read);
            Route::post('vouchers/{id}/reject',         [$ac . 'ApprovalController', 'reject'])->whereNumber('id')->middleware($read);
            Route::get('recurring',                     [$ac . 'RecurringController', 'index'])->middleware($read);                  // recurring invoices & bills
            Route::post('recurring',                    [$ac . 'RecurringController', 'store'])->middleware($manage);
            Route::patch('recurring/{id}',              [$ac . 'RecurringController', 'update'])->whereNumber('id')->middleware($manage);
            Route::post('recurring/{id}/run',           [$ac . 'RecurringController', 'runNow'])->whereNumber('id')->middleware($manage);
            Route::delete('recurring/{id}',             [$ac . 'RecurringController', 'destroy'])->whereNumber('id')->middleware($manage);
            Route::get('reminders',                     [$ac . 'ReminderController', 'index'])->middleware($read);                   // payment reminders (approve before sending)
            Route::post('reminders/suggest',            [$ac . 'ReminderController', 'suggest'])->middleware($manage);
            Route::patch('reminders/{id}',              [$ac . 'ReminderController', 'update'])->whereNumber('id')->middleware($manage);
            Route::post('reminders/{id}/{action}',      [$ac . 'ReminderController', 'act'])->whereNumber('id')->middleware($manage);
            Route::get('purchase-orders',               [$ac . 'PurchaseOrderController', 'index'])->middleware($read);
            Route::post('purchase-orders',              [$ac . 'PurchaseOrderController', 'store'])->middleware($manage);
            Route::post('purchase-orders/{id}/status',  [$ac . 'PurchaseOrderController', 'status'])->whereNumber('id')->middleware($manage);
            Route::post('purchase-orders/{id}/receive', [$ac . 'PurchaseOrderController', 'receive'])->whereNumber('id')->middleware($manage);
            Route::get('export/vouchers',               [$ac . 'AccountsExportController', '__invoke'])->middleware($read);
            Route::get('opening-balances',            [\App\Modules\Accounts\Http\Controllers\OpeningBalancesController::class, 'show'])->middleware($read);
            Route::post('opening-balances/post-difference', [\App\Modules\Accounts\Http\Controllers\OpeningBalancesController::class, 'postDifference'])->middleware($manage);   // Accounts Home: KPIs, needs-action, charts, tables
            Route::get('ledgers',          [AccountsController::class, 'ledgers'])->middleware($read);
            Route::post('ledgers',         [AccountsController::class, 'storeLedger'])->middleware($manage);
            Route::put('ledgers/{id}',     [AccountsController::class, 'updateLedger'])->middleware($manage);
            Route::delete('ledgers/{id}',  [AccountsController::class, 'destroyLedger'])->middleware($manage);
            Route::get('vouchers/next-number', [AccountsController::class, 'nextNumber'])->middleware($read);
            Route::get('vouchers',         [AccountsController::class, 'vouchers'])->middleware($read);
            Route::post('vouchers',        [AccountsController::class, 'storeVoucher'])->middleware($manage);
            Route::get('vouchers/{id}',    [AccountsController::class, 'showVoucher'])->middleware($read);
            Route::put('vouchers/{id}',    [AccountsController::class, 'updateVoucher'])->middleware($manage);
            Route::post('vouchers/{id}/cancel', [AccountsController::class, 'cancelVoucher'])->middleware($manage);
            Route::delete('vouchers/{id}', [AccountsController::class, 'destroyVoucher'])->middleware($manage);
            Route::get('reports/{name}',   [AccountsController::class, 'report'])->middleware($read);
            Route::get('gst',              [AccountsController::class, 'gst'])->middleware([$read, 'permission:accounts.manage']);   // GST is for accounts managers
            Route::post('reconcile',       [AccountsController::class, 'reconcile'])->middleware($manage);
            Route::get('gst/returns/{which}', [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'gstReturn'])->middleware([$read, 'permission:accounts.manage'])->where('which', 'gstr1|gstr3b');
            Route::post('customers/from-lead', [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'customerFromLead'])->middleware($manage);
            Route::post('bank/import',     [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankImport'])->middleware($manage);
            Route::get('bank/lines',       [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankLines'])->middleware($read);
            Route::get('bank/candidates',  [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankCandidates'])->middleware($read);
            Route::post('bank/accept',     [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankAccept'])->middleware($manage);
            Route::post('bank/suggest',    [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankSuggest'])->middleware($manage);
            Route::post('bank/lines/{id}/match',   [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankMatch'])->middleware($manage);
            Route::post('bank/lines/{id}/unmatch', [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankUnmatch'])->middleware($manage);
            Route::post('bank/lines/{id}/ignore',  [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankIgnore'])->middleware($manage);
            Route::delete('bank/batches/{batch}',  [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'bankDeleteBatch'])->middleware($manage);
            Route::get('budgets',          [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'budgets'])->middleware($read);
            Route::put('budgets',          [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'saveBudgets'])->middleware($manage);
            Route::get('budget-report',    [\App\Modules\Accounts\Http\Controllers\AccountsExtrasController::class, 'budgetReport'])->middleware($read);
            Route::get('einvoice',         [AccountsController::class, 'einvoice'])->middleware([$read, 'permission:accounts.manage']);
            Route::get('items',            [AccountsController::class, 'items'])->middleware($read);
            Route::post('items',           [AccountsController::class, 'storeItem'])->middleware($manage);
            Route::put('items/{id}',       [AccountsController::class, 'updateItem'])->middleware($manage);
            Route::delete('items/{id}',    [AccountsController::class, 'destroyItem'])->middleware($manage);

            // Fiscal years: closed strictly in order; closing locks the books
            Route::get('fiscal-years',                  [FinanceController::class, 'fiscalYears'])->middleware($read);
            Route::get('fiscal-years/{id}/preview',     [FinanceController::class, 'fiscalYearPreview'])->middleware($read);
            Route::post('fiscal-years/{id}/close',      [FinanceController::class, 'closeFiscalYear'])->middleware($manage);
            Route::post('fiscal-years/{id}/reopen',     [FinanceController::class, 'reopenFiscalYear'])->middleware($manage);

            // Sales workflow: quotation → invoice, with customer credit control
            Route::get('quotations',                    [FinanceController::class, 'quotations'])->middleware($read);
            Route::get('quotations/{id}',               [FinanceController::class, 'showQuotation'])->middleware($read);
            Route::post('quotations',                   [FinanceController::class, 'storeQuotation'])->middleware($manage);
            Route::put('quotations/{id}',               [FinanceController::class, 'updateQuotation'])->middleware($manage);
            Route::post('quotations/{id}/status',       [FinanceController::class, 'quotationStatus'])->middleware($manage);
            Route::post('quotations/{id}/convert',      [FinanceController::class, 'convertQuotation'])->middleware($manage);
            Route::post('quotations/{id}/duplicate',    [FinanceController::class, 'duplicateQuotation'])->middleware($manage);
            Route::delete('quotations/{id}',            [FinanceController::class, 'destroyQuotation'])->middleware($manage);
            Route::get('credit',                        [FinanceController::class, 'credit'])->middleware($read);

            // Payments hub: invoice-level receivable / payable tracking
            Route::get('payments/report',               [FinanceController::class, 'paymentReport'])->middleware($read);
            Route::get('payments/{kind}',               [FinanceController::class, 'documents'])->middleware($read)->where('kind', 'receivable|payable');
            Route::get('payments/{kind}/ageing',        [FinanceController::class, 'ageing'])->middleware($read)->where('kind', 'receivable|payable');
            Route::get('payments/{kind}/advances',      [FinanceController::class, 'advances'])->middleware($read)->where('kind', 'receivable|payable');
            Route::post('payments/apply-advance',       [FinanceController::class, 'applyAdvance'])->middleware($manage);
            Route::delete('payments/allocations/{id}',  [FinanceController::class, 'unapplyAdvance'])->middleware($manage);

            // Adjusting entries (accruals, prepaids, deferrals) and the fixed-asset register
            Route::get('adjusting',                     [FinanceController::class, 'adjustingEntries'])->middleware($read);
            Route::post('adjusting',                    [FinanceController::class, 'storeAdjusting'])->middleware($manage);
            Route::delete('adjusting/{id}/reversal',    [FinanceController::class, 'cancelReversal'])->middleware($manage);
            Route::get('assets',                        [FinanceController::class, 'assets'])->middleware($read);
            Route::post('assets',                       [FinanceController::class, 'storeAsset'])->middleware($manage);
            Route::get('assets/depreciation/preview',   [FinanceController::class, 'depreciationPreview'])->middleware($read);
            Route::post('assets/depreciation',          [FinanceController::class, 'runDepreciation'])->middleware($manage);
            Route::delete('assets/depreciation/{period}', [FinanceController::class, 'undoDepreciation'])->middleware($manage);
            Route::put('assets/{id}',                   [FinanceController::class, 'updateAsset'])->middleware($manage);
            Route::delete('assets/{id}',                [FinanceController::class, 'destroyAsset'])->middleware($manage);
            Route::post('assets/{id}/dispose',          [FinanceController::class, 'disposeAsset'])->middleware($manage);

            // Sample data: load for a demo, remove cleanly afterwards
            Route::get('demo',                          [FinanceController::class, 'demoStatus'])->middleware($read);
            Route::post('demo',                         [FinanceController::class, 'loadDemo'])->middleware($manage);
            Route::delete('demo',                       [FinanceController::class, 'removeDemo'])->middleware($manage);

            // Petty cash (imprest float)
            Route::get('petty-cash',                    [FinanceController::class, 'pettyCash'])->middleware($read);
            Route::post('petty-cash/top-up',            [FinanceController::class, 'pettyTopUp'])->middleware($manage);
            Route::post('petty-cash/spend',             [FinanceController::class, 'pettySpend'])->middleware($manage);

            // Payroll — salaries are sensitive, so it has its own permission
            Route::middleware('permission:accounts.payroll')->prefix('payroll')->group(function () {
                Route::get('employees',                 [FinanceController::class, 'employees']);
                Route::post('employees',                [FinanceController::class, 'storeEmployee']);
                Route::put('employees/{id}',            [FinanceController::class, 'updateEmployee']);
                Route::get('staff-candidates',          [FinanceController::class, 'staffCandidates']);
                Route::get('employee-advances',         [FinanceController::class, 'employeeAdvances']);
                Route::post('employee-advances',        [FinanceController::class, 'storeEmployeeAdvance']);
                Route::delete('employee-advances/{id}', [FinanceController::class, 'destroyEmployeeAdvance']);
                Route::get('employees/{id}/tds-estimate', [FinanceController::class, 'tdsEstimate']);
                Route::get('runs/{id}/register',        [FinanceController::class, 'payrollRegister']);
                Route::get('runs/{id}/payslips',        [FinanceController::class, 'payslips']);
                Route::post('employees/from-staff',     [FinanceController::class, 'employeesFromStaff']);
                Route::delete('employees/{id}',         [FinanceController::class, 'destroyEmployee']);
                Route::get('employees/{id}/settlement', [FinanceController::class, 'settlementQuote']);
                Route::post('employees/{id}/settle',    [FinanceController::class, 'settleEmployee']);
                Route::get('runs',                      [FinanceController::class, 'payrollRuns']);
                Route::post('runs',                     [FinanceController::class, 'storePayrollRun']);
                Route::get('runs/{id}',                 [FinanceController::class, 'showPayrollRun']);
                Route::put('runs/{id}/lines/{line}',    [FinanceController::class, 'updatePayrollLine']);
                Route::post('runs/{id}/refresh',        [FinanceController::class, 'refreshPayrollRun']);
                Route::post('runs/{id}/post',           [FinanceController::class, 'postPayrollRun']);
                Route::post('runs/{id}/unpost',         [FinanceController::class, 'unpostPayrollRun']);
                Route::post('runs/{id}/pay',            [FinanceController::class, 'payPayrollRun']);
                Route::post('runs/{id}/unpay',          [FinanceController::class, 'unpayPayrollRun']);
                Route::delete('runs/{id}',              [FinanceController::class, 'destroyPayrollRun']);
            });
        });

        Route::prefix('blacklist')->name('blacklist.')->group(function () {
            Route::get('/',        [BlacklistController::class, 'index'])->name('index');
            Route::post('/',       [BlacklistController::class, 'store'])->middleware('company.wide')->name('store');   // the role only has "view" — a write is a company-wide decision
            Route::post('/import', [BlacklistController::class, 'import'])->middleware('company.wide')->name('import');
            Route::delete('/{id}', [BlacklistController::class, 'destroy'])->middleware('company.wide')->name('destroy');
            Route::get('/check',   [BlacklistController::class, 'check'])->name('check');
        });


        Route::prefix('short-links')->name('short-links.')->group(function () {
            Route::get('/',        [ShortLinkController::class, 'index'])->name('index');
            Route::get('/check-code', [ShortLinkController::class, 'checkCode'])->name('check-code');
            Route::get('/domain',  [ShortLinkController::class, 'domain'])->name('domain.show');
            Route::put('/domain',  [ShortLinkController::class, 'saveDomain'])->name('domain.save');
            Route::post('/',       [ShortLinkController::class, 'store'])->middleware('plan.limit:short_links')->name('store');
            Route::get('/{id}/analytics', [ShortLinkController::class, 'analytics'])->name('analytics');
            Route::put('/{id}',    [ShortLinkController::class, 'update'])->name('update');
            Route::delete('/{id}', [ShortLinkController::class, 'destroy'])->name('destroy');
        });

        // ── Labels ───────────────────────────────────────────────────────────────
        Route::prefix('labels')->name('labels.')->group(function () {

            // Read is open to any authenticated user: label pickers (e.g. the WhatsApp chat
            // contact panel) need the list without granting a dedicated labels.view permission.
            Route::get('/',        [LabelController::class, 'index'])->name('index');
            Route::get('/{label}', [LabelController::class, 'show'])->name('show');

            Route::middleware('permission:labels.manage')->group(function () {
                Route::post('/',           [LabelController::class, 'store'])->middleware('plan.limit:labels')->name('store');
                Route::put('/{label}',     [LabelController::class, 'update'])->name('update');
                Route::post('/{label}/contacts',        [LabelController::class, 'addContacts'])->name('contacts.add');
                Route::post('/{label}/contacts/remove', [LabelController::class, 'removeContacts'])->name('contacts.remove');
                Route::delete('/{label}',  [LabelController::class, 'destroy'])->name('destroy');
            });
        });

        // ── Contacts ─────────────────────────────────────────────────────────────
        Route::prefix('contacts')->name('contacts.')->group(function () {

            Route::middleware('permission:contacts.view')->group(function () {
                Route::get('/',               [ContactController::class, 'index'])->name('index');
                Route::get('/export',         [ContactController::class, 'export'])->middleware('company.wide')->name('export');
                Route::post('/by-labels',     [ContactController::class, 'byLabels'])->name('by-labels');
                Route::get('/{contact}',           [ContactController::class, 'show'])->name('show');
                Route::get('/{contact}/leads',     [ContactController::class, 'leads'])->name('leads');
                Route::get('/{contact}/campaigns', [ContactController::class, 'campaigns'])->name('campaigns');
                Route::get('/{contact}/referrals', [\App\Modules\Lead\Http\Controllers\LeadReferralController::class, 'referrals'])->whereNumber('contact')->name('referrals');
                Route::get('/{contact}/compare/{other}', [ContactController::class, 'compare'])->whereNumber(['contact', 'other'])->name('compare');
            });

            // Below previously checked contacts.import/create/edit/delete — none of those keys
            // exist in the PermissionsSeeder catalogue, so these were unusable by any role
            // (owner included). Consolidated onto the real catalogue key, contacts.manage.
            Route::post('/import', [ContactController::class, 'import'])
                ->middleware(['permission:contacts.manage', 'plan.limit:contacts'])
                ->name('import');

            Route::post('/', [ContactController::class, 'store'])
                ->middleware(['permission:contacts.manage', 'plan.limit:contacts'])
                ->name('store');

            Route::post('/bulk-delete', [ContactController::class, 'bulkDestroy'])
                ->middleware('permission:contacts.manage')
                ->name('bulk-destroy');

            Route::put('/{contact}', [ContactController::class, 'update'])
                ->middleware('permission:contacts.manage')
                ->name('update');

            Route::post('/{contact}/merge', [ContactController::class, 'merge'])
                ->middleware('permission:contacts.manage')->whereNumber('contact')->name('merge');

            Route::post('/{contact}/block', [ContactController::class, 'block'])->middleware('permission:contacts.manage')->whereNumber('contact')->name('block');
            Route::post('/{contact}/unblock', [ContactController::class, 'unblock'])->middleware('permission:contacts.manage')->whereNumber('contact')->name('unblock');

            Route::patch('/{contact}/opt-out', [ContactController::class, 'optOut'])
                ->middleware('permission:contacts.manage')
                ->name('opt-out');

            Route::patch('/{contact}/opt-in', [ContactController::class, 'optIn'])
                ->middleware('permission:contacts.manage')
                ->name('opt-in');

            // Label assignment is a lightweight tagging action, not a contact edit: any authenticated
            // user who can see a contact (e.g. from the WhatsApp chat panel) may tag it.
            Route::post('/{contact}/labels', [ContactController::class, 'syncLabels'])
                ->name('sync-labels');

            // WhatsApp labels of the contact's chat, per WA Chat session — read and written through the chat gateway (tagging, like the labels above)
            Route::get('/{contact}/wa-labels', [\App\Modules\WaChat\Http\Controllers\ContactWaLabelController::class, 'index'])->whereNumber('contact')->name('wa-labels');
            Route::post('/{contact}/wa-labels', [\App\Modules\WaChat\Http\Controllers\ContactWaLabelController::class, 'sync'])->whereNumber('contact')->name('wa-labels.sync');

            Route::delete('/{contact}/labels/{label}', [ContactController::class, 'removeLabel'])
                ->name('remove-labels');

            Route::delete('/{contact}', [ContactController::class, 'destroy'])
                ->middleware('permission:contacts.manage')
                ->name('destroy');
        });


        Route::prefix('phone-numbers')->name('phone-numbers.')
            ->middleware(['company.active'])
            ->group(function () {
                Route::get('/',           [PhoneNumberController::class, 'index'])->name('index');
                Route::post('/',          [PhoneNumberController::class, 'store'])->name('store')->middleware('plan.limit:phone_numbers');
                Route::post('/embedded-signup', [PhoneNumberController::class, 'embeddedSignup'])->name('embedded-signup')->middleware('plan.limit:phone_numbers');
                Route::put('/{id}',       [PhoneNumberController::class, 'update'])->name('update');
                Route::delete('/{id}',    [PhoneNumberController::class, 'destroy'])->name('destroy');
                Route::post('/{id}/set-default', [PhoneNumberController::class, 'setDefault'])->name('set-default');
                Route::post('/{id}/verify',      [PhoneNumberController::class, 'verify'])->name('verify');
            });

        Route::prefix('analytics')->name('analytics.')->middleware(['company.active'])->group(function () {
            Route::get('overview',  [AnalyticsController::class, 'overview'])->name('overview');
            Route::get('campaigns', [AnalyticsController::class, 'campaigns'])->name('campaigns');
            Route::get('flows',     [AnalyticsController::class, 'flows'])->name('flows');
            Route::get('staff',     [AnalyticsController::class, 'staff'])->name('staff');
            Route::get('wallet',    [AnalyticsController::class, 'wallet'])->name('wallet');
            Route::get('leads',     [AnalyticsController::class, 'leads'])->name('leads');
            Route::get('messages',  [AnalyticsController::class, 'messages'])->name('messages');
            Route::get('cohort',        [AdvancedAnalyticsController::class, 'cohort']);
            Route::get('staff-compare', [AdvancedAnalyticsController::class, 'staffCompare']);
            Route::get('send-time',     [AdvancedAnalyticsController::class, 'sendTime']);
            Route::get('flow-nodes',    [AdvancedAnalyticsController::class, 'flowNodes']);
            Route::get('campaigns',     [AdvancedAnalyticsController::class, 'campaignTrends']);
            Route::get('burn-rate',     [AdvancedAnalyticsController::class, 'burnRate']);
            Route::get('top-leads',     [AdvancedAnalyticsController::class, 'topLeads']);
            // The "Team" block on the HR / CRM / Lead dashboards — every member, for the company admin or a team head
            Route::get('team-members',  [\App\Modules\Analytics\Http\Controllers\TeamMembersController::class, 'index']);
        });


        // Route::prefix('flow')->name('flow.')->group(function () {

        //     // ── Read ─────────────────────────────────────────────────────────────
        //     Route::middleware('permission:flow.view')->group(function () {
        //         Route::get('/',            [FlowController::class, 'tree'])->name('tree');
        //         Route::get('/flat',        [FlowController::class, 'flat'])->name('flat');
        //         Route::get('/{node}',      [FlowController::class, 'show'])->name('show');
        //         Route::get('/analytics',   [FlowAnalyticsController::class, 'index'])->name('analytics');
        //     });

        //     // ── Manage ───────────────────────────────────────────────────────────
        //     Route::middleware('permission:flow.manage')->group(function () {
        //         Route::post('/',              [FlowController::class, 'store'])->name('store');
        //         Route::put('/{node}',         [FlowController::class, 'update'])->name('update');
        //         Route::delete('/{node}',      [FlowController::class, 'destroy'])->name('destroy');
        //         Route::post('/reorder',       [FlowController::class, 'reorder'])->name('reorder');
        //         Route::patch('/{node}/toggle', [FlowController::class, 'toggle'])->name('toggle');
        //         Route::post('/duplicate/{node}', [FlowController::class, 'duplicate'])->name('duplicate');
        //     });
        // });

        // Previously entirely ungated except /settings, which itself checked billing.manage — a key
        // that doesn't exist in the PermissionsSeeder catalogue (the real key is wallet.manage), so
        // wallet reads were open to any authenticated staff member and settings was unusable by anyone.
        Route::prefix('wallet')->name('wallet.')->middleware('permission:wallet.view')->group(function () {

            // Overview + transactions
            Route::get('/',             [WalletController::class, 'index'])->name('index');
            Route::get('/transactions', [WalletController::class, 'transactions'])->name('transactions');
            Route::get('/packages',     [WalletController::class, 'packages'])->name('packages');
            Route::get('/billing',      [WalletController::class, 'billing'])->name('billing');   // how each channel is paid + this month's WA Chat usage

            // Settings (owner/admin)
            Route::put('/settings', [WalletController::class, 'updateSettings'])
                ->middleware('permission:wallet.manage')
                ->name('settings');

            // Razorpay: create order + verify — real money movement, requires manage tier.
            Route::post('/coupon/quote',   [PaymentController::class, 'quote'])->middleware('permission:wallet.manage')->name('coupon-quote');
            Route::post('/create-order',   [PaymentController::class, 'createOrder'])->middleware('permission:wallet.manage')->name('create-order');
            Route::post('/verify-payment', [PaymentController::class, 'verifyPayment'])->middleware('permission:wallet.manage')->name('verify-payment');
        });


        //     // ── Message Logs ─────────────────────────────────────────────────────────
        Route::get('message-logs/stats', [MessageLogController::class, 'stats'])->name('message-logs.stats');
        Route::get('message-logs', [MessageLogController::class, 'index'])->name('message-logs.index');
        Route::get('message-logs/{log}', [MessageLogController::class, 'show'])->name('message-logs.show');


        // Authenticated company routes
        Route::middleware(['company.active'])->group(function () {
            Route::get('plans',                        [PlanPurchaseController::class, 'index'])->name('plans.index');
            Route::get('plans/current',               [PlanPurchaseController::class, 'currentPlan'])->name('plans.current');
            Route::post('plans/preview-change',        [PlanPurchaseController::class, 'previewChange'])->name('plans.preview-change');
            Route::post('plans/create-order',          [PlanPurchaseController::class, 'createOrder'])->name('plans.create-order');
            Route::post('plans/verify-payment',        [PlanPurchaseController::class, 'verifyPayment'])->name('plans.verify-payment');
            Route::get('plans/history',                [PlanPurchaseController::class, 'history'])->name('plans.history');
            Route::get('addons',                       [PlanPurchaseController::class, 'addons'])->name('addons.index');
            Route::get('addons/mine',                  [PlanPurchaseController::class, 'myAddons'])->name('addons.mine');
            Route::get('billing/invoices',             [PlanPurchaseController::class, 'invoices'])->name('billing.invoices');
            Route::post('addons/{addon}/create-order', [PlanPurchaseController::class, 'addonOrder'])->whereNumber('addon')->name('addons.order');
            Route::post('addons/verify-payment',       [PlanPurchaseController::class, 'verifyAddonPayment'])->name('addons.verify');
            Route::post('addons/cart/quote',           [PlanPurchaseController::class, 'cartQuote'])->name('addons.cart.quote');
            Route::post('addons/cart/create-order',    [PlanPurchaseController::class, 'cartOrder'])->name('addons.cart.order');
            Route::post('addons/cart/verify-payment',  [PlanPurchaseController::class, 'cartVerify'])->name('addons.cart.verify');
            Route::post('plans/coupon/quote',          [PlanPurchaseController::class, 'planCouponQuote'])->name('plans.coupon.quote');
        });
        Route::get('plan/modules', [PlanPurchaseController::class, 'modules'])->name('plan.modules');

        // Superadmin plan management
        Route::middleware(['superadmin'])->prefix('superadmin')->group(function () {
            Route::get('plans',             [PlanPurchaseController::class, 'superAdminPlans'])->name('sa.plans.index');
            Route::post('plans',            [PlanPurchaseController::class, 'superAdminCreatePlan'])->name('sa.plans.store');
            Route::put('plans/{id}',        [PlanPurchaseController::class, 'superAdminUpdatePlan'])->name('sa.plans.update');
            Route::delete('plans/{id}',     [PlanPurchaseController::class, 'superAdminDeletePlan'])->name('sa.plans.destroy');
            Route::post('plans/assign',     [PlanPurchaseController::class, 'assignCustomPlan'])->name('sa.plans.assign');
            Route::post('companies/{company}/plan-upgrade/quote',  [PlanPurchaseController::class, 'saUpgradeQuote'])->whereNumber('company')->name('sa.plan-upgrade.quote');
            Route::post('companies/{company}/plan-upgrade/order',  [PlanPurchaseController::class, 'saUpgradeOrder'])->whereNumber('company')->name('sa.plan-upgrade.order');
            Route::post('companies/{company}/plan-upgrade/verify', [PlanPurchaseController::class, 'saUpgradeVerify'])->whereNumber('company')->name('sa.plan-upgrade.verify');
            Route::post('companies/{company}/plan-upgrade/manual', [PlanPurchaseController::class, 'saUpgradeManual'])->whereNumber('company')->name('sa.plan-upgrade.manual');
            Route::post('companies/{company}/addon-purchase/quote', [PlanPurchaseController::class, 'saAddonQuote'])->whereNumber('company')->name('sa.addon-purchase.quote');
            Route::post('companies/{company}/addon-purchase/order', [PlanPurchaseController::class, 'saAddonOrder'])->whereNumber('company')->name('sa.addon-purchase.order');
            Route::post('companies/{company}/addon-purchase/verify', [PlanPurchaseController::class, 'saAddonVerify'])->whereNumber('company')->name('sa.addon-purchase.verify');
            Route::post('companies/{company}/addon-purchase/manual', [PlanPurchaseController::class, 'saAddonManual'])->whereNumber('company')->name('sa.addon-purchase.manual');
            Route::get('plans/catalog',     [PlanPurchaseController::class, 'planCatalog'])->name('sa.plans.catalog');
            Route::post('plans/{id}/restore', [PlanPurchaseController::class, 'superAdminRestorePlan'])->name('sa.plans.restore');
            Route::delete('addons/{id}',    [PlanPurchaseController::class, 'superAdminDeleteAddon'])->name('sa.addons.destroy');

            // Coupons + revenue
            $cc = \App\Modules\PlanPurchase\Http\Controllers\CouponController::class;
            Route::get('coupons',                [$cc, 'index'])->name('sa.coupons.index');
            Route::get('coupons/analytics',      [$cc, 'analytics'])->name('sa.coupons.analytics');
            Route::post('coupons',               [$cc, 'store'])->name('sa.coupons.store');
            Route::put('coupons/{id}',           [$cc, 'update'])->name('sa.coupons.update');
            Route::delete('coupons/{id}',        [$cc, 'destroy'])->name('sa.coupons.destroy');
            Route::post('coupons/{id}/restore',  [$cc, 'restore'])->name('sa.coupons.restore');
            Route::get('coupons/{id}/usage',     [$cc, 'usage'])->name('sa.coupons.usage');
            $rc = \App\Modules\PlanPurchase\Http\Controllers\RevenueController::class;
            Route::get('revenue',                [$rc, 'summary'])->name('sa.revenue');
            Route::get('payments',               [$rc, 'payments'])->name('sa.payments');
            Route::post('payments/manual',       [$rc, 'recordManual'])->name('sa.payments.manual');
            Route::get('addons/resources',  [PlanPurchaseController::class, 'addonResources'])->name('sa.addons.resources');
            Route::get('addons',            [PlanPurchaseController::class, 'superAdminAddons'])->name('sa.addons.index');
            Route::get('expiries',                    [\App\Modules\PlanPurchase\Http\Controllers\PlanMonitorController::class, 'expiries'])->name('sa.expiries');
            Route::post('expiries/{company}/contacted', [\App\Modules\PlanPurchase\Http\Controllers\PlanMonitorController::class, 'contacted'])->whereNumber('company')->name('sa.expiries.contacted');
            Route::get('pricing/pdf',                 [\App\Modules\PlanPurchase\Http\Controllers\PricingPdfController::class, 'download'])->name('sa.pricing.pdf');
            Route::get('companies/{company}/invoices/{order}/pdf', [\App\Modules\PlanPurchase\Http\Controllers\InvoicePdfController::class, 'download'])->whereNumber(['company', 'order'])->name('sa.invoice.pdf');
            Route::get('companies/{company}/invoices/{order}/details', [\App\Modules\PlanPurchase\Http\Controllers\InvoicePdfController::class, 'details'])->whereNumber(['company', 'order'])->name('sa.invoice.details');
            Route::get('invoice-settings',  [\App\Modules\PlanPurchase\Http\Controllers\InvoiceDetailsController::class, 'showSeller'])->name('sa.invoice.settings');
            Route::put('invoice-settings',  [\App\Modules\PlanPurchase\Http\Controllers\InvoiceDetailsController::class, 'saveSeller'])->name('sa.invoice.settings.save');
            Route::put('companies/{company}/billing-details', [\App\Modules\PlanPurchase\Http\Controllers\InvoiceDetailsController::class, 'saveBuyer'])->whereNumber('company')->name('sa.company.billing');
            Route::post('addons',           [PlanPurchaseController::class, 'superAdminCreateAddon'])->name('sa.addons.store');
            Route::put('addons/{id}',       [PlanPurchaseController::class, 'superAdminUpdateAddon'])->name('sa.addons.update');
            Route::get('topup-packages',    [PlanPurchaseController::class, 'topupPackages'])->name('sa.topup.index');
            Route::post('topup-packages',   [PlanPurchaseController::class, 'createTopupPackage'])->name('sa.topup.store');
            Route::put('topup-packages/{id}', [PlanPurchaseController::class, 'updateTopupPackage'])->name('sa.topup.update');
            Route::delete('topup-packages/{id}', [PlanPurchaseController::class, 'deleteTopupPackage'])->name('sa.topup.destroy');

            // Business type / industry catalog templates (Catalog listing schema + qualification)
            Route::get('industry-templates',          [IndustryTemplateAdminController::class, 'index'])->name('sa.industry-templates.index');
            Route::get('industry-templates/{id}',     [IndustryTemplateAdminController::class, 'show'])->name('sa.industry-templates.show');
            Route::post('industry-templates',         [IndustryTemplateAdminController::class, 'store'])->name('sa.industry-templates.store');
            Route::put('industry-templates/{id}',     [IndustryTemplateAdminController::class, 'update'])->name('sa.industry-templates.update');
            Route::delete('industry-templates/{id}',  [IndustryTemplateAdminController::class, 'destroy'])->name('sa.industry-templates.destroy');

            // Conversational agent playbook templates (per-industry AI agent behavior)
            Route::get('agent-playbook-templates',         [AgentPlaybookTemplateAdminController::class, 'index'])->name('sa.agent-playbook-templates.index');
            Route::get('agent-playbook-templates/{id}',     [AgentPlaybookTemplateAdminController::class, 'show'])->name('sa.agent-playbook-templates.show');
            Route::post('agent-playbook-templates',         [AgentPlaybookTemplateAdminController::class, 'store'])->name('sa.agent-playbook-templates.store');
            Route::put('agent-playbook-templates/{id}',     [AgentPlaybookTemplateAdminController::class, 'update'])->name('sa.agent-playbook-templates.update');
            Route::delete('agent-playbook-templates/{id}',  [AgentPlaybookTemplateAdminController::class, 'destroy'])->name('sa.agent-playbook-templates.destroy');
        });

        Route::prefix('templates')->name('templates.')
            ->middleware(['company.active', 'permission:templates.view'])
            ->group(function () {
                Route::get('/',                 [TemplateController::class, 'index'])->name('index');
                Route::get('/{id}',             [TemplateController::class, 'show'])->name('show');

                Route::middleware('permission:templates.manage')->group(function () {
                    // Bulk sync must come before '/{id}' so it isn't swallowed by the id route
                    Route::post('/seed-samples',    [\App\Http\Controllers\SampleDataController::class, 'templates'])->name('seed-samples');
                    Route::post('/sync-from-meta',  [TemplateController::class, 'syncFromMeta'])->name('sync-from-meta');
                    Route::post('{id}/duplicate', [TemplateController::class, 'duplicate'])->name('duplicate')->middleware('plan.limit:templates');
                    Route::post('/',                [TemplateController::class, 'store'])->name('store')->middleware('plan.limit:templates');
                    Route::put('/{id}',             [TemplateController::class, 'update'])->name('update');
                    Route::delete('/{id}',          [TemplateController::class, 'destroy'])->name('destroy');

                    // Per-template single sync (pulls latest status for just this one template)
                    Route::post('/{id}/sync',       [TemplateController::class, 'syncSingle'])->name('sync');

                    // Draft → submit to Meta, once all required media is attached
                    Route::post('/{id}/submit',     [TemplateController::class, 'submit'])->name('submit');

                    // Header media
                    Route::post('/{id}/upload-header-media',   [TemplateController::class, 'uploadHeaderMedia'])->name('upload-header-media');
                    Route::delete('/{id}/delete-header-media', [TemplateController::class, 'deleteHeaderMedia'])->name('delete-header-media');

                    // Carousel card sample media (card addressed by its uid)
                    Route::post('/{id}/carousel-cards/{uid}/upload-media',   [TemplateController::class, 'uploadCarouselCardMedia'])->name('upload-carousel-media');
                    Route::delete('/{id}/carousel-cards/{uid}/delete-media', [TemplateController::class, 'deleteCarouselCardMedia'])->name('delete-carousel-media');

                    // Footer media — stored locally only, never sent to Meta (see migration note)
                    Route::post('/{id}/upload-footer-media',   [TemplateController::class, 'uploadFooterMedia'])->name('upload-footer-media');
                    Route::delete('/{id}/delete-footer-media', [TemplateController::class, 'deleteFooterMedia'])->name('delete-footer-media');

                    // Per-button media — stored locally only, never sent to Meta (buttons are text-only in the Graph API)
                    Route::post('/{id}/buttons/{buttonId}/upload-media',   [TemplateController::class, 'uploadButtonMedia'])->name('upload-button-media');
                    Route::delete('/{id}/buttons/{buttonId}/delete-media', [TemplateController::class, 'deleteButtonMedia'])->name('delete-button-media');
                });
            });


        // Flow Builders — previously had no permission middleware at all (the catalogue's
        // flow_builder.view/manage keys existed but were never wired up here).
        Route::get('flow-builders',                 [FlowBuilderController::class, 'index'])->middleware('permission:flow_builder.view');
        Route::post('flow-builders',                 [FlowBuilderController::class, 'store'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/seed-samples', [\App\Http\Controllers\SampleDataController::class, 'flowBuilders'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/import',      [FlowImportExportController::class, 'import'])->middleware('permission:flow_builder.manage');
        Route::get('flow-builders/{id}/export', [FlowImportExportController::class, 'export'])->middleware('permission:flow_builder.view');
        Route::get('flow-builders/{id}/settings',   [\App\Modules\Flow\Http\Controllers\FlowSettingsController::class, 'show'])->middleware('permission:flow_builder.view');
        Route::put('flow-builders/{id}/settings',   [\App\Modules\Flow\Http\Controllers\FlowSettingsController::class, 'update'])->middleware('permission:flow_builder.manage');
        Route::get('flow-builders/{id}',            [FlowBuilderController::class, 'show'])->middleware('permission:flow_builder.view');
        Route::put('flow-builders/{id}',            [FlowBuilderController::class, 'update'])->middleware('permission:flow_builder.manage');
        Route::delete('flow-builders/{id}',            [FlowBuilderController::class, 'destroy'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/{id}/activate',   [FlowBuilderController::class, 'activate'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/{id}/deactivate', [FlowBuilderController::class, 'deactivate'])->middleware('permission:flow_builder.manage');

        // Flow Nodes (nested under builder)
        Route::get('flow-builders/{bid}/nodes',            [FlowNodeController::class, 'index'])->middleware('permission:flow_builder.view');
        Route::post('flow-builders/{bid}/nodes',            [FlowNodeController::class, 'store'])->middleware(['permission:flow_builder.manage', 'plan.limit:flow_nodes']);
        Route::put('flow-builders/{bid}/nodes/{id}',       [FlowNodeController::class, 'update'])->middleware('permission:flow_builder.manage');
        Route::delete('flow-builders/{bid}/nodes/{id}',       [FlowNodeController::class, 'destroy'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/{bid}/nodes/{id}/toggle', [FlowNodeController::class, 'toggle'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/{bid}/nodes/{id}/activate', [FlowNodeController::class, 'activate'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/{bid}/nodes/{id}/deactivate', [FlowNodeController::class, 'deactivate'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/{bid}/nodes/{id}/move', [FlowNodeController::class, 'move'])->middleware('permission:flow_builder.manage');

        Route::post('flow-builders/{bid}/nodes/positions',  [FlowNodeController::class, 'savePositions'])->middleware('permission:flow_builder.manage');
        Route::post('flow-builders/{bid}/nodes/reorder',    [FlowNodeController::class, 'reorder'])->middleware('permission:flow_builder.manage');
        Route::get('flow-builders/{builder}/nodes/check-reply-id', [FlowNodeController::class, 'checkReplyId'])->middleware('permission:flow_builder.view');
        Route::post('flow-builders/{builder}/nodes/upload-media', [FlowNodeController::class, 'uploadMedia'])->middleware('permission:flow_builder.manage');

        // ── Flow Builders ───────────────────────────────────────────────────────────
        // Route::get('flow-builders',                 [FlowBuilderController::class, 'index']);
        // Route::post('flow-builders',                 [FlowBuilderController::class, 'store']);
        // Route::get('flow-builders/{id}',            [FlowBuilderController::class, 'show']);
        // Route::put('flow-builders/{id}',            [FlowBuilderController::class, 'update']);
        // Route::delete('flow-builders/{id}',            [FlowBuilderController::class, 'destroy']);
        // Route::post('flow-builders/{id}/activate',   [FlowBuilderController::class, 'activate']);
        // Route::post('flow-builders/{id}/deactivate', [FlowBuilderController::class, 'deactivate']);
        // Route::post('flow-builders/{id}/duplicate',  [FlowBuilderController::class, 'duplicate']);

        // // ── Flow Nodes (nested under a builder) ─────────────────────────────────────
        // Route::get('flow-builders/{builderId}/nodes',                 [FlowNodeController::class, 'index']);
        // Route::post('flow-builders/{builderId}/nodes',                 [FlowNodeController::class, 'store']);
        // Route::put('flow-builders/{builderId}/nodes/{id}',            [FlowNodeController::class, 'update']);
        // Route::delete('flow-builders/{builderId}/nodes/{id}',            [FlowNodeController::class, 'destroy']);
        // Route::post('flow-builders/{builderId}/nodes/{id}/activate',   [FlowNodeController::class, 'activate']);
        // Route::post('flow-builders/{builderId}/nodes/{id}/deactivate', [FlowNodeController::class, 'deactivate']);
        // Route::post('flow-builders/{builderId}/nodes/reorder',         [FlowNodeController::class, 'reorder']);



        Route::prefix('/meta-ads')->name('meta-ads.')->middleware(['company.active', 'permission:meta_ads.view'])->group(function () {

            Route::get('dashboard',                 [\App\Modules\Analytics\Http\Controllers\SectionDashboardController::class, 'metaAds']);
            // ── Read-only ────────────────────────────────────────────────────────
            Route::get('accounts',                  [MetaAdAccountController::class, 'index']);
            Route::get('accounts/{id}/verify',      [MetaAdAccountController::class, 'verify']);
            Route::get('audience-templates',        [MetaAdSetController::class, 'audienceTemplates']);
            Route::get('audience-sets',                     [MetaAudienceSetController::class, 'index']);
            Route::get('audience-sets/targeting-search',    [MetaAudienceSetController::class, 'search']);
            Route::get('audience-sets/{id}',                [MetaAudienceSetController::class, 'show']);
            Route::get('campaigns',                 [MetaCampaignController::class, 'index']);
            Route::get('campaigns/{id}',            [MetaCampaignController::class, 'show']);
            Route::get('campaigns/{cid}/adsets',    [MetaAdSetController::class, 'index']);
            Route::get('media',                     [MetaMediaController::class, 'index']);
            Route::get('creatives',                 [MetaCreativeController::class, 'index']);
            Route::get('creatives/{id}',            [MetaCreativeController::class, 'show']);
            Route::get('adsets/{sid}/ads',          [MetaAdController::class, 'index']);
            Route::get('insights/campaign/{id}',    [MetaInsightController::class, 'campaign']);
            Route::get('insights/overview',         [MetaInsightController::class, 'overview']);
            Route::get('ai/status',                   [MetaAdsAiController::class, 'status']);
            Route::get('lead-forms',                  [MetaLeadController::class, 'forms']);
            Route::get('leads',                       [MetaLeadController::class, 'leads']);

            // ── Mutating ─────────────────────────────────────────────────────────
            Route::middleware('permission:meta_ads.manage')->group(function () {
                // Ad accounts
                Route::post('accounts',                 [MetaAdAccountController::class, 'store'])->middleware('permission:settings.manage');
                Route::post('accounts/discover',        [MetaAdAccountController::class, 'discover'])->middleware(['throttle:20,1', 'permission:settings.manage']);
                Route::post('accounts/connect-selected', [MetaAdAccountController::class, 'connectSelected'])->middleware(['throttle:20,1', 'permission:settings.manage']);
                Route::put('accounts/{id}',             [MetaAdAccountController::class, 'update'])->middleware('permission:settings.manage');
                Route::delete('accounts/{id}',          [MetaAdAccountController::class, 'destroy'])->middleware('permission:settings.manage');
                Route::post('accounts/{id}/set-default', [MetaAdAccountController::class, 'setDefault'])->middleware('permission:settings.manage');

                // Audience sets
                Route::post('audience-sets',                    [MetaAudienceSetController::class, 'store']);
                Route::post('audience-sets/estimate-reach',     [MetaAudienceSetController::class, 'estimateReach']);
                Route::post('audience-sets/from-template/{templateId}', [MetaAudienceSetController::class, 'fromTemplate']);
                Route::post('audience-sets/from-adset/{adSetId}',       [MetaAudienceSetController::class, 'fromAdSet']);
                Route::put('audience-sets/{id}',                [MetaAudienceSetController::class, 'update']);
                Route::post('audience-sets/{id}/duplicate',     [MetaAudienceSetController::class, 'duplicate']);
                Route::delete('audience-sets/{id}',             [MetaAudienceSetController::class, 'destroy']);

                // Campaigns
                Route::post('campaigns',                [MetaCampaignController::class, 'store']);
                Route::put('campaigns/{id}',            [MetaCampaignController::class, 'update']);
                Route::delete('campaigns/{id}',         [MetaCampaignController::class, 'destroy']);
                Route::patch('campaigns/{id}/status',   [MetaCampaignController::class, 'updateStatus']);
                Route::post('campaigns/{id}/duplicate', [MetaCampaignController::class, 'duplicate']);
                Route::post('ad-accounts/{accountId}/campaigns/import', [MetaCampaignController::class, 'importFromMeta']);

                // Ad sets
                Route::post('campaigns/{cid}/adsets',   [MetaAdSetController::class, 'store']);
                Route::put('adsets/{id}',               [MetaAdSetController::class, 'update']);
                Route::patch('adsets/{id}/status',      [MetaAdSetController::class, 'updateStatus']);
                Route::post('adsets/{id}/duplicate',    [MetaAdSetController::class, 'duplicate']);
                Route::delete('adsets/{id}',            [MetaAdSetController::class, 'destroy']);

                // Media library
                Route::post('media/upload-image',       [MetaMediaController::class, 'uploadImage']);
                Route::post('media/upload-video',       [MetaMediaController::class, 'uploadVideo']);
                Route::delete('media/{id}',             [MetaMediaController::class, 'destroy']);

                // Creatives
                Route::post('creatives',                [MetaCreativeController::class, 'store']);
                Route::delete('creatives/{id}',         [MetaCreativeController::class, 'destroy']);

                // Ads
                Route::post('adsets/{sid}/ads',         [MetaAdController::class, 'store']);
                Route::patch('ads/{id}/status',         [MetaAdController::class, 'updateStatus']);
                Route::post('ads/{id}/sync-review',     [MetaAdController::class, 'syncReview']);
                Route::delete('ads/{id}',               [MetaAdController::class, 'destroy']);

                // Insights
                Route::post('insights/sync/{campaignId}', [MetaInsightController::class, 'sync']);

                // AI campaign builder
                Route::post('ai/plan',                    [MetaAdsAiController::class, 'plan']);
                Route::post('ai/build',                   [MetaAdsAiController::class, 'build']);

                // MCP server — JSON-RPC endpoint an AI agent connects to
                Route::post('mcp',                        [McpController::class, 'handle']);

                // Lead ads → CRM
                Route::post('lead-forms',                  [MetaLeadController::class, 'createForm']);
                Route::post('lead-forms/sync',            [MetaLeadController::class, 'syncForms']);
                Route::post('lead-forms/{formId}/sync-leads', [MetaLeadController::class, 'syncFormLeads']);
            });
        });

        // ── Google Sheets / Drive lead sync ──
        Route::prefix('/google')->middleware(['company.active', 'permission:integrations.view'])->group(function () {
            Route::get('/status',        [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'status']);
            Route::get('/drive/files',    [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'driveFiles']);

            Route::middleware('permission:integrations.manage')->group(function () {
                Route::get('/connect',       [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'connectUrl']);
                Route::delete('/disconnect', [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'disconnect']);
                // Sheets and Drive share one GoogleIntegration connection (connect/disconnect/status
                // above stay ungated), but are independently plan-gated at their own write actions.
                Route::post('/syncs',        [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'createSync'])->middleware('plan.feature:google_sheets');
                Route::patch('/syncs/{id}',  [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'updateSync'])->middleware('plan.feature:google_sheets');
                Route::post('/syncs/{id}/run', [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'syncNow'])->middleware('plan.feature:google_sheets');
                Route::delete('/syncs/{id}', [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'deleteSync'])->middleware('plan.feature:google_sheets');
                Route::post('/drive/upload',  [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'driveUpload'])->middleware('plan.feature:google_drive');
                Route::post('/drive/folders', [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'driveCreateFolder'])->middleware('plan.feature:google_drive');
                Route::patch('/drive/files/{fileId}',  [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'driveRename'])->middleware('plan.feature:google_drive');
                Route::delete('/drive/files/{fileId}', [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'driveDelete'])->middleware('plan.feature:google_drive');
            });
        });

        // ── Email: per-company SMTP connection for alerts / notifications / announcements ──
        Route::prefix('/email')->middleware(['company.active', 'permission:integrations.view'])->group(function () {
            Route::get('/status', [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'status']);
            Route::get('/logs',   [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'logs']);

            Route::middleware('permission:integrations.manage')->group(function () {
                Route::post('/test',       [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'test']);
                Route::post('/connect',    [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'store'])->middleware('plan.feature:email_integration');
                Route::patch('/',          [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'update']);
                Route::delete('/',         [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'destroy']);
                Route::post('/send',       [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'send'])->middleware('plan.feature:email_integration');
                Route::post('/broadcast',  [\App\Modules\Email\Http\Controllers\EmailIntegrationController::class, 'broadcast'])->middleware('plan.feature:email_integration');
            });
        });

        // ── Website chat widget management ──
        Route::prefix('/widgets/live')->middleware(['company.active', 'permission:widget_chat.handle'])->group(function () {
            $c = \App\Modules\Catalog\Http\Controllers\LiveChatController::class;
            Route::get('/queue',          [$c, 'queue']);
            Route::get('/inbox',          [$c, 'inbox']);
            Route::get('/me',             [$c, 'me']);
            Route::get('/leads',          [\App\Modules\Catalog\Http\Controllers\WidgetLeadsController::class, 'index']);
            Route::post('/leads/{id}/move', [\App\Modules\Catalog\Http\Controllers\WidgetLeadsController::class, 'move'])->whereNumber('id');
            Route::get('/analytics',      [$c, 'analytics'])->middleware('permission:widget_chat.review');
            Route::get('/review',         [$c, 'review'])->middleware('permission:widget_chat.review');
            Route::post('/{id}/review',   [$c, 'markReviewed'])->middleware('permission:widget_chat.review');
            Route::post('/{id}/flag',     [$c, 'flag']);
            Route::get('/{id}/crm',            [$c, 'crm'])->whereNumber('id');
            Route::post('/{id}/crm/contact',   [$c, 'saveContact'])->whereNumber('id');
            Route::post('/{id}/crm/lead',      [$c, 'leadAction'])->whereNumber('id');
            Route::put('/me',             [$c, 'setMuted']);
            Route::get('/{id}',           [$c, 'show']);
            Route::post('/{id}/read',     [$c, 'markRead']);
            Route::post('/{id}/accept',   [$c, 'accept']);
            Route::post('/{id}/reply',    [$c, 'reply']);
            Route::post('/{id}/end',      [$c, 'end']);
            Route::post('/{id}/close',    [$c, 'close'])->whereNumber('id');
            Route::post('/{id}/reopen',   [$c, 'reopen'])->whereNumber('id');
            Route::delete('/{id}',        [$c, 'destroy'])->middleware('permission:widget_chat.delete');
        });
        Route::prefix('/widgets')->middleware(['company.active'])->group(function () {
            Route::get('/',        [\App\Modules\Catalog\Http\Controllers\WidgetController::class, 'index']);
            Route::post('/',       [\App\Modules\Catalog\Http\Controllers\WidgetController::class, 'store'])->middleware(['plan.limit:website_widgets', 'permission:settings.manage']);
            Route::post('/launcher-image', [\App\Modules\Catalog\Http\Controllers\WidgetController::class, 'uploadLauncherImage'])->middleware('permission:settings.manage');
            Route::put('/{id}',    [\App\Modules\Catalog\Http\Controllers\WidgetController::class, 'update'])->middleware('permission:settings.manage');
            Route::delete('/{id}', [\App\Modules\Catalog\Http\Controllers\WidgetController::class, 'destroy'])->middleware('permission:settings.manage');
            Route::get('/{id}/conversations',       [\App\Modules\Catalog\Http\Controllers\WidgetController::class, 'conversations']);
            Route::get('/{id}/conversations/{cid}', [\App\Modules\Catalog\Http\Controllers\WidgetController::class, 'conversation']);
        });

        // ── Catalog: listings the AI agent answers about + matches leads against ──
        Route::prefix('/listings')->middleware(['company.active', 'permission:catalog.view'])->group(function () {
            Route::get('/templates',       [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'templates']);
            Route::get('/export',          [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'export']);
            Route::get('/import-columns',  [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'importColumns']);
            Route::get('/import-template', [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'importTemplate']);
            Route::get('/',                [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'index']);
            Route::get('/{id}',            [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'show']);

            Route::middleware('permission:catalog.manage')->group(function () {
                Route::post('/templates',      [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'setTemplate']);
                Route::post('/match',          [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'match']);
                Route::post('/import',         [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'import']);
                Route::post('/',               [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'store']);
                Route::put('/{id}',            [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'update']);
                Route::delete('/{id}',         [\App\Modules\Catalog\Http\Controllers\ListingController::class, 'destroy']);
            });
        });

        // ── Instagram: connected account, keyword auto-DM bot, DM inbox + AI agent ──
        Route::prefix('/instagram')->name('instagram.')->middleware(['company.active', 'permission:instagram.view'])->group(function () {
            Route::get('dashboard',                [\App\Modules\Analytics\Http\Controllers\SectionDashboardController::class, 'social']);   // ?channel=facebook for Messenger
            Route::get('accounts',                 [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'index']);
            Route::get('accounts/{id}/setup-status', [\App\Modules\Instagram\Http\Controllers\InstagramSetupController::class, 'status'])->whereNumber('id');
            Route::post('accounts/{id}/resubscribe', [\App\Modules\Instagram\Http\Controllers\InstagramSetupController::class, 'resubscribe'])->whereNumber('id')->middleware(['permission:instagram.manage', 'permission:settings.manage']);
            Route::get('connect-url',              [\App\Modules\Instagram\Http\Controllers\InstagramConnectController::class, 'connectUrl'])->middleware('permission:instagram.manage');
            Route::post('callback',                [\App\Modules\Instagram\Http\Controllers\InstagramConnectController::class, 'callback'])->middleware('permission:instagram.manage');
            Route::post('accounts/{id}/disconnect',[\App\Modules\Instagram\Http\Controllers\InstagramConnectController::class, 'disconnect'])->middleware(['permission:instagram.manage', 'permission:settings.manage']);
            Route::get('accounts/{id}/media',      [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'media']);
            Route::get('accounts/{id}/conversion-events', [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'conversionEvents']);
            Route::get('accounts/{id}/insights',   [\App\Modules\Instagram\Http\Controllers\InstagramCommentController::class, 'insights']);
            Route::get('accounts/{id}/media/{mediaId}/comments', [\App\Modules\Instagram\Http\Controllers\InstagramCommentController::class, 'index']);
            Route::get('automations',              [\App\Modules\Instagram\Http\Controllers\InstagramAutomationController::class, 'index']);
            Route::get('monitor',                  [\App\Modules\Instagram\Http\Controllers\InstagramMonitorController::class, 'index']);
            Route::get('webhook-events',           [\App\Modules\Instagram\Http\Controllers\InstagramActivityController::class, 'index']);
            Route::get('autodm',                   [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'index']);
            Route::get('autodm/stats',             [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'stats']);
            Route::get('autodm/export',            [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'export']);
            Route::get('autodm/link-sources',      [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'linkSources']);
            Route::get('autodm/{id}',              [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'show'])->whereNumber('id');
            Route::get('autodm/{id}/runs',         [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'runs']);
            Route::get('flows',                    [\App\Modules\Instagram\Http\Controllers\InstagramFlowController::class, 'index']);
            Route::get('flows/{id}',               [\App\Modules\Instagram\Http\Controllers\InstagramFlowController::class, 'show']);
            Route::get('flows/{id}/runs',          [\App\Modules\Instagram\Http\Controllers\InstagramFlowController::class, 'runs']);
            Route::get('leads',                    [\App\Modules\Instagram\Http\Controllers\InstagramLeadsController::class, 'index']);   // Instagram / Messenger "Leads" page (?channel=)
            Route::get('conversations',            [\App\Modules\Instagram\Http\Controllers\InstagramInboxController::class, 'index']);
            Route::get('conversations/{id}',       [\App\Modules\Instagram\Http\Controllers\InstagramInboxController::class, 'show']);

            Route::middleware('permission:instagram.manage')->group(function () {
                Route::post('leads/{id}/move',               [\App\Modules\Instagram\Http\Controllers\InstagramLeadsController::class, 'move'])->whereNumber('id');
                Route::post('messenger/pages/discover',      [\App\Modules\Instagram\Http\Controllers\MessengerPageController::class, 'discover']);
                Route::post('messenger/pages',               [\App\Modules\Instagram\Http\Controllers\MessengerPageController::class, 'connect']);
                Route::post('messenger/pages/{id}/disconnect', [\App\Modules\Instagram\Http\Controllers\MessengerPageController::class, 'disconnect']);
                Route::post('accounts/discover-pages', [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'discoverPages'])->middleware('permission:settings.manage');
                Route::post('accounts',                [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'store'])->middleware('permission:settings.manage');
                Route::put('accounts/{id}',            [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'update'])->middleware('permission:settings.manage');
                Route::delete('accounts/{id}',         [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'destroy'])->middleware('permission:settings.manage');
                Route::post('accounts/{id}/sync',      [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'sync'])->middleware('permission:settings.manage');
                Route::post('accounts/{id}/import-listings', [\App\Modules\Instagram\Http\Controllers\InstagramAccountController::class, 'importListings'])->middleware('permission:settings.manage');

                // Comment moderation: reply to, hide and delete comments on a post/reel.
                Route::post('accounts/{id}/comments/{commentId}/reply',   [\App\Modules\Instagram\Http\Controllers\InstagramCommentController::class, 'reply']);
                Route::post('accounts/{id}/comments/{commentId}/private-reply', [\App\Modules\Instagram\Http\Controllers\InstagramCommentController::class, 'privateReply']);
                Route::post('accounts/{id}/comments/{commentId}/hide',    [\App\Modules\Instagram\Http\Controllers\InstagramCommentController::class, 'hide']);
                Route::delete('accounts/{id}/comments/{commentId}',       [\App\Modules\Instagram\Http\Controllers\InstagramCommentController::class, 'destroy']);

                Route::post('autodm',                  [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'store']);
                Route::put('autodm/{id}',              [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'update']);
                Route::post('autodm/{id}/toggle',      [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'toggle']);
                Route::post('autodm/{id}/duplicate',   [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'duplicate']);
                Route::delete('autodm/{id}',           [\App\Modules\Instagram\Http\Controllers\InstagramAutoDmController::class, 'destroy']);
                Route::post('flows',                   [\App\Modules\Instagram\Http\Controllers\InstagramFlowController::class, 'store']);
                Route::put('flows/{id}',               [\App\Modules\Instagram\Http\Controllers\InstagramFlowController::class, 'update']);
                Route::post('flows/{id}/toggle',       [\App\Modules\Instagram\Http\Controllers\InstagramFlowController::class, 'toggle']);
                Route::delete('flows/{id}',            [\App\Modules\Instagram\Http\Controllers\InstagramFlowController::class, 'destroy']);
                Route::post('automations',             [\App\Modules\Instagram\Http\Controllers\InstagramAutomationController::class, 'store']);
                Route::put('automations/{id}',         [\App\Modules\Instagram\Http\Controllers\InstagramAutomationController::class, 'update']);
                Route::post('automations/{id}/toggle', [\App\Modules\Instagram\Http\Controllers\InstagramAutomationController::class, 'toggle']);
                Route::post('automations/{id}/test',   [\App\Modules\Instagram\Http\Controllers\InstagramAutomationController::class, 'test']);
                Route::delete('automations/{id}',      [\App\Modules\Instagram\Http\Controllers\InstagramAutomationController::class, 'destroy']);

                Route::post('conversations/{id}/messages/{messageId}/react', [\App\Modules\Instagram\Http\Controllers\InstagramInboxController::class, 'react'])->whereNumber(['id', 'messageId']);
                Route::post('conversations/{id}/reply', [\App\Modules\Instagram\Http\Controllers\InstagramInboxController::class, 'reply']);
                Route::patch('conversations/{id}',     [\App\Modules\Instagram\Http\Controllers\InstagramInboxController::class, 'updateStatus']);
            });
        });


        Route::prefix('push')->name('push.')
            ->middleware(['company.active'])
            ->group(function () {
                Route::post('/register-token',   [PushNotificationController::class, 'registerToken'])->middleware('jwt.auth');
                Route::delete('/unregister-token', [PushNotificationController::class, 'unregisterToken'])->middleware('jwt.auth');
                Route::delete('/devices',        [PushNotificationController::class, 'clearDevices'])->middleware('jwt.auth');
                Route::delete('/devices/{id}',   [PushNotificationController::class, 'removeDevice'])->middleware('jwt.auth')->whereNumber('id');
                Route::get('/history',           [PushNotificationController::class, 'history'])->middleware('jwt.auth');
                Route::get('/status',            [PushNotificationController::class, 'status'])->middleware('jwt.auth');
                Route::post('/test',             [PushNotificationController::class, 'test'])->middleware('jwt.auth');
                //
            });


        // my own chats per channel (assigned to me) — needs no inbox permission, it only ever returns the caller's
        Route::get('chat-channels/mine',    [\App\Http\Controllers\ChatChannelsController::class, 'mine']);
        Route::get('chat-channels/wa-chat', [\App\Http\Controllers\ChatChannelsController::class, 'waChat']);
        Route::get('auth/profile',          [AuthController::class, 'profile']);
        Route::put('auth/profile',          [AuthController::class, 'updateProfile']);
        Route::post('auth/change-password',  [AuthController::class, 'changePassword']);
        Route::post('auth/forgot-password',  [AuthController::class, 'forgotPassword']);    // public
        Route::post('auth/reset-password',   [AuthController::class, 'resetPassword']);     // public
    });


    // Public — plan listing (companies can see plans before login)
    Route::get('plans/public', [PlanPurchaseController::class, 'publicPlans'])->name('plans.public');





    // Route::prefix('templates')->name('templates.')
    //     ->middleware(['company.active'])
    //     ->group(function () {
    //         Route::get('/',           [TemplateController::class, 'index'])->name('index');
    //         Route::get('/{id}',       [TemplateController::class, 'show'])->name('show');
    //         Route::post('/',          [TemplateController::class, 'store'])->name('store')->middleware('plan.limit:templates');
    //         Route::put('/{id}',       [TemplateController::class, 'update'])->name('update');
    //         Route::delete('/{id}',    [TemplateController::class, 'destroy'])->name('destroy');
    //         Route::post('/{id}/sync', [TemplateController::class, 'syncFromMeta'])->name('sync');
    //     });






    Route::prefix('webhook')->name('webhook.')->group(function () {
        // Meta verification challenge
        Route::get('whatsapp',  [WebhookController::class, 'verify'])->name('verify');
        // Inbound events from Meta
        Route::post('whatsapp', [WebhookController::class, 'handle'])->name('handle');
        // Button / list replies from the Baileys button gateway (HMAC-signed)
        Route::post('baileys', [\App\Modules\Webhook\Http\Controllers\BaileysWebhookController::class, 'handle'])->name('baileys');



            Route::any('/dummy-whatsapp', function (Request $request) {
                Log::info($request->all());
            });

    });




    // ── Razorpay webhook (public — verified by signature) ────────────────────
    Route::post('razorpay/webhook', [PaymentController::class, 'webhook']);

    // Public webhook (Meta lead ads + ad review). GET = subscription verification handshake.
    Route::get('/meta-ads/webhook', [MetaWebhookController::class, 'verify']);
    Route::post('/meta-ads/webhook', [MetaWebhookController::class, 'handle']);

    // Meta compliance callbacks (verified by signed_request) + public deletion status.
    Route::post('/instagram/deauthorize',   [\App\Modules\Instagram\Http\Controllers\InstagramConnectController::class, 'deauthorize']);
    Route::post('/instagram/data-deletion', [\App\Modules\Instagram\Http\Controllers\InstagramConnectController::class, 'dataDeletion']);
    Route::get('/instagram/deletion-status',[\App\Modules\Instagram\Http\Controllers\InstagramConnectController::class, 'deletionStatus']);

    // Public webhook — Instagram comments + DMs.
    Route::get('/instagram/webhook',  [\App\Modules\Instagram\Http\Controllers\InstagramWebhookController::class, 'verify']);
    Route::post('/instagram/webhook', [\App\Modules\Instagram\Http\Controllers\InstagramWebhookController::class, 'handle']);

    // Google OAuth redirect-back (browser hit, not an API call).
    Route::get('/google/callback', [\App\Modules\Google\Http\Controllers\GoogleIntegrationController::class, 'callback']);

    // ── Server-to-server: chat-server asks "may this staff member use X?" (single source of truth for permissions) ──
    Route::post('/internal/staff-can', function (\Illuminate\Http\Request $request) {
        $key = (string) config('services.internal.key');
        abort_unless($key !== '' && hash_equals($key, (string) $request->header('X-Internal-Key')), 401);
        $data = $request->validate(['user_id' => ['required', 'integer'], 'permission' => ['required', 'string', 'max:100']]);
        $u = \App\Models\User::find($data['user_id']);
        return response()->json([
            'can'        => (bool) ($u && $u->is_active && $u->hasPermission($data['permission'])),
            'company_id' => $u?->company_id, 'name' => $u?->name,
        ]);
    })->middleware('throttle:600,1');

    // ── Server-to-server: may this staff member use team chat? (plan/add-on feature + role permissions — one source of truth for the chat-server) ──
    Route::post('/internal/team-chat-access', function (\Illuminate\Http\Request $request) {
        $key = (string) config('services.internal.key');
        abort_unless($key !== '' && hash_equals($key, (string) $request->header('X-Internal-Key')), 401);
        $d = $request->validate(['user_id' => ['required', 'integer']]);
        $u = \App\Models\User::with('company', 'role')->find($d['user_id']);
        return response()->json([
            'use'      => (bool) ($u && \App\Modules\TeamChat\Support\TeamChatAccess::canUse($u)),
            'groups'   => (bool) ($u && \App\Modules\TeamChat\Support\TeamChatAccess::canGroups($u)),
            'moderate' => (bool) ($u && \App\Modules\TeamChat\Support\TeamChatAccess::canModerate($u)),
        ]);
    })->middleware('throttle:1200,1');

    // ── Server-to-server: chat-server asks Laravel to push-notify a team-chat message it just stored ──
    Route::post('/internal/team-chat-push', function (\Illuminate\Http\Request $request) {
        $key = (string) config('services.internal.key');
        abort_unless($key !== '' && hash_equals($key, (string) $request->header('X-Internal-Key')), 401);
        $d = $request->validate(['chat_id' => ['required', 'integer'], 'message_id' => ['required', 'integer'], 'sender_id' => ['required', 'integer'],
            'mentions' => ['nullable', 'array'], 'mentions.*' => ['integer']]);
        \App\Modules\TeamChat\Support\TeamChatPush::send($d['chat_id'], $d['message_id'], $d['sender_id'], $d['mentions'] ?? []);
        return response()->json(['ok' => true]);
    })->middleware('throttle:1200,1');

    // ── Public website chat widget (called from customer sites) ──
    Route::prefix('public/widget')->middleware(['widget.cors'])->group(function () {
        Route::get('/{key}.js',        [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'script']);
        Route::get('/{key}/bootstrap', [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'bootstrap']);
        Route::match(['post', 'options'], '/{key}/chat', [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'chat'])
            ->middleware('throttle:30,1');
        Route::match(['get', 'options'],  '/{key}/history', [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'history'])->middleware('throttle:60,1');
        Route::match(['post', 'options'], '/{key}/live/start',   [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'liveStart'])->middleware('throttle:10,1');
        Route::match(['post', 'options'], '/{key}/live/upload',  [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'liveUpload'])->middleware('throttle:20,1');
        Route::match(['post', 'options'], '/{key}/live/confirm', [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'liveConfirm'])->middleware('throttle:10,1');
        Route::match(['get', 'options'],  '/{key}/live/poll',    [\App\Modules\Catalog\Http\Controllers\WidgetPublicController::class, 'livePoll'])->middleware('throttle:60,1');
    });
});



// Route::prefix('extension')->group(function () {
Route::post('/login', [ExtensionController::class, 'login']);
// Route::middleware('auth:api')->group(function () {
Route::get('/contacts', [ExtensionController::class, 'contacts']);
Route::get('/labels', [ExtensionController::class, 'labels']);
Route::get('/templates', [ExtensionController::class, 'templates']);
Route::post('/contacts-by-labels', [ExtensionController::class, 'contactsByLabels']);
Route::post('/send', [ExtensionController::class, 'send']); // calls Graph API, not DOM automation
        // });
    // });


// ═══════════════════════════════════════════════════════════════════════════
// WA Chat Module Routes (unichatwa)
// API_SEPARATION: these are Project B routes — unichatwa.univexa.in
// ═══════════════════════════════════════════════════════════════════════════

// ── Public WA Cloud Api Service ──────────────────────────────────────────────
// No path token — the Authorization: Bearer <api_token> header alone (matched
// against wa_cloud_otp_services.api_token, which is globally unique) identifies
// and authenticates the company's service. Declared BEFORE the wa-chat group
// below so the literal "wa-cloud" prefix wins over that group's {waChatToken}
// wildcard (its regex [A-Za-z0-9_\-]+ would otherwise also match "wa-cloud").
Route::prefix('v1/wa-cloud')->middleware('api.service.live')->group(function () {
    Route::post('otp/send',                  [WaCloudApiPublicController::class, 'publicSend']);
    Route::post('otp/verify',                [WaCloudApiPublicController::class, 'publicVerify']);
    Route::post('otp/resend',                [WaCloudApiPublicController::class, 'publicResend']);
    Route::post('api-service/utility-send',  [WaCloudApiPublicController::class, 'publicUtilitySend']);
    Route::post('api-service/invoice-share', [WaCloudApiPublicController::class, 'publicInvoiceShare']);
});

// ── Public Api Service ───────────────────────────────────────────────────────
// The {waChatToken} path segment is the company's Company.wa_chat_token — it
// identifies the company. The Authorization: Bearer <api_token> header (checked
// against wa_otp_services.api_token for that company) authenticates the service.
Route::prefix('v1/{waChatToken}')
    ->where(['waChatToken' => '[A-Za-z0-9_\-]+'])
    ->middleware('api.service.live')
    ->group(function () {
        Route::post('otp/send',   [WaOtpPublicController::class, 'publicSend']);
        Route::post('otp/verify', [WaOtpPublicController::class, 'publicVerify']);
        Route::post('otp/resend', [WaOtpPublicController::class, 'publicResend']);
        Route::post('api-service/utility-send',  [WaOtpPublicController::class, 'publicUtilitySend']);
        Route::post('api-service/invoice-share', [WaOtpPublicController::class, 'publicInvoiceShare']);
    });

// ── WAHA session webhook receiver (public — called by WAHA server) ──
Route::post('v1/waha/webhook', [WahaSessionController::class, 'webhook']);

// ── Frontend crash reports (public — a crash can happen before login) ──
Route::post('v1/frontend-errors', [\App\Http\Controllers\FrontendErrorController::class, 'store'])
    ->middleware('throttle:30,1');

// ── Protected WA Chat routes ─────────────────────────────────────────────
// Baileys button gateway: the company's own session (connect / status / channel switch / disconnect)
Route::prefix('v1/baileys')->middleware(['jwt.auth', 'company.active'])->group(function () {
    $c = \App\Modules\Flow\Http\Controllers\BaileysSessionController::class;
    Route::get('session',    [$c, 'show']);
    Route::post('session',   [$c, 'connect']);
    Route::put('channel',    [$c, 'channel']);
    Route::delete('session', [$c, 'destroy']);
});

Route::prefix('v1')->middleware(['jwt.auth', 'module.gate', 'screen.gate'])->group(function () {

    // Gateway API-key status / reconnect — must stay reachable even with an expired
    // token, since reconnecting IS how a company recovers from that exact state.
    Route::get('waha/token',            [WahaSessionController::class, 'tokenStatus']);
    Route::post('waha/token/reconnect', [WahaSessionController::class, 'reconnectToken']);
        // ->middleware('permission:settings.manage');

    // This company's own slice of the gateway's audit trail (see WahaSessionController::auditLog
    // for why this can't just proxy /api/audit directly — the gateway key is OPERATOR-role).
    Route::get('waha/audit', [WahaSessionController::class, 'auditLog'])
        ->middleware('wa_chat.valid');

    // Company-scoped WA Chat analytics (aggregates per-session gateway stats)
    Route::get('wa-chat/analytics', [WaChatAnalyticsController::class, 'index'])
        ->middleware('wa_chat.valid');

    // Extra dashboard blocks: conversation KPIs, wallet, API usage, campaigns, recent activity, team
    Route::get('wa-chat/dashboard', [\App\Modules\WaChat\Http\Controllers\WaChatDashboardController::class, 'index'])
        ->middleware('wa_chat.valid');

    // Sessions
    Route::prefix('waha/sessions')->middleware(['wa_chat.valid', 'permission:wa_chat.sessions.view'])->group(function () {
        Route::get('/',              [WahaSessionController::class, 'index']);
        Route::get('/health',        [WahaSessionController::class, 'health']);
        Route::get('/limits',        [WahaSessionController::class, 'limits']);
        Route::get('/{id}',          [WahaSessionController::class, 'show']);
        Route::get('/{id}/qr',       [WahaSessionController::class, 'qr']);

        Route::middleware('permission:wa_chat.sessions.manage')->group(function () {
            Route::post('/',             [WahaSessionController::class, 'store'])->middleware('plan.limit:wa_sessions');
            Route::patch('/{id}',        [WahaSessionController::class, 'update']);
            Route::post('/{id}/start',   [WahaSessionController::class, 'start']);
            Route::post('/{id}/stop',    [WahaSessionController::class, 'stop']);
            Route::post('/{id}/logout',  [WahaSessionController::class, 'logout']);
            Route::post('/{id}/force-kill',   [WahaSessionController::class, 'forceKill']);
            Route::post('/{id}/pairing-code', [WahaSessionController::class, 'pairingCode']);
            Route::delete('/{id}',       [WahaSessionController::class, 'destroy']);
        });

        // WA contacts (see docs.open-wa.org/api-reference/contacts) — proxy + sync into
        // this company's own CRM contacts/labels.
        Route::get('/{id}/contacts',                  [WahaContactController::class, 'contacts']);
        Route::get('/{id}/contacts/check/{number}',   [WahaContactController::class, 'checkContactExists']);
        Route::get('/{id}/contacts/{contactId}/profile-picture', [WahaContactController::class, 'contactProfilePicture']);
        Route::get('/{id}/labels',                    [WahaContactController::class, 'labels']);

        Route::middleware('permission:wa_chat.sessions.manage')->group(function () {
            Route::post('/{id}/contacts/sync',                [WahaContactController::class, 'syncAllContacts']);
            Route::post('/{id}/contacts/{contactId}/sync',    [WahaContactController::class, 'syncContact']);
            Route::post('/{id}/contacts/{contactId}/block',   [WahaContactController::class, 'blockContact']);
            Route::delete('/{id}/contacts/{contactId}/block', [WahaContactController::class, 'unblockContact']);
            Route::post('/{id}/labels/sync',                  [WahaContactController::class, 'syncLabels']);
        });
    });

    // WA Groups proxy (calls WAHA)
    Route::prefix('waha')->middleware('wa_chat.valid')->group(function () {
        // What WA Chat conversations are about (lead enquiry / technical / …) — settings route first so it is not read as {id}
        $topics = \App\Modules\WaChat\Http\Controllers\ConversationTopicController::class;
        Route::get('topics/settings',                     [$topics, 'settings'])->middleware('permission:wa_chat.chats.view');
        Route::put('topics/settings',                     [$topics, 'saveSettings'])->middleware('permission:wa_chat.chats.manage');
        Route::get('topics',                              [$topics, 'index'])->middleware('permission:wa_chat.chats.view');
        Route::put('topics/{id}',                         [$topics, 'update'])->whereNumber('id')->middleware('permission:wa_chat.chats.manage');

        Route::get('groups',                              [WahaSessionController::class, 'groups']);
        Route::post('groups',                             [WahaSessionController::class, 'createGroup']);
        Route::post('groups/join',                        [WahaSessionController::class, 'joinGroup']);
        Route::get('groups/join-info',                    [WahaSessionController::class, 'getJoinInfo']);

        Route::get('group/info',                          [WahaSessionController::class, 'groupInfo']);
        Route::get('group/participants',                  [WahaSessionController::class, 'groupParticipants']);
        Route::post('group/participants/add',             [WahaSessionController::class, 'addParticipants']);
        Route::delete('group/participants/remove',        [WahaSessionController::class, 'removeParticipants']);
        Route::post('group/participants/promote',         [WahaSessionController::class, 'promoteParticipants']);
        Route::post('group/participants/demote',          [WahaSessionController::class, 'demoteParticipants']);
        Route::put('group/subject',                       [WahaSessionController::class, 'updateGroupSubject']);
        Route::put('group/description',                   [WahaSessionController::class, 'updateGroupDescription']);
        Route::get('group/invite-code',                   [WahaSessionController::class, 'getGroupInviteCode']);
        Route::post('group/invite-code/revoke',           [WahaSessionController::class, 'revokeGroupInviteCode']);
        Route::post('group/leave',                        [WahaSessionController::class, 'leaveGroup']);
        Route::get('group/membership-requests',           [WahaSessionController::class, 'getMembershipRequests']);
        Route::post('group/membership-requests/approve',  [WahaSessionController::class, 'approveMembershipRequests']);
        Route::post('group/membership-requests/reject',   [WahaSessionController::class, 'rejectMembershipRequests']);
        Route::get('group/picture',                       [WahaSessionController::class, 'getGroupPicture']);
        Route::delete('group/picture',                    [WahaSessionController::class, 'deleteGroupPicture']);
        Route::get('group/settings',                      [WahaSessionController::class, 'getGroupSettings']);
        Route::put('group/settings',                      [WahaSessionController::class, 'updateGroupSettings']);
    });

    // When WhatsApp confirmed each message (+ what it cost) — for the Webhook Logs page
    Route::post('waha/message-delivery', [\App\Modules\WaChat\Http\Controllers\MessageDeliveryController::class, 'show'])->middleware('wa_chat.valid');

    // Webhook configs
    Route::prefix('waha/webhooks')->middleware('wa_chat.valid')->group(function () {
        Route::get('/',          [WahaWebhookConfigController::class, 'index']);
        Route::post('/',         [WahaWebhookConfigController::class, 'store']);
        Route::patch('/{id}',    [WahaWebhookConfigController::class, 'update']);
        Route::delete('/{id}',   [WahaWebhookConfigController::class, 'destroy']);
        Route::post('/{id}/test',[WahaWebhookConfigController::class, 'test']);
    });

    // Message Sender
    Route::prefix('message-sender')->middleware('wa_chat.valid')->group(function () {
        Route::get('/',              [MessageSenderController::class, 'index']);
        Route::post('/',             [MessageSenderController::class, 'store']);
        Route::get('/stats',         [MessageSenderController::class, 'stats']);
        Route::get('/limits',        [MessageSenderController::class, 'limits']);
        Route::post('/test-send',    [MessageSenderController::class, 'testSend']);
        Route::post('/jobs',         [MessageSenderController::class, 'recordCompleted']);
        Route::get('/{id}',          [MessageSenderController::class, 'show']);
        Route::post('/{id}/launch',  [MessageSenderController::class, 'launch']);
        Route::post('/{id}/pause',   [MessageSenderController::class, 'pause']);
        Route::post('/{id}/resume',  [MessageSenderController::class, 'resume']);
        Route::post('/{id}/stop',    [MessageSenderController::class, 'stop']);
        Route::post('/{id}/resend-failed', [MessageSenderController::class, 'resendFailed']);
        Route::delete('/{id}',       [MessageSenderController::class, 'destroy']);
    });

    // Media Library
    Route::prefix('media-library')->middleware('wa_chat.valid')->group(function () {
        Route::get('/',               [MediaLibraryController::class, 'index']);
        Route::post('/upload',        [MediaLibraryController::class, 'upload']);
        Route::post('/bulk/move',     [MediaLibraryController::class, 'bulkMove']);
        Route::post('/bulk/copy',     [MediaLibraryController::class, 'bulkCopy']);
        Route::post('/bulk/delete',   [MediaLibraryController::class, 'bulkDestroy'])->middleware('permission:wa_chat.message_sender.manage');
        Route::patch('/{id}/rename',  [MediaLibraryController::class, 'rename']);
        Route::patch('/{id}/move',    [MediaLibraryController::class, 'move']);
        Route::post('/{id}/copy',     [MediaLibraryController::class, 'copy']);
        Route::delete('/{id}',        [MediaLibraryController::class, 'destroy']);
        // Folder management
        Route::get('/folders',        [MediaFolderController::class, 'index']);
        Route::post('/folders',       [MediaFolderController::class, 'store']);
        Route::patch('/folders/{id}', [MediaFolderController::class, 'update']);
        Route::delete('/folders/{id}',[MediaFolderController::class, 'destroy']);
    });

    // WA Chat Templates
    // Templates: reading is also open to whoever can use the Message Sender (it picks a template); changing needs the templates permission, and a DELETE is checked as templates.delete
    Route::prefix('wa-chat-templates')->middleware('wa_chat.valid')->group(function () {
        Route::middleware('permission:wa_chat.templates.view,wa_chat.templates.manage,wa_chat.message_sender.view')->group(function () {
            Route::get('/',        [WaChatTemplateController::class, 'index']);
            Route::get('/{id}',    [WaChatTemplateController::class, 'show']);
        });
        Route::middleware('permission:wa_chat.templates.manage')->group(function () {
            Route::post('/',       [WaChatTemplateController::class, 'store']);
            Route::patch('/{id}',  [WaChatTemplateController::class, 'update']);
            Route::delete('/{id}', [WaChatTemplateController::class, 'destroy']);
        });
    });

    // OTP Service (management — protected)
    Route::prefix('otp-service')->group(function () {
        Route::get('/',                      [WaOtpServiceController::class, 'show']);
        Route::post('/',                     [WaOtpServiceController::class, 'storeOrUpdate']);
        Route::post('/reset-token',          [WaOtpServiceController::class, 'resetToken']);
        Route::post('/signing-secret',       [WaOtpServiceController::class, 'signingSecret']);
        Route::post('/stop-token',           [WaOtpServiceController::class, 'stopToken']);
        Route::post('/test-send',            [WaOtpServiceController::class, 'testSend']);
        Route::get('/logs',                  [WaOtpServiceController::class, 'logs']);

        // Named API configs (Auth OTP API / Utility / Invoice Share tabs)
        Route::get('/configs',              [WaOtpServiceController::class, 'configs']);
        Route::post('/configs',             [WaOtpServiceController::class, 'storeConfig']);
        Route::patch('/configs/{id}',       [WaOtpServiceController::class, 'updateConfig']);
        Route::delete('/configs/{id}',      [WaOtpServiceController::class, 'destroyConfig']);
        Route::get('/configs/{id}/stats',   [WaOtpServiceController::class, 'configStats']);
        Route::get('/prebuilt-templates',   [WaOtpServiceController::class, 'prebuiltTemplates']);
        Route::get('/sessions',             [WaOtpServiceController::class, 'sessions']);

        Route::post('/utility-send',         [WaOtpServiceController::class, 'utilityMessageSend']);
        Route::post('/invoice-share',        [WaOtpServiceController::class, 'invoiceShare']);
    });

    // WA Cloud OTP Service (management — protected). Independent of the wa-chat
    // "otp-service" block above: own tables, own controller, sends via Meta.
    // wa_cloud.view/manage already existed in the catalogue but were never referenced anywhere
    // in this file — every WA Cloud settings/analytics/automation route below was reachable by
    // any authenticated staff member regardless of role.
    Route::prefix('wa-cloud/otp-service')->middleware(['company.active', 'permission:wa_cloud.view'])->group(function () {
        Route::get('/',            [WaCloudApiServiceController::class, 'show']);
        Route::get('/logs',        [WaCloudApiServiceController::class, 'logs']);
        Route::get('/prebuilt-templates',   [WaCloudApiConfigController::class, 'prebuiltTemplates']);
        Route::get('/configs',              [WaCloudApiConfigController::class, 'index']);
        Route::get('/configs/{id}/stats',   [WaCloudApiConfigController::class, 'stats']);

        Route::middleware('permission:wa_cloud.manage')->group(function () {
            Route::post('/',           [WaCloudApiServiceController::class, 'storeOrUpdate']);
            Route::post('/reset-token', [WaCloudApiServiceController::class, 'resetToken']);
            Route::post('/stop-token',  [WaCloudApiServiceController::class, 'stopToken']);
            Route::post('/test-send',   [WaCloudApiServiceController::class, 'testSend']);
            Route::post('/configs',             [WaCloudApiConfigController::class, 'store']);
            Route::patch('/configs/{id}',       [WaCloudApiConfigController::class, 'update']);
            Route::delete('/configs/{id}',      [WaCloudApiConfigController::class, 'destroy']);
            Route::post('/configs/{id}/submit', [WaCloudApiConfigController::class, 'submit']);
            Route::post('/configs/{id}/sync',   [WaCloudApiConfigController::class, 'sync']);
            Route::post('/configs/{id}/upload-header-media',   [WaCloudApiConfigController::class, 'uploadHeaderMedia']);
            Route::delete('/configs/{id}/delete-header-media', [WaCloudApiConfigController::class, 'deleteHeaderMedia']);
        });
    });

    // WA Cloud → Inbox Analytics (messages + calls + conversations, filterable)
    Route::prefix('wa-cloud/inbox-analytics')->middleware(['company.active', 'permission:wa_cloud.view'])->group(function () {
        Route::get('/',       [WaCloudInboxAnalyticsController::class, 'summary']);
        Route::get('/agents', [WaCloudInboxAnalyticsController::class, 'agents']);
    });

    // WA Cloud → Reply routing: how an incoming message is answered (chatbot / AI agent / handover / auto-reply), per number or all
    Route::prefix('wa-cloud/reply-routes')->middleware(['company.active', 'permission:wa_cloud.view'])->group(function () {
        Route::get('/',          [WaCloudReplyRouteController::class, 'index']);
        Route::get('/options',   [WaCloudReplyRouteController::class, 'options']);
        Route::get('/analytics', [WaCloudReplyRouteController::class, 'analytics']);
        Route::middleware('permission:wa_cloud.manage')->group(function () {
            Route::post('/seed-samples', [WaCloudReplyRouteController::class, 'seedSamples']);
            Route::post('/',            [WaCloudReplyRouteController::class, 'store']);
            Route::patch('/{id}',       [WaCloudReplyRouteController::class, 'update']);
            Route::delete('/{id}',      [WaCloudReplyRouteController::class, 'destroy']);
            Route::post('/{id}/toggle', [WaCloudReplyRouteController::class, 'toggle']);
        });
    });

    // WA Cloud → Automation Rules (own tables — separate from /wa-agent/automations)
    Route::prefix('wa-cloud/automations')->middleware(['company.active', 'permission:wa_cloud.view'])->group(function () {
        Route::get('/',             [WaCloudAutomationController::class, 'index']);
        Route::get('/logs',         [WaCloudAutomationController::class, 'logs']);
        Route::get('/{id}',         [WaCloudAutomationController::class, 'show']);

        Route::middleware('permission:wa_cloud.manage')->group(function () {
            Route::post('/seed-samples', [WaCloudAutomationController::class, 'seedSamples']);
            Route::post('/',            [WaCloudAutomationController::class, 'store']);
            Route::patch('/{id}',       [WaCloudAutomationController::class, 'update']);
            Route::delete('/{id}',      [WaCloudAutomationController::class, 'destroy']);
            Route::post('/{id}/toggle', [WaCloudAutomationController::class, 'toggleActive']);
        });
    });

    // Data Export — bulk chat/contact/group export was previously reachable by any authenticated
    // user with no permission check and no company.active scoping at all.
    Route::prefix('wa-export')->middleware('permission:reports.manage')->group(function () {
        Route::get('/',                  [WaExportController::class, 'listJobs']);
        Route::post('/chats',            [WaExportController::class, 'exportChats']);
        Route::post('/contacts',         [WaExportController::class, 'exportContacts']);
        Route::post('/groups',           [WaExportController::class, 'exportGroups']);
        Route::post('/label-chats',      [WaExportController::class, 'exportLabelChats']);
        Route::post('/group-members',    [WaExportController::class, 'exportGroupMembers']);
        Route::get('/{id}/download',     [WaExportController::class, 'download']);
        Route::delete('/{id}',           [WaExportController::class, 'destroy']);
    });

    // WA Agent routes below were previously reachable by any authenticated user with no
    // permission check at all, despite the wa_agent.* catalogue keys already existing.

    // WA Agent — Automation Rules
    Route::prefix('wa-agent/automations')->middleware('permission:wa_agent.automations.view')->group(function () {
        Route::get('/',                  [AutomationController::class, 'index']);
        Route::get('/logs',              [AutomationController::class, 'logs']);
        Route::get('/ai-status',         [AutomationController::class, 'aiStatus']);
        Route::get('/{id}',              [AutomationController::class, 'show']);

        Route::middleware('permission:wa_agent.automations.manage')->group(function () {
            Route::post('/',                 [AutomationController::class, 'store']);
            Route::patch('/{id}',            [AutomationController::class, 'update']);
            Route::delete('/{id}',           [AutomationController::class, 'destroy']);
            Route::post('/{id}/toggle',      [AutomationController::class, 'toggleActive']);
        });
    });

    // WA Agent — Knowledge Base
    Route::prefix('wa-agent/knowledge-base')->middleware('permission:wa_agent.knowledge.view')->group(function () {
        Route::get('/',                  [KnowledgeBaseController::class, 'index']);
        Route::get('/{id}',              [KnowledgeBaseController::class, 'show']);

        Route::middleware('permission:wa_agent.knowledge.manage')->group(function () {
            Route::post('/',                 [KnowledgeBaseController::class, 'store']);
            Route::post('/upload',           [KnowledgeBaseController::class, 'upload']);
            Route::post('/sync-catalog',         [KnowledgeBaseController::class, 'syncFromCatalog']);
            Route::post('/sync-company-details', [KnowledgeBaseController::class, 'syncFromCompanyDetails']);
            Route::post('/sync-flow-builder',    [KnowledgeBaseController::class, 'syncFromFlowBuilder']);
            Route::patch('/{id}',            [KnowledgeBaseController::class, 'update']);
            Route::delete('/{id}',           [KnowledgeBaseController::class, 'destroy']);
            Route::post('/{id}/reprocess',   [KnowledgeBaseController::class, 'reprocess']);
        });
    });

    // WA Agent — Pipelines
    Route::prefix('wa-agent/pipelines')->middleware('permission:wa_agent.pipelines.view')->group(function () {
        Route::get('/',                  [PipelineController::class, 'index']);
        Route::get('/{id}',              [PipelineController::class, 'show']);
        Route::get('/{id}/runs',         [PipelineController::class, 'runs']);

        Route::middleware('permission:wa_agent.pipelines.manage')->group(function () {
            Route::post('/',                 [PipelineController::class, 'store']);
            Route::patch('/{id}',            [PipelineController::class, 'update']);
            Route::delete('/{id}',           [PipelineController::class, 'destroy']);
            Route::post('/{id}/run',         [PipelineController::class, 'run']);
        });
    });

    // WA Agent — Playbook (per-company agent configuration)
    Route::prefix('wa-agent/playbook')->middleware('permission:wa_agent.ai.view')->group(function () {
        Route::get('/',            [AgentPlaybookController::class, 'index']);

        Route::middleware('permission:wa_agent.ai.manage')->group(function () {
            Route::post('/',           [AgentPlaybookController::class, 'store']);
            Route::patch('/{id}',      [AgentPlaybookController::class, 'update']);
            Route::post('/{id}/toggle',[AgentPlaybookController::class, 'toggle']);
            Route::delete('/{id}',     [AgentPlaybookController::class, 'destroy']);
        });
    });

    // WA Agent — AI schedule (always-on vs scheduled hours), per WA Chat session / WA Cloud
    // number / Instagram account
    Route::prefix('wa-agent/ai-schedule')->middleware('permission:wa_agent.ai.view')->group(function () {
        Route::get('/',                          [AiScheduleController::class, 'index']);
        Route::patch('/wa/{sessionId}',           [AiScheduleController::class, 'updateWaSchedule'])->middleware('permission:wa_agent.ai.manage');
        Route::patch('/instagram/{accountId}',    [AiScheduleController::class, 'updateInstagramSchedule'])->middleware('permission:wa_agent.ai.manage');
    });

    // WA Agent — AI Agent
    Route::prefix('wa-agent')->middleware('permission:wa_agent.ai.view')->group(function () {
        Route::get('/dashboard',         [\App\Modules\Analytics\Http\Controllers\SectionDashboardController::class, 'aiAgent']);
        Route::get('/available-models',  [AiAgentController::class, 'availableModels']);
        Route::get('/ai-settings',       [AiAgentController::class, 'aiSettings']);
        Route::get('/sessions',          [AiAgentController::class, 'sessions']);
        Route::get('/sessions/{id}',     [AiAgentController::class, 'sessionDetail']);
        Route::get('/stats',             [AiAgentController::class, 'stats']);

        Route::middleware('permission:wa_agent.ai.manage')->group(function () {
            Route::post('/ask',              [AiAgentController::class, 'ask']);
            Route::post('/voice-test',       [AiAgentController::class, 'voiceTest']);
            Route::post('/config',           [AiAgentController::class, 'saveConfig']);
            Route::post('/sessions/{id}/close',    [AiAgentController::class, 'closeSession']);
            Route::post('/sessions/{id}/transfer', [AiAgentController::class, 'transferSession']);
        });
    });

    // Portal assistant ("Ask in portal") — any authenticated company user
    Route::prefix('portal-assistant')->middleware('throttle:30,1')->group(function () {
        Route::get('/status', [PortalAssistantController::class, 'status']);
        Route::post('/ask',   [PortalAssistantController::class, 'ask']);
    });

    // Meta AI / Conversation Intelligence
    Route::prefix('meta-ai')->group(function () {
        Route::get('/config',                     [MetaAiController::class, 'getConfig']);
        Route::post('/config',                    [MetaAiController::class, 'saveConfig']);
        Route::get('/analyses',                   [MetaAiController::class, 'index']);
        Route::get('/analyses/{contactId}',       [MetaAiController::class, 'byContact']);
        Route::get('/lead-scores',                [MetaAiController::class, 'leadScores']);
        Route::get('/conversion-events',          [MetaAiController::class, 'conversionEvents']);
        Route::post('/analyze-now/{contactId}',   [MetaAiController::class, 'analyzeNow']);
        Route::post('/test-analysis',             [MetaAiController::class, 'testAnalysis']);
        Route::get('/stats',                      [MetaAiController::class, 'stats']);
        Route::get('/hot-lead-alerts',            [MetaAiController::class, 'hotLeadAlerts']);
    });

    // Contact intelligence profile
    Route::get('/contacts/{id}/intelligence',     [MetaAiController::class, 'contactProfile']);

    // Settings — Company API Keys (OpenAI/Anthropic/Google AI provider keys). Previously
    // reachable by any authenticated staff member — wired onto the existing wa_chat.api_keys.*
    // catalogue keys, which were seeded but never referenced anywhere in this file.
    // These are the company's AI provider keys, so whoever manages the AI Agent (wa_agent.ai.manage) can use them too — not only the WA Chat API-keys roles
    Route::prefix('settings/api-keys')->middleware('permission:wa_chat.api_keys.view,wa_agent.ai.manage')->group(function () {
        Route::get('/',                      [CompanyApiKeyController::class, 'index']);

        Route::middleware('permission:wa_chat.api_keys.manage,wa_agent.ai.manage')->group(function () {
            Route::post('/test',                 [CompanyApiKeyController::class, 'testKey']);
            Route::post('/',                     [CompanyApiKeyController::class, 'store']);
            Route::patch('/{id}',                [CompanyApiKeyController::class, 'update']);
            Route::delete('/{id}',               [CompanyApiKeyController::class, 'destroy']);
            Route::post('/{id}/verify',          [CompanyApiKeyController::class, 'verify']);
            Route::post('/{id}/set-active',      [CompanyApiKeyController::class, 'setActive']);
        });
    });
});
