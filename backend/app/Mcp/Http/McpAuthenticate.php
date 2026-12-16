<?php

namespace App\Mcp\Http;

use App\Mcp\OAuth\McpOAuthService;
use App\Models\Company;
use App\Models\McpOAuthGrant;
use App\Models\User;
use App\Support\Entitlements;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `mcp.auth`: bearer-token auth for /mcp. On every request, with nothing cached on the token, it checks:
 *   token active and unexpired → user exists, still in the grant's company, is_active → grant not older than "log out everywhere"
 *   → company not locked (suspended / cancelled / plan ended) → AI connectors switched on → plan includes ai_connector → staff AI access.
 * A missing or bad token is 401 with a WWW-Authenticate pointing at the protected-resource metadata; a policy refusal is 403 JSON
 * {message, error_code}. The company IP allowlist and idle timeout are deliberately not applied (the AI app calls from its own servers).
 *
 * Implements AuthenticatesRequests so Laravel's middleware priority runs it before throttle:mcp, which is keyed by the grant.
 */
class McpAuthenticate implements AuthenticatesRequests
{
    public function __construct(private McpOAuthService $oauth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        if (! is_string($bearer) || $bearer === '') {
            return $this->unauthorized('Sign in to Teamzo to use this connection.', 'token_missing');
        }

        $grant = $this->oauth->resolveAccessToken($bearer);
        $user = $grant ? User::find($grant->user_id) : null;
        if (! $grant || ! $user || (int) $user->company_id !== (int) $grant->company_id) {
            return $this->unauthorized('The access token is invalid or has expired.', 'token_invalid');
        }

        if ($deny = $this->refusal($grant, $user)) {
            return response()->json(['message' => $deny[0], 'error_code' => $deny[1]], 403);
        }

        McpOAuthGrant::whereKey($grant->id)->update(['last_used_at' => now()]);
        $grant->last_used_at = now();
        auth()->setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('mcp_grant', $grant);

        return $next($request);
    }

    /** @return array{0: string, 1: string}|null [message, error_code] */
    private function refusal(McpOAuthGrant $grant, User $user): ?array
    {
        if (! $user->is_active) {
            return ['Your Teamzo account is deactivated.', 'user_inactive'];
        }
        if ($user->sessions_revoked_at && (! $grant->created_at || $grant->created_at->lt($user->sessions_revoked_at))) {
            // Fail closed: a grant with no created_at cannot prove it postdates "log out everywhere".
            return ['You were signed out everywhere. Reconnect the AI app to Teamzo.', 'session_revoked'];
        }

        // Fresh from the database (no memo), same lock rule as the company-active check: suspended, cancelled, or plan/trial past its grace.
        $company = Company::find($grant->company_id);
        if (! $company || ($company->lockReason() !== null && ! $user->isSuperAdmin())) {
            return ['Your company account is not active. Please contact support or renew your plan.', 'company_inactive'];
        }
        if (! $company->ai_connectors_enabled) {
            return ['AI connectors are switched off for your company.', 'ai_connectors_disabled'];
        }
        Entitlements::forget();
        if (! $user->isSuperAdmin() && ! Entitlements::has($company, 'ai_connector')) {
            return ['AI connectors are not included in your plan.', 'module_not_available'];
        }
        if (! $user->canUseChannel('ai')) {
            return ['AI app access is disabled for your account.', 'ai_access_disabled'];
        }

        return null;
    }

    private function unauthorized(string $message, string $code): JsonResponse
    {
        $metadata = rtrim((string) config('app.url'), '/') . '/.well-known/oauth-protected-resource';

        return response()->json(['message' => $message, 'error_code' => $code], 401)
            ->header('WWW-Authenticate', 'Bearer resource_metadata="' . $metadata . '"');
    }
}
