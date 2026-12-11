<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\MessageLog;
use App\Models\Plan;
use App\Models\WebhookLog;
use App\Modules\Auth\Http\Resources\CompanyResource;
use App\Modules\Settings\DTOs\MessageLogFilterDTO;
use App\Modules\Settings\DTOs\SuperAdminCreateCompanyDTO;
use App\Modules\Settings\DTOs\TopUpDTO;
use App\Modules\Settings\DTOs\UpdateCompanyStatusDTO;
use App\Modules\Settings\DTOs\UpdateSettingsDTO;
use App\Modules\Settings\DTOs\WaCredentialsDTO;
use App\Modules\Settings\Http\Requests\SuperAdminCreateCompanyRequest;
use App\Modules\Settings\Http\Requests\TopUpRequest;
use App\Modules\Settings\Http\Requests\UpdateCompanyStatusRequest;
use App\Modules\Settings\Http\Requests\UpdateSettingsRequest;
use App\Modules\Settings\Http\Requests\WaCredentialsRequest;
use App\Modules\Settings\Services\SettingsService;
use App\Modules\Settings\Services\SuperAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use App\Support\Meta\MetaGraph;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// ─── Settings Controller ──────────────────────────────────────────────────────
class SettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settingsService) {}

    public function index(): JsonResponse
    {
        $company = $this->settingsService->getCompany(auth()->user()->company_id);
        return response()->json(['company' => new CompanyResource($company)]);
    }

    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        $before = auth()->user()->company->only(array_keys($request->validated()));
        $company = $this->settingsService->update(
            auth()->user()->company,
            UpdateSettingsDTO::fromRequest($request->validated())
        );
        $changed = array_keys(array_filter($company->only(array_keys($before)), fn ($v, $k) => ($before[$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH));
        if ($changed) { \App\Support\AuditLog::record('settings', 'updated', 'Company settings changed: ' . implode(', ', $changed), ['changed' => $changed]); }
        return response()->json(['message' => 'Settings updated.', 'company' => $company]);
    }

    public function updateWaCredentials(WaCredentialsRequest $request): JsonResponse
    {
        $this->settingsService->updateWaCredentials(
            auth()->user()->company,
            WaCredentialsDTO::fromRequest($request->validated())
        );
        return response()->json(['message' => 'WhatsApp credentials updated.', 'connected' => true]);
    }

    public function regenerateToken(): JsonResponse
    {
        $token = $this->settingsService->regenerateToken(auth()->user()->company);
        return response()->json([
            'message'       => 'Token regenerated. Store it safely — shown only once.',
            'private_token' => $token,
        ]);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048']]);
        $url = $this->settingsService->uploadLogo(auth()->user()->company, $request->file('logo'));
        return response()->json(['message' => 'Logo uploaded.', 'logo_url' => $url]);
    }

    public function getOtpCredentials(): JsonResponse
    {
        $credentials = $this->settingsService->getOtpCredentials(auth()->user()->company);

        return response()->json(['otp_credentials' => $credentials]);
    }


    // ── Verify WhatsApp connection ────────────────────────────────────────
    // GET /api/v1/settings/verify-wa
    public function verifyWa(): JsonResponse
    {
        $company = auth()->user()->company;

        if (empty($company->wa_phone_id) || empty($company->decrypt_wa_access_token)) {
            return response()->json([
                'connected' => false,
                'error' => 'Phone Number ID or Access Token is missing.'
            ]);
        }

        try {
            Log::info("Processing");
            $apiVersion = 'v25.0';

            $response = Http::withToken($company->decrypt_wa_access_token)
                ->acceptJson()
                ->timeout(15)
                ->get("https://graph.facebook.com/{$apiVersion}/{$company->wa_phone_id}", [
                    'fields' => implode(',', [
                        'id',
                        'display_phone_number',
                        'verified_name',
                        'quality_rating',
                        'account_mode',
                        'messaging_limit_tier',
                        'is_official_business_account'
                    ])
                ]);


            if ($response->failed()) {
                $err = $response->json('error.message') ?? 'Meta API returned an error.';
                $code = $response->json('error.code');

                // Common error codes
                $hint = match ($code) {
                    190  => 'Access token is invalid or expired. Use a permanent system user token.',
                    100  => 'Phone Number ID is incorrect. Check in Meta Developer Console → WhatsApp → API Setup.',
                    10   => 'App does not have permission. Make sure whatsapp_business_messaging permission is approved.',
                    368  => 'Account is temporarily blocked by Meta for policy violations.',
                    default => null,
                };

                return response()->json([
                    'connected' => false,
                    'error'     => $err . ($hint ? " Hint: {$hint}" : ''),
                    'error_code' => $code,
                ]);
            }

            // if (!$response->successful()) {
            //     $error = $response->json('error');
            //     $code = $error['code'] ?? null;

            //     $hint = match ($code) {
            //         190 => 'Access Token is invalid or expired.',
            //         100 => 'Invalid Phone Number ID or unsupported field.',
            //         10  => 'Missing required permissions (whatsapp_business_management / whatsapp_business_messaging).',
            //         200 => 'The token does not have permission to access this WhatsApp Business Account.',
            //         368 => 'This WhatsApp account has been restricted by Meta.',
            //         default => null,
            //     };

            //     return response()->json([
            //         'connected' => false,
            //         'error' => $error['message'] ?? 'Meta API Error',
            //         'details' => $error['error_data']['details'] ?? null,
            //         'error_code' => $code,
            //         'hint' => $hint,
            //     ], $response->status());
            // }



            $data = $response->json();

            $company->update([
                'wa_connected'      => true,
                'last_verified_at'  => now(),
            ]);

            return response()->json([
                'connected' => true,
                'phone_id' => $data['id'] ?? null,
                'phone_number' => $data['display_phone_number'] ?? null,
                'verified_name' => $data['verified_name'] ?? null,
                'quality_rating' => $data['quality_rating'] ?? null,
                'account_mode' => $data['account_mode'] ?? null,
                'messaging_limit_tier' => $data['messaging_limit_tier'] ?? null,
                'is_official_business_account' => $data['is_official_business_account'] ?? false,
                'verified_at' => now()->toDateTimeString(),
                'waba' => $this->checkWaba($company),
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'connected' => false,
                'error' => 'Unable to connect to Meta Graph API.',
                'message' => $e->getMessage(),
            ]);
        }
    }
    //  public function verifyWa(): JsonResponse
    // {
    //     $company = auth()->user()->company;


    //     if (!$company->wa_phone_id || !$company->wa_access_token) {
    //         return response()->json([
    //             'connected' => false,
    //             'error'     => 'Phone Number ID or Access Token is not set. Please save credentials first.',
    //         ]);
    //     }

    //     try {
    //         $response = Http::withToken($company->wa_access_token)
    //             ->timeout(10)
    //             ->get("https://graph.facebook.com/v25.0/{$company->wa_phone_id}", [
    //                 'fields' => 'display_phone_number,verified_name,quality_rating,account_mode,messaging_limit_tier,is_official_business_account',
    //             ]);

    //         if ($response->failed()) {
    //             $err = $response->json('error.message') ?? 'Meta API returned an error.';
    //             $code = $response->json('error.code');

    //             // Common error codes
    //             $hint = match ($code) {
    //                 190  => 'Access token is invalid or expired. Use a permanent system user token.',
    //                 100  => 'Phone Number ID is incorrect. Check in Meta Developer Console → WhatsApp → API Setup.',
    //                 10   => 'App does not have permission. Make sure whatsapp_business_messaging permission is approved.',
    //                 368  => 'Account is temporarily blocked by Meta for policy violations.',
    //                 default => null,
    //             };

    //             return response()->json([
    //                 'connected' => false,
    //                 'error'     => $err . ($hint ? " Hint: {$hint}" : ''),
    //                 'error_code' => $code,
    //             ]);
    //         }

    //         $data = $response->json();

    //         // Update company wa_connected flag
    //         $company->update([
    //             'wa_connected' => true,
    //             'last_verified_at' => now(), // add this column if needed
    //         ]);

    //         return response()->json([
    //             'connected'              => true,
    //             'phone_number'           => $data['display_phone_number'] ?? null,
    //             'verified_name'          => $data['verified_name'] ?? null,
    //             'quality_rating'         => $data['quality_rating'] ?? null,
    //             'account_status'         => $data['account_mode'] ?? null,
    //             'messaging_limit_tier'   => $data['messaging_limit_tier'] ?? null,
    //             'is_official'            => $data['is_official_business_account'] ?? false,
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'connected' => false,
    //             'error'     => 'Could not reach Meta API: ' . $e->getMessage(),
    //         ]);
    //     }
    // }
    /**
     * Ask the Graph API about the saved WABA ID: does it exist, is it reachable with this token,
     * and does it own the saved Phone Number ID. Returns plain-language issues for the settings page.
     */
    private function checkWaba(Company $company): array
    {
        $issues = [];
        $wabaId = (string) $company->wa_business_id;

        if ($wabaId === '') {
            return ['ok' => false, 'issues' => ['WABA ID is not saved. Templates and phone-number checks need it.'], 'phone_numbers' => null];
        }
        if ($wabaId === (string) $company->wa_phone_id) {
            $issues[] = 'The WABA ID is the same as the Phone Number ID. Use the WhatsApp Business Account ID from WhatsApp Manager.';
        }

        $count = null;
        try {
            $res = Http::withToken($company->decrypt_wa_access_token)->acceptJson()->timeout(15)
                ->get("https://graph.facebook.com/v25.0/{$wabaId}/phone_numbers", ['fields' => 'id,display_phone_number', 'limit' => 100]);

            if ($res->failed()) {
                $issues[] = $res->json('error.message') ?: 'Meta rejected the WABA ID.';
                if (in_array($res->json('error.code'), [100, 33], true)) {
                    $issues[] = MetaGraph::wabaIdProblem($company);
                } elseif ($res->json('error.code') === 200) {
                    $issues[] = 'This access token has no permission on this WABA (needs whatsapp_business_management).';
                }
            } else {
                $ids   = collect($res->json('data', []))->pluck('id')->map(fn ($i) => (string) $i);
                $count = $ids->count();
                if (!$ids->contains((string) $company->wa_phone_id)) {
                    $issues[] = 'Phone Number ID ' . $company->wa_phone_id . ' does not belong to this WABA.';
                }
            }
        } catch (\Throwable $e) {
            $issues[] = 'Could not reach Meta to check the WABA ID: ' . $e->getMessage();
        }

        return ['ok' => empty($issues), 'issues' => $issues, 'phone_numbers' => $count];
    }

    // ── Send test message ─────────────────────────────────────────────────
    // POST /api/v1/settings/test-send
    public function testSend(Request $request): JsonResponse
    {
        $d = $request->validate([
            'phone'   => ['required', 'string', 'regex:/^[0-9]{10,15}$/'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $company = auth()->user()->company;

        if (!$company->wa_phone_id || !$company->decrypt_wa_access_token) {
            return response()->json(['message' => 'WhatsApp credentials not set.'], 422);
        }

        $message = $d['message'] ?? 'Hello! This is a test message from ' . config('app.name') . '. ✅ Your connection is working.';

        try {
            $response = Http::withToken($company->decrypt_wa_access_token)
                ->post("https://graph.facebook.com/v25.0/{$company->wa_phone_id}/messages", [
                    'messaging_product' => 'whatsapp',
                    'recipient_type'    => 'individual',
                    'to'                => $d['phone'],
                    'type'              => 'text',
                    'text'              => ['body' => $message, 'preview_url' => false],
                ]);

            if ($response->failed()) {
                $err  = $response->json('error.message') ?? 'Failed to send message.';
                $code = $response->json('error.code');

                // Most common errors explained clearly
                $hint = match ($code) {
                    131030 => "Number {$d['phone']} is not in your Meta test whitelist. During App Review, only whitelisted numbers can receive messages. Go to Meta Developer Console → WhatsApp → API Setup → 'To' section → Add this number.",
                    131047 => 'This number has not opted in to receive messages from your business.',
                    130472 => 'Message failed to send. The recipient WhatsApp account may not exist.',
                    100    => 'Invalid phone number format. Use full international format without + (e.g. 918086544821).',
                    190    => 'Access token expired. Regenerate a permanent system user token.',
                    default => null,
                };

                \App\Models\MessageLog::recordCloudOutbound($company->id, $d['phone'], 'text', $message, 'test', null, $err);

                return response()->json([
                    'message'    => $err . ($hint ? " → {$hint}" : ''),
                    'error_code' => $code,
                    'meta_error' => $response->json('error'),
                ], 422);
            }

            $data = $response->json();
            \App\Models\MessageLog::recordCloudOutbound($company->id, $d['phone'], 'text', $message, 'test', $data['messages'][0]['id'] ?? null);

            return response()->json([
                'message'    => 'Test message sent successfully.',
                'wa_msg_id'  => $data['messages'][0]['id'] ?? null,
                'phone'      => $d['phone'],
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    // ── Webhook logs — the WA Cloud "audit log": every Meta webhook received,
    //    the event it carried, whether it processed, and any error. ────────────
    public function webhookLogs(Request $request): JsonResponse
    {
        $limit  = min(max($request->integer('limit', 100), 1), 500);
        $status = $request->string('status')->toString();

        $company = auth()->user()->company;

        // Only webhooks for phone numbers actually added to THIS company (Phone Numbers page,
        // plus the legacy single number on the company record). A log row carries company_id
        // from whichever lookup matched at receive time, so a number that has since been
        // removed or moved to another company must not keep surfacing here.
        $phoneIds = \App\Models\WaPhoneNumber::where('company_id', $company->id)
            ->pluck('phone_number_id')
            ->push($company->wa_phone_id)
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->all();

        if (empty($phoneIds)) {
            return response()->json(['logs' => []]);
        }

        // Filtered in PHP (payload is JSON) — over-fetch so the limit still fills after filtering.
        $rows = WebhookLog::where('company_id', $company->id)
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->latest()
            ->limit($limit * 5)
            ->get()
            ->filter(fn ($log) => in_array(
                (string) ($log->payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? ''),
                $phoneIds, true,
            ))
            ->take($limit)
            ->values();

        $logs = $rows->map(function ($log) {
            $change = $log->payload['entry'][0]['changes'][0] ?? [];
            $field  = $change['field'] ?? 'unknown';
            $value  = $change['value'] ?? [];

            $detail = null;
            if (!empty($value['messages'][0]['type'])) {
                $detail = 'message · ' . $value['messages'][0]['type'];
            } elseif (!empty($value['statuses'][0]['status'])) {
                $detail = 'status · ' . $value['statuses'][0]['status'];
            } elseif (!empty($value['calls'][0]['event'])) {
                $detail = 'call · ' . $value['calls'][0]['event'];
            } elseif ($field === 'message_template_status_update') {
                $detail = 'template · ' . ($value['event'] ?? '');
            }

            $phone = $value['messages'][0]['from']
                ?? $value['statuses'][0]['recipient_id']
                ?? $value['contacts'][0]['wa_id']
                ?? null;

            return [
                'id'         => $log->id,
                'event_type' => $field,
                'detail'     => $detail,
                'phone'      => $phone,
                'status'     => $log->status,
                'error'      => $log->error,
                'ms'         => $log->processing_ms,
                'created_at' => $log->created_at,
            ];
        });

        return response()->json(['logs' => $logs]);
    }
}
