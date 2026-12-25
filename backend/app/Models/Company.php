<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\CompanyApiKey;

class Company extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'short_link_domain', 'security_policy',
        'plan_id',
        'name',
        'slug',
        'app_id',
        'private_token',
        'email',
        'phone',
        'website',
        'logo',
        'status',
        'wa_config',
        'wa_chat_billing',
        'wa_cloud_rates',
        'wa_cloud_gst_percent',
        'wa_chat_credits_per_message',
        'suspended_reason',
        'trial_ends_at',
        'plan_expires_at',
        'storage_limit_bytes',
        'waha_enabled',
        'waha_max_sessions',
        'waha_max_webhooks',
        'waha_media_limit_mb',
        'hr_storage_limit_mb',
        'wa_phone_id',
        'wa_channel',
        'baileys_session_id',
        'wa_access_token',
        'wa_business_id',
        'wa_credentials_saved_at',
        'wa_chat_token',
        'wa_chat_token_expires_at',
        'wa_chat_key_id',
        'wa_auth_enabled',
        'settings',
        'meta_app_id',
        'wa_profile_id',
        'wa_webhook_token',
        // AI provider config
        'openai_key_id',
        'anthropic_key_id',
        'google_ai_key_id',
        'ai_provider',
        'ai_model',
        'max_devices_per_user',
        'max_web_devices_per_user',
        'industry_template',
        'ai_connectors_enabled',
    ];

    protected $hidden = ['private_token', 'wa_access_token'];

    protected $casts = [
        'wa_cloud_rates'   => 'array',
        'settings'         => 'array',
        'ai_connectors_enabled' => 'boolean',
        'trial_ends_at'    => 'datetime',
        'plan_expires_at'  => 'datetime',
        // Was uncast: wa_chat_token_expires_at came back as a plain string, so any
        // ->isPast()/->isFuture() call on it would fatal rather than compare a date.
        'wa_chat_token_expires_at' => 'datetime',
        'wa_credentials_saved_at'  => 'datetime',
    ];

    // ── Relationships ─────────────────────────────────────────────────────────
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withTrashed();   // a retired plan keeps serving the companies already on it
    }
    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }
    public function labels(): HasMany
    {
        return $this->hasMany(ContactLabel::class);
    }
    public function flowNodes(): HasMany
    {
        return $this->hasMany(FlowNode::class);
    }
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }
    public function messageLogs(): HasMany
    {
        return $this->hasMany(MessageLog::class);
    }
    public function webhookLogs(): HasMany
    {
        return $this->hasMany(WebhookLog::class);
    }
    public function templates(): HasMany
    {
        return $this->hasMany(WaTemplate::class);
    }
    public function otpVerifications(): HasMany
    {
        return $this->hasMany(OtpVerification::class);
    }
    public function paymentOrders(): HasMany
    {
        return $this->hasMany(PaymentOrder::class);
    }

    // ── Accessors ─────────────────────────────────────────────────────────────
    public function getWaConnectedAttribute(): bool
    {
        return !empty($this->wa_phone_id) && !empty($this->wa_access_token);
    }

    public function getDecryptWaAccessTokenAttribute()
    {
        if (blank($this->wa_access_token)) {
            return null;
        }

        // Tolerate a stale APP_KEY or a value that was stored in plain text.
        return rescue(fn () => decrypt($this->wa_access_token), null, false);
    }

    /** True once wa_chat_token_expires_at is set and in the past. Null (no expiry set) is never "expired". */
    public function getWaChatTokenExpiredAttribute(): bool
    {
        return $this->wa_chat_token_expires_at !== null && $this->wa_chat_token_expires_at->isPast();
    }

    /** 'not_connected' (never provisioned) | 'expired' | 'active' — the whole story in one value. */
    public function getWaChatTokenStatusAttribute(): string
    {
        if (blank($this->wa_chat_key_id)) return 'not_connected';
        if ($this->wa_chat_token_expired) return 'expired';
        return 'active';
    }

    // ── Scopes ───────────────────────────────────────────────────────────────
    public function scopeActive($q)
    {
        return $q->where('status', 'active');
    }
    public function scopeSuspended($q)
    {
        return $q->where('status', 'suspended');
    }
    public function scopeTrial($q)
    {
        return $q->where('status', 'trial');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    /**
     * Why this company is switched off — 'suspended', 'cancelled', 'expired' — or null when it may run. Paid plans and trials get billing.grace_days after they end
     * (a late renewal must not stop work mid-day). Does not write anything; the middleware is what flips the stored status to expired.
     */
    public function lockReason(): ?string
    {
        if ($this->status === 'suspended') { return 'suspended'; }
        if ($this->status === 'cancelled') { return 'cancelled'; }
        $cutoff = now()->subDays((int) config('billing.grace_days', 3));
        if ($this->plan_expires_at && $this->plan_expires_at->lt($cutoff)) { return 'expired'; }
        if ($this->status === 'trial' && $this->trial_ends_at && $this->trial_ends_at->lt($cutoff)) { return 'expired'; }
        if ($this->status === 'expired') { return 'expired'; }
        return null;
    }

    public function isLocked(): bool { return $this->lockReason() !== null; }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }
    public function isOnTrial(): bool
    {
        return $this->status === 'trial';
    }

    public function companyOwner(): HasOne
    {
        return $this->hasOne(User::class)
            ->whereHas('role', function ($query) {
                $query->where('name', 'owner');
            });
    }

    public function mediaAssets()
    {
        return $this->hasMany(MediaAsset::class);
    }

    // ── AI key relationships ───────────────────────────────────────────────────
    public function apiKeys(): HasMany
    {
        return $this->hasMany(CompanyApiKey::class);
    }

    public function openaiKey(): BelongsTo
    {
        return $this->belongsTo(CompanyApiKey::class, 'openai_key_id');
    }

    public function anthropicKey(): BelongsTo
    {
        return $this->belongsTo(CompanyApiKey::class, 'anthropic_key_id');
    }

    public function googleAiKey(): BelongsTo
    {
        return $this->belongsTo(CompanyApiKey::class, 'google_ai_key_id');
    }

    /** The active-key FK column name for a given provider, or null if unsupported. */
    public static function providerKeyColumn(string $provider): ?string
    {
        return match ($provider) {
            'openai'    => 'openai_key_id',
            'anthropic' => 'anthropic_key_id',
            'google_ai' => 'google_ai_key_id',
            default     => null,
        };
    }

    // ── CRM auto-save toggles (Settings → WA Chat / WA Cloud) ──────────────────
    // Whether an inbound message on the given channel ('wa_chat' | 'wa_cloud') should
    // save/update its contact in CRM contacts, including bumping last_message_at.
    // Defaults to true — this preserves the always-on behavior both channels had
    // before the toggle existed.
    public function crmAutoSaveEnabled(string $channel): bool
    {
        return (bool) ($this->settings["crm_auto_save_{$channel}"] ?? true);
    }

    // ── Conversation topics (WA Chat: lead enquiry / technical / billing …) ────────
    // enabled   label conversations (rules first, free). Default on — it only stores a label, nothing is routed or created from it.
    // use_ai    ask the AI model when the rules are unsure (uses the company's own AI key; costs tokens). Default off.
    // ai_daily_cap  most AI classifications per day for this company.
    public function topicSettings(): array
    {
        $s = (array) ($this->settings['topic_classifier'] ?? []);
        return ['enabled' => (bool) ($s['enabled'] ?? true), 'use_ai' => (bool) ($s['use_ai'] ?? false), 'ai_daily_cap' => max(0, (int) ($s['ai_daily_cap'] ?? 200))];
    }

    // ── Response type (Settings → Response Type) ───────────────────────────────
    // Whether inbound messages on the given channel ('wa_chat' | 'wa_cloud') should be
    // answered by the given generator ('ai_agent' | 'chat_bot' — 'chat_bot' is WA Cloud's
    // Flow Builder). False both when a different mode is configured and when the mode
    // matches but an optional "office hours" schedule attached to it says we're closed
    // right now. Defaults to 'manual' (no automated response) when never configured.
    public function responseModeAllows(string $channel, string $requiredMode): bool
    {
        $configuredMode = $this->settings["response_mode_{$channel}"] ?? 'manual';
        if ($configuredMode !== $requiredMode) {
            return false;
        }

        $schedule = $this->settings["response_schedule_{$channel}"] ?? [];

        return \App\Services\AgentScheduleChecker::isActiveNow(
            $schedule['mode']     ?? 'always',
            $schedule['days']     ?? null,
            $schedule['start']    ?? null,
            $schedule['end']      ?? null,
            $schedule['timezone'] ?? null,
            $schedule['hours']    ?? null,
        );
    }
}
