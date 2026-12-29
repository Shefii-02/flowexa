<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// ════════════════════════════════════════════════════════════════════════════
// Lead
// ════════════════════════════════════════════════════════════════════════════
class Lead extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'company_id', 'contact_id', 'assigned_to', 'assigned_by', 'original_owner_id',
        'flow_node_id', 'campaign_id', 'wa_open_campaign_id', 'stage', 'priority', 'category', 'language',
        'source', 'origin_type', 'origin_id', 'origin_label',
        'notes', 'crm_id', 'followed_up_at', 'enrolled_at', 'lost_at', 'assigned_at',
        'listing_id', 'sale_value', 'cost', 'verified_at', 'verified_by', 'deleted_verified_at', 'deleted_verified_by', 'verification_rejected_at', 'verification_rejected_by', 'verification_reject_reason', 'close_reason', 'lost_reason_category', 'delete_reason', 'deleted_by', 'referred_by_contact_id',
    ];

    protected $casts = [
        'followed_up_at' => 'datetime',
        'enrolled_at'    => 'datetime',
        'lost_at'        => 'datetime',
        'assigned_at'    => 'datetime',
        'verified_at'    => 'datetime',
        'deleted_verified_at' => 'datetime',
        'verification_rejected_at' => 'datetime',   // a rejected lead's date was a plain string: the verification list and the lead resource called ->toIso8601String() on it
        'sale_value'     => 'decimal:2',
    ];

    /** A lead that came in on a WA Chat session shows that session's real number, not the name it was stored with (which is the internal one). */
    public function getOriginLabelAttribute($value)
    {
        if (($this->attributes['origin_type'] ?? null) === 'wa_session' && !empty($this->attributes['origin_id'])) {
            return \App\Modules\WaChat\Models\WahaSession::shownNameFor($this->attributes['origin_id']) ?? $value;
        }

        return $value;
    }

    /** The company's admissions that count toward targets: every conversion, or — when the company counts approved ones only — the approved ones. */
    public function scopeCountedAdmissions($q, int $companyId)
    {
        $q->where($q->getModel()->getTable() . '.company_id', $companyId);
        return \App\Modules\Lead\Services\LeadRules::onlyCountedAdmissions($q, $companyId, $q->getModel()->getTable());
    }

    // ── Relationships ─────────────────────────────────────────────────────────
    public function company(): BelongsTo    { return $this->belongsTo(Company::class); }
    public function contact(): BelongsTo    { return $this->belongsTo(Contact::class); }
    /** The contact who referred this lead (a customer, partner…) */
    public function referrer(): BelongsTo   { return $this->belongsTo(Contact::class, 'referred_by_contact_id'); }
    public function assignedTo(): BelongsTo { return $this->belongsTo(User::class, 'assigned_to'); }
    /** Current role holders (owner / follow-up / closer / receiver); empty until the lead_roles migration is run. */
    public function activeRoles(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(\App\Modules\Lead\Models\LeadRole::class)->whereNull('ended_at')->orderByDesc('is_primary')->orderBy('id'); }
    public static function rolesAvailable(): bool { static $ok; return $ok ??= \Illuminate\Support\Facades\Schema::hasTable('lead_roles'); }
    /** Who had the lead first — set once, never changed by a transfer, switch or reassignment. */
    public function originalOwner(): BelongsTo { return $this->belongsTo(User::class, 'original_owner_id'); }
    public function assignedBy(): BelongsTo { return $this->belongsTo(User::class, 'assigned_by'); }
    public function flowNode(): BelongsTo   { return $this->belongsTo(FlowNode::class, 'flow_node_id'); }
    public function campaign(): BelongsTo   { return $this->belongsTo(Campaign::class); }
    /** The open-wa bulk send (message_sender_jobs) this lead was attributed to via a reply — see WaChatLeadAttributionService. */
    public function waOpenCampaign(): BelongsTo { return $this->belongsTo(\App\Modules\WaChat\Models\MessageSenderJob::class, 'wa_open_campaign_id'); }
    public function listing(): BelongsTo    { return $this->belongsTo(Listing::class); }
    public function sale(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(ListingSale::class); }
    /** Every lead (this one included) for the same contact — used for the "repeat enquiry" count. */
    public function stars(): HasMany       { return $this->hasMany(LeadStar::class); }
    public function siblings(): HasMany    { return $this->hasMany(Lead::class, 'contact_id', 'contact_id'); }
    public function events(): HasMany       { return $this->hasMany(LeadEvent::class)->latest(); }
    /** Routing/notification history from the assignment engine — see LeadAssignment::lead_id. */
    public function verifiedBy(): BelongsTo { return $this->belongsTo(User::class, 'verified_by'); }
    private static ?bool $linksTable = null;

    /** The multi-category table exists (false for the moment between deploying this code and running the migration — nothing may break then). */
    public static function forgetLinksMemo(): void { self::$linksTable = null; }

    public static function linksAvailable(): bool
    {
        return self::$linksTable ??= \Illuminate\Support\Facades\Schema::hasTable('lead_category_links');
    }

    public function categoryLinks(): HasMany { return $this->hasMany(LeadCategoryLink::class)->orderBy('id'); }

    /** @return string[] every category of this lead — the primary (leads.category) first */
    public function categoryNames(): array
    {
        if (!$this->exists || !self::linksAvailable()) {
            return $this->category ? [$this->category] : [];
        }
        $names = $this->relationLoaded('categoryLinks') ? $this->categoryLinks->pluck('name')->all() : $this->categoryLinks()->pluck('name')->all();
        if ($this->category) {
            $names = array_merge([$this->category], array_values(array_filter($names, fn ($n) => mb_strtolower($n) !== mb_strtolower($this->category))));
        }
        return array_values(array_unique($names));
    }

    /** Leads that have this category among their categories (primary or not). */
    public function scopeInCategory($query, string $name)
    {
        if (!self::linksAvailable()) {
            return $query->where('leads.category', $name);
        }
        return $query->whereExists(fn ($q) => $q->selectRaw('1')->from('lead_category_links')
            ->whereColumn('lead_category_links.lead_id', 'leads.id')->where('lead_category_links.name', $name));
    }

    /**
     * Keep lead_category_links in step with the single-category writes the rest of the app still does (flows, imports, the
     * edit form, create): setting leads.category to X makes X one of the lead's categories, and swaps out the old primary.
     */
    protected static function booted(): void
    {
        // the original owner is whoever the lead is FIRST given to — recorded right then, whichever path assigns it (auto-assign, manual, import …), so a
        // later move can never make the current holder look like the original one
        static::created(function (Lead $lead) {
            if ($lead->assigned_to && ! $lead->original_owner_id) { static::recordOriginalOwner($lead, (int) $lead->assigned_to); }
        });
        static::updated(function (Lead $lead) {
            if (! $lead->wasChanged('assigned_to') || $lead->original_owner_id) { return; }
            $first = $lead->getOriginal('assigned_to') ?: $lead->assigned_to;   // handed over from someone → they had it first; given an owner for the first time → that owner
            if ($first) { static::recordOriginalOwner($lead, (int) $first); }
        });

        // the lead's roles fill themselves at assign time: original owner (once) and follow-up staff (the current holder). Where the roles table is not there yet: nothing.
        static::created(function (Lead $lead) {
            if (! $lead->assigned_to) { return; }
            try { app(\App\Modules\Lead\Services\LeadRoleService::class)->syncAssignee($lead, null, (int) $lead->assigned_to); } catch (\Throwable $e) { /* roles not migrated yet, or the person is not eligible */ }
        });
        static::updated(function (Lead $lead) {
            if (! $lead->wasChanged('assigned_to') || ! $lead->assigned_to) { return; }
            try { app(\App\Modules\Lead\Services\LeadRoleService::class)->syncAssignee($lead, $lead->getOriginal('assigned_to') ? (int) $lead->getOriginal('assigned_to') : null, (int) $lead->assigned_to); } catch (\Throwable $e) { /* same */ }
        });

        // a contact remembers the channel it first came in through: the first lead's source fills it in, once
        static::created(function (Lead $lead) {
            if ($lead->source && $lead->contact_id && Contact::sourceAvailable()) {
                Contact::where('id', $lead->contact_id)->whereNull('source')->update(['source' => $lead->source]);
            }
        });

        // whoever owns the lead is who its open assignment (the Assignment Queue row) names, and both people's open-lead counters follow
        static::updated(function (Lead $lead) {
            if (! $lead->wasChanged('assigned_to')) { return; }
            try {
                $new = $lead->assigned_to ? (int) $lead->assigned_to : null;
                if ($new) {
                    LeadAssignment::where('lead_id', $lead->id)->whereIn('status', ['assigned', 'accepted'])->where(fn ($q) => $q->whereNull('staff_id')->orWhere('staff_id', '!=', $new))
                        ->update(['staff_id' => $new]);
                }
                foreach (array_filter([(int) $lead->getOriginal('assigned_to'), $new]) as $uid) { StaffAvailability::recountFor((int) $lead->company_id, (int) $uid); }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Lead owner sync failed: ' . $e->getMessage(), ['lead' => $lead->id]);
            }
        });

        // a closed lead (enrolled / lost) has nothing left to follow up — its open follow-ups AND to-dos (before or after today) and its scheduled
        // follow-up / call-back calendar entries are closed with it (cancelled, so they never show as pending or missed). Appointments and
        // meetings are kept — they may still happen. Reopening the lead does not bring any of it back.
        static::updated(function (Lead $lead) {
            if (! $lead->wasChanged('stage') || ! in_array($lead->stage, ['enrolled', 'lost'], true)) { return; }
            try {
                $reason = $lead->stage === 'enrolled' ? 'Lead enrolled' : 'Lead marked lost';
                CrmTask::where('lead_id', $lead->id)->where('status', 'open')
                    ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason]);
                CalendarEvent::where('lead_id', $lead->id)->where('status', 'scheduled')->whereIn('type', ['followup', 'callback'])
                    ->update(['status' => 'cancelled']);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Closing follow-ups of a closed lead failed: ' . $e->getMessage(), ['lead' => $lead->id]);
            }
        });

        // who completed the admission is recorded once, separately from the owner and the follow-up staff
        static::updated(function (Lead $lead) {
            if (! $lead->wasChanged('stage') || $lead->stage !== 'enrolled') { return; }
            try { app(\App\Modules\Lead\Services\LeadRoleService::class)->captureCloser($lead); }
            catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Recording the admission closer failed: ' . $e->getMessage(), ['lead' => $lead->id]); }
        });

        static::saved(function (Lead $lead) {
            $created = $lead->wasRecentlyCreated;
            if (!self::linksAvailable() || (!$created && !$lead->wasChanged('category'))) {
                return;
            }
            $old = $created ? null : $lead->getOriginal('category');
            $new = $lead->category !== null && trim((string) $lead->category) !== '' ? trim((string) $lead->category) : null;
            if ($old !== null && $old !== $new) {
                LeadCategoryLink::where('lead_id', $lead->id)->where('name', $old)->delete();
            }
            if ($new !== null) {
                LeadCategoryLink::firstOrCreate(['lead_id' => $lead->id, 'name' => $new], ['company_id' => $lead->company_id]);
            }
        });
    }

    public function assignments(): HasMany  { return $this->hasMany(LeadAssignment::class); }

    // ── Scopes ────────────────────────────────────────────────────────────────
    public function scopeActive($q)     { return $q->whereNotIn('stage', ['enrolled', 'lost']); }
    public function scopeEnrolled($q)   { return $q->where('stage', 'enrolled'); }
    public function scopeUnassigned($q) { return $q->whereNull('assigned_to'); }
    public function scopeForUser($q, int $userId) { return $q->where('assigned_to', $userId); }

    // ── Helpers ───────────────────────────────────────────────────────────────
    public function isActive(): bool   { return !in_array($this->stage, ['enrolled', 'lost']); }
    public function isEnrolled(): bool { return $this->stage === 'enrolled'; }
    public function isLost(): bool     { return $this->stage === 'lost'; }

    /** When this lead reached a terminal stage, whichever outcome — used by the "closed date" filter. */
    public function getClosedAtAttribute(): ?\Illuminate\Support\Carbon
    {
        return $this->enrolled_at ?? $this->lost_at;
    }

    /** Display label for `source` from config/lead_sources.php — falls back to the raw slug. */
    public function getSourceLabelAttribute(): string
    {
        return config("lead_sources.{$this->source}.label") ?? str_replace('_', ' ', (string) $this->source);
    }

    /**
     * Account-scoped visibility widening: origin_type => allowed origin_id list, for
     * every origin type the given user is actually restricted on (StaffAccountAccess).
     * A type the user is unrestricted for is simply absent from the result — used
     * alongside "assigned_to = user" so a restricted user also sees unassigned/shared
     * leads that came in through a WA session, WA Cloud number, or Instagram account
     * they've been explicitly granted access to.
     */
    public static function scopedOriginAccessFor(User $user): array
    {
        $result = [];
        foreach (['wa_session', 'phone_number', 'instagram_account'] as $type) {
            $ids = $user->allowedAccountIds($type);
            if ($ids !== null) {
                $result[$type] = $ids;
            }
        }
        return $result;
    }

    /** @param array<string,array<int>> $scopedOriginAccess from scopedOriginAccessFor() */
    public function isVisibleByOrigin(array $scopedOriginAccess): bool
    {
        if (!$this->origin_type || !isset($scopedOriginAccess[$this->origin_type])) {
            return false;
        }
        return in_array($this->origin_id, $scopedOriginAccess[$this->origin_type], true);
    }

    /**
     * Is one of these people working on this lead without being its current owner? — they hold its open follow-up (a cover moved the task but left the lead),
     * hold a role on it (original owner, follow-up, closer, receiver), or are on either side of a running temporary cover. Such a person must be able to open it.
     */
    public function involves(array $userIds): bool
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        if (! $ids) { return false; }
        if ($this->original_owner_id && in_array((int) $this->original_owner_id, $ids, true)) { return true; }
        $S = \Illuminate\Support\Facades\Schema::class; $DB = \Illuminate\Support\Facades\DB::class;
        if ($DB::table('crm_tasks')->where('lead_id', $this->id)->where('status', 'open')->whereIn('assigned_to', $ids)->exists()) { return true; }
        if (static::rolesAvailable() && $DB::table('lead_roles')->where('lead_id', $this->id)->whereNull('ended_at')->whereIn('user_id', $ids)->exists()) { return true; }
        if ($S::hasTable('lead_handovers') && $DB::table('lead_handovers')->where('lead_id', $this->id)->where('status', 'active')->where(fn ($q) => $q->whereIn('to_user_id', $ids)->orWhereIn('from_user_id', $ids))->exists()) { return true; }
        return false;
    }

    /**
     * The purchase amount: what the customer paid when they bought — the whole price for a one-time purchase, the FIRST payment for an installment plan. Null while nothing has been paid.
     */
    public function purchaseAmount(): ?float
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('lead_installment_plans')) {
                $plan = \Illuminate\Support\Facades\DB::table('lead_installment_plans')->where('lead_id', $this->id)->where('status', '!=', 'cancelled')->orderByDesc('id')->first();
                if ($plan) {
                    $first = \Illuminate\Support\Facades\DB::table('lead_installment_payments as p')->join('lead_installments as i', 'i.id', '=', 'p.installment_id')->where('i.plan_id', $plan->id)->whereNull('p.reversed_at')->orderBy('p.paid_on')->orderBy('p.id')->value('p.amount');
                    return $first !== null ? (float) $first : null;
                }
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('listing_sales')) {
                $sale = \Illuminate\Support\Facades\DB::table('listing_sales')->where('lead_id', $this->id)->whereNull('deleted_at')->orderBy('id')->value('amount');
                if ($sale !== null) { return (float) $sale; }
            }
        } catch (\Throwable $e) { /* tables not there yet */ }
        return null;
    }

    /** Stores the original owner without a second model event; quietly does nothing where the column is not there yet (migration not run). */
    private static function recordOriginalOwner(Lead $lead, int $userId): void
    {
        try {
            \Illuminate\Support\Facades\DB::table('leads')->where('id', $lead->id)->update(['original_owner_id' => $userId]);
            $lead->setAttribute('original_owner_id', $userId); $lead->syncOriginalAttribute('original_owner_id');
        } catch (\Throwable) { /* no such column yet: the feature is simply off until its migration runs */ }
    }

    /**
     * Who had this lead first. The stored original owner when there is one; for older leads that were moved before it was recorded, the person it came
     * FROM in its earliest move (or, when that move gave it its first owner, the person it went to). Null when nothing tells.
     */
    public function resolveOriginalOwnerId(bool $fromHistoryOnly = false): ?int
    {
        if ($this->original_owner_id && ! $fromHistoryOnly) { return (int) $this->original_owner_id; }
        $e = LeadEvent::where('lead_id', $this->id)->whereIn('event', ['assigned', 'reassigned_bulk', 'handover_permanent', 'handover_temporary', 'handed_over'])->orderBy('id')->get()
            ->first(fn ($x) => is_numeric($x->payload['from'] ?? null) || is_numeric($x->payload['to'] ?? null));
        if ($e) { return (int) (is_numeric($e->payload['from'] ?? null) ? $e->payload['from'] : $e->payload['to']); }
        return $fromHistoryOnly ? null : ($this->assigned_to ? (int) $this->assigned_to : null);
    }

    /** Writes the resolved original owner onto an older lead that never had one (never overwrites an existing one). */
    public function backfillOriginalOwner(): ?int
    {
        $id = $this->resolveOriginalOwnerId();
        if (! $this->original_owner_id && $id) { $this->forceFill(['original_owner_id' => $id])->save(); }
        return $id;
    }

    /** The original owner is set once — to whoever holds the lead when it first changes hands — and no transfer, switch or reassignment changes it afterwards. */
    public function fixOriginalOwner(): void
    {
        if (! $this->original_owner_id && $this->assigned_to) { $this->forceFill(['original_owner_id' => $this->assigned_to])->save(); }
    }
}
