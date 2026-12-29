<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        channels: __DIR__ . '/../routes/channels.php',
        health: '/up',
        then: function () {
            require __DIR__ . '/../routes/app_mirror.php';
            \Illuminate\Support\Facades\Route::group([], __DIR__ . '/../routes/mcp.php');   // MCP connector: OAuth discovery/register/authorize/token + /mcp, at the host root
        },   // /api/v1/app/* twins of every api/v1 route, for the Flutter app
    )
    ->withCommands([
        \App\Modules\WaChat\Console\Commands\ProcessScheduledMessages::class,
        \App\Modules\Google\Console\SyncGoogleSheets::class,
        \App\Modules\WaChat\Console\Commands\ProcessAutomations::class,
        \App\Modules\WaChat\Console\Commands\CheckWaChatBilling::class,
        \App\Modules\WaChat\Console\Commands\ProcessFollowUps::class,
        \App\Modules\WaChat\Console\Commands\ResetMonthlyUsage::class,
        \App\Console\Commands\UpdateConversationSummaries::class,
        \App\Console\Commands\RecalculateLeadScores::class,
        \App\Console\Commands\CleanupOldAnalyses::class,
        \App\Console\Commands\SetupExistingCompanies::class,
        \App\Modules\WaCloud\Console\Commands\RunWaCloudAutomations::class,
        \App\Modules\Campaign\Console\Commands\DispatchScheduledCampaigns::class,
        \App\Modules\Campaign\Console\Commands\AutoRetryCappedContacts::class,
        \App\Modules\Campaign\Console\Commands\BackfillFailureReasons::class,
        \App\Modules\Campaign\Console\Commands\ExpireFlowSessions::class,
        \App\Console\Commands\PruneLogs::class,
    ])
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        // WA Chat (open-wa) Message Sender campaigns that are due -> queue ProcessMessageSenderJob
        $schedule->command('wa-chat:dispatch-scheduled-messages')->everyMinute();
        // WA Cloud (Meta API) campaigns that are due -> launch -> ProcessCampaignBatch on the 'campaigns' queue
        $schedule->command('wa-cloud:dispatch-scheduled-campaigns')->everyMinute()->withoutOverlapping();
        // Marketing-capped (131049) numbers whose wait time has passed -> retried once automatically
        $schedule->command('wa-cloud:auto-retry-capped')->everyTenMinutes()->withoutOverlapping();
        $schedule->command('wa-cloud:expire-flow-sessions')->everyFiveMinutes()->withoutOverlapping();
        // Ticks every 5 min; each sync only actually fires once its own cadence
        // (as fast as every 10 minutes) is due — see GoogleSheetSync::isDue().
        $schedule->command('google:sync-sheets')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('wachat:process-automations')->everyFiveMinutes();
        $schedule->command('wachat:process-followups')->everyFifteenMinutes();
        $schedule->command('ai:reset-monthly-tokens')->monthlyOn(1, '00:00');
        $schedule->command('ai:update-summaries')->everySixHours();
        $schedule->command('ai:recalculate-scores')->dailyAt('02:00');
        $schedule->command('ai:cleanup-analyses')->weeklyOn(0, '03:00');
        $schedule->command('logs:prune')->dailyAt('03:30');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Log viewer clear button is guarded by LOG_VIEWER_KEY instead of a session.
        $middleware->validateCsrfTokens(except: ['backend/logs/clear']);
        // Behind nginx/TLS termination: trust X-Forwarded-Proto so url() emits https
        // (otherwise the widget embed gets http:// URLs -> blocked as mixed content).
        $middleware->trustProxies(at: '*');
        //
        // ── Global API middleware ──────────────────────────────────────────────
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\ViewAsReadOnly::class,
            \App\Http\Middleware\LogApiRequest::class,
        ]);


        // ── Named middleware aliases ───────────────────────────────────────────
        $middleware->alias([
            // Auth
            'jwt.auth'       => \App\Modules\Auth\Http\Middleware\JwtMiddleware::class,
            'jwt.refresh'    => \PHPOpenSourceSaver\JWTAuth\Http\Middleware\RefreshToken::class,
            'mcp.auth'       => \App\Mcp\Http\McpAuthenticate::class,   // MCP connector bearer token (/mcp)
            'superadmin'     => \App\Http\Middleware\SuperAdmin::class,
            'superadmin.only'=> \App\Http\Middleware\SuperAdminOnly::class,
            'company.active' => \App\Modules\Auth\Http\Middleware\EnsureCompanyActive::class,
            'permission'     => \App\Modules\Auth\Http\Middleware\CheckPermission::class,
            'company.wide'   => \App\Modules\Auth\Http\Middleware\CompanyWide::class,
            'plan.limit'      => \App\Http\Middleware\PlanLimitMiddleware::class,
            'plan.monthly_limit' => \App\Http\Middleware\PlanMonthlyLimitMiddleware::class,
            'plan.feature'    => \App\Http\Middleware\PlanFeatureMiddleware::class,
            'module.gate'     => \App\Http\Middleware\ModuleGate::class,
            'screen.gate'     => \App\Http\Middleware\ScreenGate::class,       // web sections hidden by superadmin / company / per-staff
            'advanced'        => \App\Http\Middleware\AdvancedAccess::class,    // team-head / manage-only endpoints
            'wa_chat.valid'   => \App\Modules\WaChat\Http\Middleware\EnsureWaChatTokenValid::class,

            // Public Lead API — bearer token (lead.api:read | lead.api:write)
            'lead.api'       => \App\Http\Middleware\LeadApiAuth::class,
            'api.service.live' => \App\Http\Middleware\ApiServiceCompanyLive::class,

            // OTP external API key auth
            'otp.auth'       => \App\Modules\Otp\Http\Middleware\OtpApiAuth::class,

            // Public website chat widget (cross-origin)
            'widget.cors'    => \App\Http\Middleware\WidgetCors::class,
        ]);
    })
    ->withProviders([
        // ── Module Service Providers ───────────────────────────────────────────
        \App\Modules\Auth\AuthServiceProvider::class,
        \App\Modules\Staff\StaffServiceProvider::class,
        \App\Modules\Contact\ContactServiceProvider::class,
        \App\Modules\Flow\FlowServiceProvider::class,
        \App\Modules\BaileysButtons\BaileysButtonsServiceProvider::class,
        \App\Modules\Wallet\WalletServiceProvider::class,
        \App\Modules\Campaign\CampaignServiceProvider::class,
        \App\Modules\Lead\LeadServiceProvider::class,
        \App\Modules\Otp\OtpServiceProvider::class,
        \App\Modules\Webhook\WebhookServiceProvider::class,
        \App\Modules\Analytics\AnalyticsServiceProvider::class,
        \App\Modules\Settings\SettingsServiceProvider::class,
    ])
    ->withExceptions(function (Exceptions $exceptions): void {

        // Company-scoped bug tracking — every real exception (not routine 401/403/404/422s)
        // is stashed in error_logs tagged with whichever company/user hit it, so superadmin
        // can see "what bug did this company run into" instead of grepping the shared log file.
        $exceptions->report(function (\Throwable $e): void {
            $routine = [
                \Illuminate\Validation\ValidationException::class,
                \Illuminate\Auth\AuthenticationException::class,
                \Illuminate\Auth\Access\AuthorizationException::class,
                \Illuminate\Database\Eloquent\ModelNotFoundException::class,
                \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
                \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class,
                \App\Modules\Contact\Exceptions\ContactException::class,   // "contact already exists" etc. — a refusal the person is told about, not a fault
                \App\Modules\Auth\Exceptions\AuthException::class,   // "Invalid email or password" etc. — a sign-in refusal, not a fault
                \Symfony\Component\Console\Exception\ExceptionInterface::class,   // a mistyped artisan option ("--apply does not exist") — a command-line typo, not an app error
            ];
            foreach ($routine as $class) {
                if ($e instanceof $class) {
                    return;
                }
            }
            // abort(403/409/422 …) is the app saying no on purpose; only 5xx are faults
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $e->getStatusCode() < 500) {
                return;
            }

            try {
                $request = request();
                $user = \App\Support\ErrorActor::user();   // the company and staff member who hit it (null only for a signed-out request)

                \App\Models\ErrorLog::create([
                    'company_id'      => $user?->company_id,
                    'user_id'         => $user?->id,
                    'actor_role'      => $user?->role?->name,
                    'client'          => \App\Models\ErrorLog::clientOf($request),
                    'user_agent'      => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                    'exception_class' => get_class($e),
                    'message'         => mb_substr($e->getMessage(), 0, 2000),
                    'file'            => $e->getFile(),
                    'line'            => $e->getLine(),
                    'trace'           => mb_substr($e->getTraceAsString(), 0, 8000),
                    'method'          => $request?->method(),
                    'url'             => $request ? mb_substr($request->fullUrl(), 0, 500) : null,
                    'status_code'     => method_exists($e, 'getStatusCode') ? $e->getStatusCode() : null,
                    'created_at'      => now(),
                ]);
            } catch (\Throwable) {
                // Error-logging must never itself throw.
            }
        });

        // Force JSON responses for API routes (and the MCP connector's root-level OAuth endpoints and /mcp)
        $exceptions->shouldRenderJsonWhen(
            fn(Request $request) => $request->is('api/*', 'oauth/*', '.well-known/*', 'mcp')
        );

        // Register module exception renderers
        $moduleExceptions = [
            \App\Modules\Auth\Exceptions\AuthException::class,
            \App\Modules\Staff\Exceptions\StaffException::class,
            \App\Modules\Contact\Exceptions\ContactException::class,
            \App\Modules\Flow\Exceptions\FlowException::class,
            \App\Modules\Wallet\Exceptions\WalletException::class,
            \App\Modules\Campaign\Exceptions\CampaignException::class,
            \App\Modules\Lead\Exceptions\LeadException::class,
            \App\Modules\Otp\Exceptions\OtpException::class,
        ];

        foreach ($moduleExceptions as $exceptionClass) {
            $exceptions->render(function (\Throwable $e, Request $request) use ($exceptionClass) {
                if ($e instanceof $exceptionClass) {
                    return $e->render($request);
                }

                return null;
            });
        }

        // Global API exception handler
        $exceptions->render(function (\Throwable $e, Request $request) {

            if (! $request->expectsJson() && ! $request->is('api/*', 'mcp')) {
                return null;
            }

            // A ready-made response thrown from middleware (e.g. a rate limiter's JSON 429): send it as is, as Laravel would.
            if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                return $e->getResponse();
            }

            if ($e instanceof \Illuminate\Validation\ValidationException) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => $e->errors(),
                ], 422);
            }

            // jwt-auth's own middleware (BaseMiddleware) throws UnauthorizedHttpException("Token has expired").
            // Without this it fell through to the generic 500 below, with no error_code — so the web app
            // never refreshed the token and every page loaded with empty data. Same contract as
            // App\Modules\Auth\Http\Middleware\JwtMiddleware: 401 + error_code the client understands.
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException
                || $e instanceof \PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException) {
                $msg  = strtolower($e->getMessage());
                $code = match (true) {
                    str_contains($msg, 'expired')                            => 'token_expired',
                    str_contains($msg, 'not provided') || str_contains($msg, 'could not be parsed') => 'token_missing',
                    default                                                  => 'token_invalid',
                };
                return response()->json(['message' => $code === 'token_expired' ? 'Token expired.' : 'Unauthenticated.', 'error_code' => $code], 401);
            }

            if ($e instanceof \Illuminate\Auth\AuthenticationException) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
                return response()->json([
                    'message' => 'Forbidden.',
                ], 403);
            }

            if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                return response()->json([
                    'message' => class_basename($e->getModel()) . ' not found.',
                ], 404);
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                // Laravel turns a failed route-model binding (e.g. /companies/3 with no such company) into this
                // same exception — say which model so it isn't mistaken for a missing route.
                $prev = $e->getPrevious();
                if ($prev instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                    return response()->json([
                        'message' => class_basename($prev->getModel()) . ' not found.',
                    ], 404);
                }

                return response()->json([
                    'message' => 'Route not found.',
                ], 404);
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException) {
                return response()->json([
                    'message' => 'Method not allowed.',
                ], 405);
            }

            // abort(403, '...') / abort(422, ...) etc. — keep the status the code asked for instead of
            // collapsing it into the generic 500 below.
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json([
                    'message' => $e->getMessage() ?: (\Symfony\Component\HttpFoundation\Response::$statusTexts[$e->getStatusCode()] ?? 'Error'),
                ], $e->getStatusCode(), $e->getHeaders());
            }

            if ($e instanceof \Illuminate\Database\QueryException) {
                \Illuminate\Support\Facades\Log::error($e);

                return response()->json([
                    'message' => 'Database error occurred.',
                ], 500);
            }

            if (config('app.debug')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'exception' => get_class($e),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => collect($e->getTrace())->take(5)->values(),
                ], 500);
            }

            return response()->json([
                'message' => 'Server error. Please try again later.',
            ], 500);
        });
        // ->withExceptions(function (Exceptions $exceptions): void {
        //     $exceptions->shouldRenderJsonWhen(
        //         fn (Request $request) => $request->is('api/*'),
        //     );
    })->create();
