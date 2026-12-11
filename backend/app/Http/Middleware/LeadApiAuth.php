<?php

namespace App\Http\Middleware;

use App\Models\LeadApiToken;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Bearer-token access for the public Lead API (`Authorization: Bearer tzl_…`).
 *   lead.api:read   needs the leads:read scope      lead.api:write   needs leads:write
 * The call acts as the person who created the token (so history shows who the integration belongs to), is limited to 120 calls a minute per
 * token, and is written to the token's recent-calls log.
 */
class LeadApiAuth
{
    public function handle(Request $request, Closure $next, string $need = 'read')
    {
        $plain = (string) $request->bearerToken();
        $token = $plain !== '' ? LeadApiToken::where('token_hash', LeadApiToken::hash($plain))->first() : null;

        if (! $token || ! $token->isUsable()) {
            return $this->fail($request, $token, 401, $token ? 'This token is disabled or has expired.' : 'Missing or invalid bearer token.');
        }
        if ($why = \App\Support\CompanyLock::reason($token->company_id)) {   // plan ended / suspended: the API stops taking or giving leads until the company is renewed
            return $this->fail($request, $token, 402, $why === 'suspended' ? 'This account is suspended. Contact support.' : 'This account\'s plan has ended — leads are not being captured. Renew the plan to resume.');
        }
        if (! $token->can("leads:{$need}")) {
            return $this->fail($request, $token, 403, "This token does not have the leads:{$need} permission.");
        }
        $key = 'lead-api:' . $token->id;
        if (RateLimiter::tooManyAttempts($key, 120)) {
            return $this->fail($request, $token, 429, 'Too many requests — limit is 120 per minute.', ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        // act as the token's creator (an active person of the same company); otherwise the company owner
        $actor = User::where('company_id', $token->company_id)->where('is_active', true)->where('id', $token->created_by)->first()
            ?? User::where('company_id', $token->company_id)->where('is_active', true)->whereHas('role', fn ($r) => $r->where('name', 'owner'))->first();
        if (! $actor) { return $this->fail($request, $token, 403, 'No active user is available to act for this token.'); }
        Auth::setUser($actor);
        $request->attributes->set('lead_api_token', $token);

        $response = $next($request);

        $token->forceFill(['last_used_at' => now(), 'usage_count' => DB::raw('usage_count + 1')])->saveQuietly();
        $this->log($request, $token, $response->getStatusCode(), (string) $request->attributes->get('lead_api_note', ''));

        return $response;
    }

    private function fail(Request $request, ?LeadApiToken $token, int $status, string $message, array $headers = [])
    {
        if ($token) { $this->log($request, $token, $status, $message); }

        return response()->json(['message' => $message, 'error_code' => $status === 401 ? 'unauthorized' : ($status === 429 ? 'rate_limited' : 'forbidden')], $status, $headers);
    }

    private function log(Request $request, LeadApiToken $token, int $status, string $note): void
    {
        try {
            DB::table('lead_api_logs')->insert(['company_id' => $token->company_id, 'lead_api_token_id' => $token->id, 'method' => $request->method(),
                'path' => mb_substr('/' . ltrim($request->path(), '/'), 0, 200), 'status' => $status, 'ip' => $request->ip(), 'note' => mb_substr($note, 0, 200) ?: null, 'created_at' => now()]);
            // keep each token's last 200 calls
            $cut = DB::table('lead_api_logs')->where('lead_api_token_id', $token->id)->orderByDesc('id')->skip(200)->value('id');
            if ($cut) { DB::table('lead_api_logs')->where('lead_api_token_id', $token->id)->where('id', '<=', $cut)->delete(); }
        } catch (\Throwable) { /* a logging problem must never fail the call */ }
    }
}
