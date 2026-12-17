<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use App\Modules\WaChat\Http\Controllers\WaOtpServiceController;
use App\Modules\WaChat\Models\WaOtpService;

/**
 * Shared by the WA Chat → API Service tools (Auth OTP / Utility / Invoice Share / Test Send / Settings / Logs). Writes go through the portal's own
 * WaOtpServiceController, so its validation, wallet check and IP / domain rules are the same ones the dashboard uses. Secrets (the API token and the
 * signing secret) are never read out or changed through the connector.
 */
abstract class ApiServiceTool extends WaChatTool
{
    /** Runs a WaOtpServiceController action as this user. @return array{0:int,1:array} [HTTP status, decoded body] */
    protected function viaPortal(User $user, string $method, array $input = [], string $verb = 'POST'): array
    {
        return $this->viaController($user, WaOtpServiceController::class, $method, $input, $verb);
    }

    /** The service row as safe to show: no token, no signing secret. */
    protected function shapeService(?WaOtpService $s): array
    {
        return [
            'set_up'           => (bool) $s,
            'active'           => (bool) $s?->is_active,
            'has_api_token'    => (bool) ($s?->getRawOriginal('api_token')),
            'token_created_at' => $s?->api_token_created_at?->toIso8601String(),
            'require_signature' => (bool) $s?->require_signature,
            'allow_non_browser' => (bool) $s?->allow_non_browser,
            'allowed_domains'  => $s?->allowed_domains ?? [],
            'allowed_ips'      => $s?->allowed_ips ?? [],
            'rate_per_minute'  => $s?->rate_per_minute,
            'max_per_phone_hour' => $s?->max_per_phone_hour,
            'default_session'  => $s?->session_id,
        ];
    }

    protected function maskPhone(?string $p): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $p);
        return $d === '' ? null : (strlen($d) > 6 ? substr($d, 0, 3) . str_repeat('•', strlen($d) - 5) . substr($d, -2) : $d);
    }
}
