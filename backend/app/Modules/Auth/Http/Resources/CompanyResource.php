<?php

namespace App\Modules\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompanyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // ── Subscription / trial countdown ──────────────────────────────────
        $onTrial   = $this->status === 'trial' && $this->trial_ends_at;
        $endsAt    = $onTrial ? $this->trial_ends_at : $this->plan_expires_at;
        $daysLeft  = $endsAt ? (int) ceil(now()->floatDiffInDays($endsAt, false)) : null;
        $alertDays = $this->relationLoaded('plan') ? ($this->plan?->alert_before_days ?? 7) : 7;

        // The moment the plan / trial end date passes, web and app show only the "plan expired" page.
        $locked = $this->status === 'expired' || ($endsAt && $endsAt->isPast());

        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'slug'          => $this->slug,
            'app_id'        => $this->app_id,
            'email'         => $this->email,
            'phone'         => $this->phone,
            'website'       => $this->website,
            'logo'          => $this->logo,
            'status'        => $this->status,
            'industry_template'      => $this->industry_template ?? 'generic',
            'industry_template_name' => \App\Modules\Catalog\IndustryTemplates::all()[$this->industry_template ?? 'generic']['name'] ?? 'Other business',   // the live catalog (includes ones super-admin added), not just the built-in config
            'trial_ends_at'   => $this->trial_ends_at?->toIso8601String(),
            'plan_expires_at' => $this->plan_expires_at?->toIso8601String(),
            'subscription'    => [
                'on_trial'      => (bool) $onTrial,
                'ends_at'       => $endsAt?->toIso8601String(),
                'days_left'     => $daysLeft,
                'expired'       => $daysLeft !== null && $daysLeft < 0,
                'locked'        => (bool) $locked,
                'plan_name'     => $this->relationLoaded('plan') ? $this->plan?->name : null,
                'expiring_soon' => $daysLeft !== null && $daysLeft >= 0 && $daysLeft <= $alertDays,
                'alert_days'    => $alertDays,
            ],
            'settings'      => $this->settings,
            'created_at'    => $this->created_at->toIso8601String(),

            // WA connected status (never expose token)
            'wa_connected' => $this->wa_connected,
            'wa_phone_id'  => $this->wa_phone_id,
            'wa_access_token' => filled($this->wa_access_token)
                ? rescue(fn () => decrypt($this->wa_access_token), null, false)
                : null,
            'wa_business_id' => $this->wa_business_id,
            'meta_app_id'    => $this->meta_app_id,
            'wa_credentials_saved_at' => $this->wa_credentials_saved_at?->toIso8601String(),
            'wa_last_verified_at'     => $this->last_verified_at?->toIso8601String(),
            'webhook_verify_token' => $this->wa_webhook_token,
            'wa_config' => $this->wa_config,
            // how WA Chat (open-wa) messages are paid: 'wallet' (per delivered message) or 'included'
            'wa_chat_billing' => $this->wa_chat_billing ?? 'wallet',
            'wa_chat_credits_per_message' => app(\App\Modules\WaChat\Services\WaChatBilling::class)->creditsPerMessage($this->resource),
            // Which modules this company may use (plan + purchased add-ons) — the sidebar and route guards read this.
            'entitlements' => \App\Support\Entitlements::forCompany($this->resource),
            // workspaces the platform owner switched off for everyone
            'hidden_workspaces' => \App\Support\WorkspacePermissions::hidden(),
            'plan' => $this->whenLoaded('plan', fn() => [
                'id'             => $this->plan->id,
                'name'           => $this->plan->name,
                'messages_limit' => $this->plan->messages_limit,
                'features'       => $this->plan->features,
                'price'          => $this->plan->price,
            ]),

            'wallet' => $this->whenLoaded('wallet', fn() => [
                'balance'             => $this->wallet->balance,
                'total_used'          => $this->wallet->total_used,
                'total_purchased'     => $this->wallet->total_purchased,
                'low_balance_alert'   => $this->wallet->low_balance_alert,
                'auto_recharge'       => $this->wallet->auto_recharge,
                'is_low'              => $this->wallet->balance <= $this->wallet->low_balance_alert,
            ]),

            'wa_chat_token' => $this->wa_chat_token,
            'wa_chat' => [
                'status'      => $this->wa_chat_token_status, // not_connected | expired | active
                'expired'     => $this->wa_chat_token_expired,
                'expires_at'  => $this->wa_chat_token_expires_at?->toIso8601String(),
            ],
        ];
    }
}
