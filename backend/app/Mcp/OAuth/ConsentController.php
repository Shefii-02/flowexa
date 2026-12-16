<?php

namespace App\Mcp\OAuth;

use App\Http\Controllers\Controller;
use App\Models\McpOAuthClient;
use App\Models\User;
use App\Support\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The SPA consent screen's API (/api/v1/oauth/*, behind jwt.auth only). */
class ConsentController extends Controller
{
    private const FIELDS = ['client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state'];

    public function client(Request $request): JsonResponse
    {
        $id = $request->query('client_id');
        $client = is_string($id) && $id !== '' ? McpOAuthClient::where('client_id', $id)->first() : null;
        if (! $client) {
            return response()->json(['message' => 'Unknown app.', 'error_code' => 'client_not_found'], 404);
        }
        $uris = (array) $client->redirect_uris;
        $wanted = $request->query('redirect_uri');
        $uri = is_string($wanted) && in_array($wanted, $uris, true) ? $wanted : ($uris[0] ?? '');
        return response()->json(['client_name' => $client->name, 'redirect_host' => (string) parse_url($uri, PHP_URL_HOST)]);
    }

    public function approve(Request $request, McpOAuthService $oauth): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $company = $user->company;
        if (! $company) {
            return $this->refuse('AI apps can only be connected to a company account.', 'no_company');
        }
        // Same lock rule (and super-admin exemption) as McpAuthenticate: suspended, cancelled, or plan/trial past its grace.
        if ($company->lockReason() !== null && ! $user->isSuperAdmin()) {
            return $this->refuse('Your company account is not active. Please contact support or renew your plan.', 'company_inactive');
        }
        if (! Entitlements::has($company, 'ai_connector')) {
            return $this->refuse('Your plan does not include AI connectors.', 'module_not_available');
        }
        if (! $company->ai_connectors_enabled) {
            return $this->refuse('AI connectors are switched off for your company.', 'ai_connectors_disabled');
        }
        if (! $user->canUseChannel('ai')) {
            return $this->refuse('AI app access is disabled for your account.', 'ai_access_disabled');
        }

        $scopes = $request->input('scopes', []);
        if (! is_array($scopes) || array_filter($scopes, fn ($s) => ! is_string($s)) || array_diff($scopes, McpOAuthService::SCOPES)) {
            return response()->json(['message' => 'Unknown scope requested.', 'error_code' => 'invalid_scope'], 422);
        }

        try {
            $client = $oauth->validateAuthorizeRequest($this->authorizeParams($request));
        } catch (OAuthException $e) {
            return $e->render();
        }

        $code = DB::transaction(function () use ($oauth, $user, $client, $request, $scopes) {
            $oauth->connect($user, $client, $scopes);
            return $oauth->issueCode($user, $client, $request->input('redirect_uri'), $request->input('code_challenge'), $scopes);
        });

        return response()->json(['redirect' => AuthorizeController::appendQuery($request->input('redirect_uri'), ['code' => $code, 'state' => $request->input('state')])])
            ->header('Cache-Control', 'no-store');
    }

    public function deny(Request $request, McpOAuthService $oauth): JsonResponse
    {
        try {
            $oauth->validateAuthorizeRequest($this->authorizeParams($request));
        } catch (OAuthException $e) {
            return $e->render();
        }
        return response()->json(['redirect' => AuthorizeController::appendQuery($request->input('redirect_uri'), ['error' => 'access_denied', 'state' => $request->input('state')])]);
    }

    private function authorizeParams(Request $request): array
    {
        return ['response_type' => 'code'] + $request->only(self::FIELDS);
    }

    private function refuse(string $message, string $code): JsonResponse
    {
        return response()->json(['message' => $message, 'error_code' => $code], 403);
    }
}
