<?php

namespace App\Http\Middleware;

use App\Modules\WaCloud\Models\WaCloudOtpService;
use App\Modules\WaChat\Models\WaOtpService;
use App\Support\CompanyLock;
use Closure;
use Illuminate\Http\Request;

/**
 * The public API services (OTP, utility messages, invoice share) are called by other systems with a bearer token, not by a logged-in person. When the company's plan has
 * ended they answer 402 — a clear "plan ended" instead of a misleading "invalid token" — and send nothing, until the company renews. Unknown tokens fall through to the
 * controller's own 401.
 */
class ApiServiceCompanyLive
{
    public function handle(Request $request, Closure $next)
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer !== '') {
            $companyId = WaCloudOtpService::where('api_token', $bearer)->value('company_id') ?? WaOtpService::where('api_token', $bearer)->value('company_id');
            if ($companyId && ($why = CompanyLock::reason((int) $companyId))) {
                return response()->json([
                    'success' => false, 'status' => 'plan_ended', 'error_code' => $why === 'suspended' ? 'account_suspended' : 'plan_expired',
                    'message' => $why === 'suspended' ? 'This account is suspended. Contact support.' : 'This account\'s plan has ended — the API service is paused. It resumes as soon as the plan is renewed.',
                ], 402);
            }
        }
        return $next($request);
    }
}
