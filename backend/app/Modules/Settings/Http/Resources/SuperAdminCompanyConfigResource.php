<?php

namespace App\Modules\Settings\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full Company-table config surface for the superadmin "Company Config" page.
 * Secrets (wa_access_token, wa_chat_token, private_token) are never sent in the
 * clear — only a masked last-4 preview plus a "_set" boolean so the UI can show
 * whether a value exists without ever exposing it. Update it with a new value to
 * replace it (see SuperAdminService::updateCompanyConfig); private_token itself
 * is only ever rotated via the dedicated "Reset API key" action, never edited directly.
 */
class SuperAdminCompanyConfigResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                   => $this->id,
            'name'                 => $this->name,
            'slug'                 => $this->slug,
            'app_id'               => $this->app_id,
            'email'                => $this->email,
            'phone'                => $this->phone,
            'website'              => $this->website,
            'logo'                 => $this->logo,
            'status'               => $this->status,
            'suspended_reason'     => $this->suspended_reason,
            'industry_template'    => $this->industry_template,
            'max_devices_per_user' => $this->max_devices_per_user,
            'max_web_devices_per_user' => $this->max_web_devices_per_user ?? 3,

            'plan_id'          => $this->plan_id,
            'trial_ends_at'    => $this->trial_ends_at,
            'plan_expires_at'  => $this->plan_expires_at,

            // The ONE figure the customer sees (Plans & Billing, Media Library): the plan's media storage, else the company's own allowance, plus storage add-ons.
            'media_storage' => [
                'limit_mb'    => \App\Support\MediaStorage::limitMb($this->resource),
                'used_mb'     => round(\App\Support\MediaStorage::usedBytes((int) $this->id) / 1048576, 2),
                'set_by_plan' => (bool) ($this->plan && $this->plan->max_media_storage_mb !== null),
            ],
            'flow_storage' => [
                'limit_bytes' => \App\Support\MediaStorage::flowLimitBytes($this->resource),
                'set_by_plan' => (bool) ($this->plan && $this->plan->max_flow_storage_mb !== null),
            ],
            'storage_limit_bytes' => $this->storage_limit_bytes,
            'storage_used_bytes'  => $this->storage_used_bytes,

            'wa_config'              => $this->wa_config ?? 'wallet',
            'wa_cloud_rates'         => $this->wa_cloud_rates ?? (object) [],
            'wa_cloud_gst_percent'   => $this->wa_cloud_gst_percent,
            'wa_cloud_rate_card'     => app(\App\Modules\WaCloud\Services\WaCloudBilling::class)->rateCard($this->resource),
            'wa_cloud_rate_defaults' => app(\App\Modules\WaCloud\Services\WaCloudBilling::class)->defaults(),
            'wa_chat_billing'        => $this->wa_chat_billing ?? 'wallet',
            'wa_chat_credits_per_message' => $this->wa_chat_credits_per_message,   // null = follow the plan
            'wa_chat_plan_credits_per_message' => app(\App\Modules\WaChat\Services\WaChatBilling::class)->planRate($this->resource),
            'wa_phone_id'            => $this->wa_phone_id,
            'wa_business_id'         => $this->wa_business_id,
            'meta_app_id'            => $this->meta_app_id,
            'wa_profile_id'          => $this->wa_profile_id,
            'wa_webhook_token'       => $this->wa_webhook_token,
            'wa_access_token_set'    => (bool) $this->wa_access_token,
            'wa_access_token_masked' => $this->mask($this->decrypt_wa_access_token),

            'wa_auth_enabled'          => (bool) $this->wa_auth_enabled,
            'wa_chat_key_id'           => $this->wa_chat_key_id,
            'wa_chat_token_set'        => (bool) $this->wa_chat_token,
            'wa_chat_token_masked'     => $this->mask($this->wa_chat_token),
            'wa_chat_token_expires_at' => $this->wa_chat_token_expires_at,
            'wa_chat_token_expired'    => $this->wa_chat_token_expired,
            'wa_chat_token_status'     => $this->wa_chat_token_status, // not_connected | expired | active

            'waha_enabled'        => (bool) $this->waha_enabled,
            'waha_max_sessions'   => $this->waha_max_sessions,
            'waha_max_webhooks'   => $this->waha_max_webhooks,
            'waha_media_limit_mb' => $this->waha_media_limit_mb,
            'waha_media_used_mb'  => $this->waha_media_used_mb,

            'settings' => $this->settings,

            'ai_provider'       => $this->ai_provider,
            'ai_model'          => $this->ai_model,
            'openai_key_set'    => (bool) $this->openai_key_id,
            'anthropic_key_set' => (bool) $this->anthropic_key_id,
            'google_ai_key_set' => (bool) $this->google_ai_key_id,

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function mask(?string $value): ?string
    {
        if (!$value) return null;
        $len = strlen($value);
        return $len <= 4 ? str_repeat('•', $len) : str_repeat('•', max(0, $len - 4)) . substr($value, -4);
    }
}
