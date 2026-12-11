<?php

namespace App\Modules\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenExpiredException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenInvalidException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

// ─── JWT Auth Middleware ──────────────────────────────────────────────────────
class JwtMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();

            if (!$user || !$user->is_active) {
                return $this->error('Unauthorized.', 401);
            }

            // "Log out everywhere": tokens issued before the revoke moment are dead
            if ($user->sessions_revoked_at && (int) JWTAuth::getPayload()->get('iat') < $user->sessions_revoked_at->getTimestamp()) {
                return $this->error('You were signed out. Please sign in again.', 401, 'token_invalid');
            }

            // Company security policy: an IP allowlist and an idle-session limit (a token older than the limit must sign in again)
            if ($user->company_id && !$user->isSuperAdmin()) {
                $policy = \App\Support\SecurityPolicy::forCompany($user->company_id);
                if (!\App\Support\SecurityPolicy::ipAllowed($user->company_id, $request->ip())) {
                    return $this->error('This network is not allowed for your company.', 403, 'ip_not_allowed');
                }
                $limit = (int) ($policy['session_timeout_minutes'] ?? 0);
                $issued = (int) JWTAuth::getPayload()->get('iat');
                if ($limit > 0 && $issued > 0 && now()->getTimestamp() - $issued > $limit * 60) {
                    return $this->error('Your session timed out. Please sign in again.', 401, 'token_expired');
                }
            }

            // Per-staff channel switch (Staff → Access): the phone app sends X-Client: mobile and its
            // device-login tokens carry a `duid` claim; everything else is the web portal.
            $payload = JWTAuth::getPayload();
            foreach (['wuid', 'duid'] as $claim) {
                if ($payload->hasKey($claim)
                    && \App\Models\UserDevice::where('user_id', $user->id)->where('device_uid', $payload->get($claim))->whereNotNull('revoked_at')->exists()) {
                    return $this->error('This device was signed out from another device.', 401, 'device_revoked');
                }
            }

            $isMobile = $request->header('X-Client') === 'mobile' || JWTAuth::getPayload()->hasKey('duid');
            if (!$user->canUseChannel($isMobile ? 'mobile' : 'portal')) {
                return $this->error(
                    $isMobile ? 'Mobile app access is disabled for your account.' : 'Web portal access is disabled for your account.',
                    403,
                    $isMobile ? 'mobile_access_disabled' : 'portal_access_disabled',
                );
            }
        } catch (TokenExpiredException) {
            return $this->error('Token expired.', 401, 'token_expired');
        } catch (TokenInvalidException) {
            return $this->error('Token invalid.', 401, 'token_invalid');
        } catch (\Exception) {
            return $this->error('Token not found.', 401, 'token_missing');
        }

        return $next($request);
    }

    private function error(string $message, int $status, ?string $code = null)
    {
        return response()->json(array_filter([
            'message'    => $message,
            'error_code' => $code,
        ]), $status);
    }
}


