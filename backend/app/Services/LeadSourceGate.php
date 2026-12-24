<?php

namespace App\Services;

use App\Models\Company;
use App\Models\HeldLead;
use App\Support\Entitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Switches for incoming lead capture, per source. A source (or account / campaign) that is OFF captures nothing at all — no lead, no held row.
 * The holding area (held_leads) is only for a source that is ON but set to review its new contacts.
 *
 * Which sources can be switched, and the plan feature each needs (a feature counts while it is in the plan OR is a
 * complimentary one that has not expired — Entitlements already applies that validity).
 */
class LeadSourceGate
{
    /** source => [label, icon, plan module or null when only "Leads" is needed] */
    public const SOURCES = [
        'wa_chat'        => ['WA Chat',             '💬', 'wa_chat'],
        'whatsapp_cloud' => ['WhatsApp Cloud API',  '☁️', 'wa_cloud'],
        'instagram'      => ['Instagram',           '📸', 'social_dm'],
        'website'        => ['Website chat widget', '🌐', 'web_widgets'],
        'meta_ads'       => ['Meta Ads',            '📣', 'meta_ads'],
        'flow'           => ['Flow Builder (auto)', '🔀', null],
        'api'            => ['Lead API (access tokens)', '🔌', null],
    ];

    /** source => the leads.origin_type of its accounts (what can be switched individually) */
    public const ACCOUNT_TYPES = [
        'wa_chat'        => 'wa_session',
        'whatsapp_cloud' => 'phone_number',
        'instagram'      => 'instagram_account',
        'website'        => 'widget',
        'meta_ads'       => 'meta_ads_account',
        'api'            => 'api_token',
    ];

    /** source => the leads.origin_type of a finer level inside an account that can also be switched by hand (a Meta ad campaign) */
    public const CAMPAIGN_TYPES = ['meta_ads' => 'ad_campaign'];

    /** @var array<int,array<string,bool>> */
    private static array $memo = [];
    /** @var array<int,array<string,string>> company => source => off|smart|all */
    private static array $reviewMemo = [];
    /** @var array<int,array<string,bool>> company => "type:id" => enabled */
    private static array $acctMemo = [];
    private static ?bool $heldHasAccount = null;

    public static function forgetMemo(): void { self::$reviewMemo = []; self::$memo = []; self::$acctMemo = []; self::$heldHasAccount = null; }

    /** Is this contact's number on the company's ignore list (Leads Settings → Ignored numbers)? 9876543210, 919876543210, +91 98765 43210 and
     *  09876543210 are one number: compared on the last 10 digits, over the contact's number AND its saved aliases. A WhatsApp privacy id is not
     *  a number and never matches. Each entry can be limited to chosen sources (e.g. only WA Chat); no sources ticked = all of them. */
    public static function isIgnoredNumber(int $companyId, int $contactId, ?string $sourceKey = null): bool
    {
        if (!Schema::hasTable('lead_ignored_numbers')) { return false; }
        $row = DB::table('contacts')->where('id', $contactId)->first(['phone', 'phone_aliases', 'wa_id']);
        if (!$row) { return false; }
        $raw = [(string) $row->phone];
        foreach ((array) json_decode((string) ($row->phone_aliases ?? ''), true) as $al) { $raw[] = (string) $al; }
        $tails = [];
        foreach ($raw as $r) {
            if ($r !== '' && \App\Models\Contact::isRealPhone($r, $row->wa_id)) { $tails[] = \App\Models\LeadIgnoredNumber::tailOf($r); }
        }
        if ($tails === []) { return false; }
        // an entry with no sources ticked = every source; otherwise only the ticked ones (a source we cannot name only matches "every source")
        return \App\Models\LeadIgnoredNumber::where('company_id', $companyId)->whereIn('tail', array_unique($tails))->get(['sources'])
            ->contains(fn ($r) => empty($r->sources) || ($sourceKey !== null && in_array($sourceKey, (array) $r->sources, true)));
    }

    /** What happens to a NEW contact on this source: off = lead at once | smart = check the conversation first | all = a team head reviews every one. */
    public static function reviewMode(int $companyId, string $source): string
    {
        if (!Schema::hasTable('lead_source_settings') || !Schema::hasColumn('lead_source_settings', 'review_mode')) {
            return 'off';
        }
        if (!isset(self::$reviewMemo[$companyId])) {
            self::$reviewMemo[$companyId] = DB::table('lead_source_settings')->where('company_id', $companyId)->pluck('review_mode', 'source')->all();
        }
        return self::$reviewMemo[$companyId][$source] ?? 'off';
    }

    /** The customer's own recent messages on this channel (oldest → newest), for the keyword check. Empty when the channel keeps none here. @return string[] */
    private static function inboundTexts(int $companyId, int $contactId, string $source): array
    {
        try {
            if ($source === 'website' && Schema::hasTable('widget_messages')) {
                return DB::table('widget_messages as m')->join('widget_conversations as c', 'c.id', '=', 'm.widget_conversation_id')
                    ->where('c.contact_id', $contactId)->where('m.role', 'visitor')->orderByDesc('m.id')->limit(8)->pluck('m.text')->reverse()->values()->all();
            }
            if ($source === 'instagram' && Schema::hasTable('instagram_messages')) {
                return DB::table('instagram_messages as m')->join('instagram_conversations as c', 'c.id', '=', 'm.instagram_conversation_id')
                    ->where('c.contact_id', $contactId)->where('m.direction', 'in')->whereNotNull('m.text')->orderByDesc('m.id')->limit(8)->pluck('m.text')->reverse()->values()->all();
            }
            if ($source === 'whatsapp_cloud' && Schema::hasTable('wa_messages')) {
                return DB::table('wa_messages as m')->join('wa_conversations as c', 'c.id', '=', 'm.conversation_id')
                    ->where('m.company_id', $companyId)->where('c.contact_id', $contactId)->where('m.direction', 'inbound')->where('m.type', 'text')
                    ->orderByDesc('m.id')->limit(8)->pluck('m.content')->reverse()
                    ->map(function ($c) { $a = is_array($c) ? $c : (json_decode((string) $c, true) ?: []); return (string) ($a['body'] ?? $a['text']['body'] ?? (is_string($a['text'] ?? null) ? $a['text'] : '')); })
                    ->filter()->values()->all();
            }
        } catch (\Throwable) {
            // a missing / different table must never stop a lead from being captured
        }
        return [];
    }

    /** What to show a reviewer when the message has no readable text: 🎤 for a voice note we could not transcribe, 🖼️ for a picture … */
    private static function kindLabel(string $kind): ?string
    {
        return match ($kind) {
            'voice', 'audio', 'ptt' => '🎤 Voice message (could not be read)',
            'image' => '🖼️ Image', 'video' => '🎞️ Video', 'document' => '📄 Document', 'sticker' => '🙂 Sticker', 'location' => '📍 Location',
            'contacts', 'vcard' => '👤 Contact card',
            default => null,
        };
    }

    /** Is this single account (WA session / phone number / Instagram account / widget / ad account) switched on? No row = on. */
    public static function accountOn(int $companyId, string $type, int $id): bool
    {
        if (!Schema::hasTable('lead_account_switches')) {
            return true;
        }
        if (!isset(self::$acctMemo[$companyId])) {
            self::$acctMemo[$companyId] = DB::table('lead_account_switches')->where('company_id', $companyId)->get()
                ->mapWithKeys(fn ($r) => ["{$r->origin_type}:{$r->origin_id}" => (bool) $r->is_enabled])->all();
        }
        return self::$acctMemo[$companyId]["{$type}:{$id}"] ?? true;
    }

    /** The account a lead came through: an explicit account_type/account_id (Meta Ads — its origin is the campaign), else the origin when that is this source's account type. @return array{0:string,1:int}|null */
    private static function accountOf(string $source, array $attrs): ?array
    {
        $type = self::ACCOUNT_TYPES[$source] ?? null;
        if ($type === null) { return null; }
        if (($attrs['account_type'] ?? null) === $type && !empty($attrs['account_id'])) { return [$type, (int) $attrs['account_id']]; }
        if (($attrs['origin_type'] ?? null) === $type && !empty($attrs['origin_id'])) { return [$type, (int) $attrs['origin_id']]; }
        return null;
    }

    /** Names a channel writes → the gated source it belongs to, or null when that source cannot be switched. */
    public static function canonical(?string $source): ?string
    {
        return match ($source) {
            'wa_chat' => 'wa_chat',
            'whatsapp_cloud' => 'whatsapp_cloud',
            'instagram', 'instagram_dm' => 'instagram',
            'website', 'website_widget', 'widget' => 'website',
            'meta_ads' => 'meta_ads',
            'flow' => 'flow',
            'api' => 'api',
            default => null,
        };
    }

    /** Every stored spelling of one source (older leads say website_widget / instagram_dm): filtering by one finds them all. */
    public static function aliases(string $source): array
    {
        return match (self::canonical($source)) {
            'instagram' => ['instagram', 'instagram_dm'],
            'website'   => ['website', 'website_widget', 'widget'],
            default     => [$source],
        };
    }

    /** The alias spellings that are NOT the main key — they never get their own entry in a source list. */
    public const ALIAS_KEYS = ['website_widget', 'widget', 'instagram_dm'];

    public static function available(Company $company, string $source): bool
    {
        $module = self::SOURCES[$source][2] ?? null;
        return $module === null ? Entitlements::has($company, 'leads') : Entitlements::has($company, $module);
    }

    /** Is this source switched on? (no row = on; a source whose feature is not available is left alone — it cannot deliver anyway) */
    public static function isOn(int $companyId, string $source): bool
    {
        if (!Schema::hasTable('lead_source_settings')) {
            return true;
        }
        if (!isset(self::$memo[$companyId])) {
            self::$memo[$companyId] = DB::table('lead_source_settings')->where('company_id', $companyId)->pluck('is_enabled', 'source')->map(fn ($v) => (bool) $v)->all();
        }
        return self::$memo[$companyId][$source] ?? true;
    }

    /**
     * Which switched-off sources / accounts the given leads came through, with counts, biggest first: [{source, account, count}].
     * `$leads` is a query already limited to the company's unassigned open leads.
     */
    public static function offBreakdown(int $companyId, $leads): array
    {
        $off = self::offConstraint($companyId);
        if (!$off) {
            return [];
        }

        return (clone $leads)->where($off)->reorder()->selectRaw('source, origin_label, COUNT(*) as c')->groupBy('source', 'origin_label')->orderByDesc('c')->limit(8)->get()
            ->map(fn ($r) => [
                'source'  => (($k = self::canonical($r->source)) !== null ? (self::SOURCES[$k][0] ?? null) : null) ?? ($r->source ?: 'Unknown source'),
                'account' => $r->origin_label ?: null,
                'count'   => (int) $r->c,
            ])->all();
    }

    /** Every raw lead.source spelling that maps to a gated source. */
    private const RAW_SOURCES = ['wa_chat', 'whatsapp_cloud', 'instagram', 'instagram_dm', 'website', 'website_widget', 'widget', 'meta_ads', 'flow', 'api'];

    /**
     * A query constraint for "leads that came through a switched-off source or account" (the same rule as leadIsOff, but as SQL, so counts and
     * batches never load every lead). Returns null when nothing is switched off. Use: `$q->where($constraint)` for the off ones, `$q->whereNot($constraint)` for the rest.
     */
    public static function offConstraint(int $companyId): ?\Closure
    {
        self::forgetMemo();
        $rawOff = array_values(array_filter(self::RAW_SOURCES, fn ($raw) => ($k = self::canonical($raw)) !== null && !self::isOn($companyId, $k)));
        $pairs = [];
        if (Schema::hasTable('lead_account_switches')) {
            $pairs = DB::table('lead_account_switches')->where('company_id', $companyId)->where('is_enabled', false)->get(['origin_type', 'origin_id'])
                ->map(fn ($r) => [(string) $r->origin_type, (int) $r->origin_id])->all();
        }
        if (!$rawOff && !$pairs) {
            return null;
        }

        return function ($q) use ($rawOff, $pairs) {
            $q->where(function ($w) use ($rawOff, $pairs) {
                if ($rawOff) { $w->whereIn('source', $rawOff); }
                foreach ($pairs as [$type, $id]) { $w->orWhere(fn ($a) => $a->where('origin_type', $type)->where('origin_id', $id)); }
            });
        };
    }

    /** Is the source / account / campaign this lead came through switched OFF? An off source is not considered for assignment and notifies nobody. Not memoised: queue workers live long. */
    public static function leadIsOff(?\App\Models\Lead $lead, ?string $fallbackSource = null): bool
    {
        $key = self::canonical($lead?->source ?: $fallbackSource);
        if ($key === null) { return false; }
        $cid = (int) ($lead?->company_id);
        self::forgetMemo();
        if ($lead && !self::isOn($cid, $key)) { return true; }
        if ($lead && $lead->origin_type && $lead->origin_id) { return !self::accountOn($cid, (string) $lead->origin_type, (int) $lead->origin_id); }
        return false;
    }

    /** A channel + the single account it arrived on (WA session / phone number …): is either switched OFF? For AI-agent paths that run before any lead exists. */
    public static function channelIsOff(int $companyId, string $source, ?string $originType = null, ?int $originId = null): bool
    {
        $key = self::canonical($source);
        if ($key === null) { return false; }
        self::forgetMemo();
        if (!self::isOn($companyId, $key)) { return true; }
        return $originType !== null && $originId ? !self::accountOn($companyId, $originType, $originId) : false;
    }

    /** Same, for an assignment (its lead, else the open lead of its contact). */
    public static function assignmentIsOff(\App\Models\LeadAssignment $a): bool
    {
        $lead = $a->lead_id ? \App\Models\Lead::find($a->lead_id)
            : \App\Models\Lead::where('company_id', $a->company_id)->where('contact_id', $a->contact_id)->whereNotIn('stage', ['enrolled', 'lost'])->latest('id')->first();
        if (!$lead) {
            $key = self::canonical((string) $a->source_type);
            return $key !== null && (self::forgetMemo() || !self::isOn((int) $a->company_id, $key));
        }
        return self::leadIsOff($lead, (string) $a->source_type);
    }

    /**
     * Call right before creating a lead from an incoming channel.
     * Returns true when the source / account / campaign is OFF (nothing is captured) or the contact was put on hold for review — the caller must NOT create the lead.
     *
     * @param array<string,mixed> $attrs origin_type / origin_id / origin_label / campaign_id / wa_open_campaign_id / flow_node_id / category / priority / notes
     */
    public static function intercept(int $companyId, int $contactId, ?string $source, array $attrs = []): bool
    {
        $key = self::canonical($source);
        if (self::isIgnoredNumber($companyId, $contactId, $key)) { return true; }   // Leads Settings → Ignored numbers: a staff member's own chat is never a lead
        if ($key === null || !Schema::hasTable('held_leads')) {
            return false;
        }
        $sourceOff = !self::isOn($companyId, $key);
        $acct = self::accountOf($key, $attrs);
        $accountOff = $acct !== null && !self::accountOn($companyId, $acct[0], $acct[1]);
        // a single campaign inside an account (Meta Ads): the lead's origin IS the campaign
        $campType = self::CAMPAIGN_TYPES[$key] ?? null;
        $campaignOff = $campType !== null && ($attrs['origin_type'] ?? null) === $campType && !empty($attrs['origin_id'])
            && !self::accountOn($companyId, $campType, (int) $attrs['origin_id']);
        // A switch that is OFF captures nothing: no lead and no held row (the contact itself is only a chat contact). Held rows now come
        // only from a source that is ON but set to review its new contacts. A lapsed feature is never blocked here.
        if ($sourceOff || $accountOff || $campaignOff) {
            $company = Company::find($companyId);
            return !($company && !self::available($company, $key));
        }
        $review = [];   // set when the source is ON but its new contacts wait for a team head
        if (!$sourceOff && !$accountOff && !$campaignOff) {
            $mode = self::reviewMode($companyId, $key);
            if ($mode === 'off') {
                return false;
            }
            if ($mode === 'smart') {
                if (in_array($key, ['meta_ads', 'flow', 'api'], true)) {
                    return false;   // a lead-form / flow contact is an enquiry by definition — nothing to check
                }
                $texts = self::inboundTexts($companyId, $contactId, $key);
                // the message that just arrived is not stored yet when this runs — add it (a voice note arrives as its transcript)
                $now = trim((string) ($attrs['text'] ?? ''));
                if ($now !== '' && end($texts) !== $now) { $texts[] = $now; }
                $kind = (string) ($attrs['kind'] ?? 'text');
                if ($key === 'wa_chat' && !$texts || !$texts) {
                    // WA Chat keeps its messages on the phone gateway; its conversation label (when one exists) stands in for the text check
                    $t = \App\Models\ConversationTopic::where('company_id', $companyId)->where('contact_id', $contactId)->orderByDesc('classified_at')->first();
                    if ($t) { $review = ['topic' => $t->topic, 'topic_confidence' => $t->confidence, 'sample_text' => self::kindLabel($kind), 'confident' => $t->confidence >= 0.55]; }
                    else { $review = ['topic' => 'other', 'topic_confidence' => 0.0, 'sample_text' => self::kindLabel($kind) ?? '(nothing readable yet)', 'confident' => false]; }
                } else {
                    $r = \App\Services\Topics\TopicRules::classify($texts);
                    $review = ['topic' => $r['topic'], 'topic_confidence' => $r['confidence'], 'sample_text' => mb_substr((string) end($texts), 0, 400), 'confident' => $r['confident']];
                }
                if (($review['topic'] ?? null) === 'lead_enquiry' && ($review['confident'] ?? false)) {
                    // it reads like a real enquiry: no waiting — and clear any earlier hold for this contact
                    HeldLead::where('company_id', $companyId)->where('contact_id', $contactId)->where('source', $key)->where('status', 'held')->where('held_reason', 'needs_review')
                        ->update(['status' => 'moved', 'handled_at' => now(), 'result_note' => 'The conversation turned into a lead enquiry — lead created automatically.']);
                    return false;
                }
            }
            $review = ['reason' => 'needs_review'] + $review;
        }
        $company = Company::find($companyId);
        if ($company && !self::available($company, $key)) {
            return false;   // the feature lapsed (e.g. a complimentary period ended) — do not hold what the plan no longer covers
        }

        $now = now();
        $row = HeldLead::where('company_id', $companyId)->where('contact_id', $contactId)->where('source', $key)->where('status', 'held')->first();
        $fill = array_filter(array_intersect_key($attrs, array_flip(['origin_type', 'origin_id', 'origin_label', 'campaign_id', 'wa_open_campaign_id', 'flow_node_id', 'category', 'priority', 'notes'])), fn ($v) => $v !== null && $v !== '');
        self::$heldHasAccount ??= Schema::hasColumn('held_leads', 'held_reason');
        if (self::$heldHasAccount) {
            $fill += ['held_reason' => $review ? 'needs_review' : ($sourceOff ? 'source_off' : ($accountOff ? 'account_off' : 'campaign_off'))] + ($acct ? ['account_type' => $acct[0], 'account_id' => $acct[1]] : []);
            if ($review && Schema::hasColumn('held_leads', 'topic')) {
                $fill += array_filter(array_intersect_key($review, array_flip(['topic', 'topic_confidence', 'sample_text'])), fn ($v) => $v !== null);
            }
        }
        if ($row) {
            $row->fill($fill)->forceFill(['hits' => $row->hits + 1, 'last_captured_at' => $now])->save();
        } else {
            $row = HeldLead::create($fill + ['company_id' => $companyId, 'contact_id' => $contactId, 'source' => $key, 'status' => 'held', 'hits' => 1, 'first_captured_at' => $now, 'last_captured_at' => $now]);
        }
        if ($review) { app(\App\Modules\Lead\Services\HeldLeadService::class)->autoAssign($row); }   // a contact waiting for review goes to a staff member to check
        return true;
    }

    /**
     * A tap that is NOT an enquiry (a technical issue, a complaint …): keep the contact in Lead Review (Held) under its topic instead of making a lead.
     * A staff member can still "move to leads" from there. Same contact + source stays ONE waiting row (its hits count up). Ignored numbers are skipped.
     */
    public static function holdOther(int $companyId, int $contactId, string $source, string $topic, array $attrs = []): void
    {
        try {
            if (!Schema::hasTable('held_leads') || self::isIgnoredNumber($companyId, $contactId, self::canonical($source))) { return; }
            $now = now();
            $fill = array_filter(array_intersect_key($attrs, array_flip(['origin_type', 'origin_id', 'origin_label', 'flow_node_id', 'sample_text'])), fn ($v) => $v !== null && $v !== '');
            if (Schema::hasColumn('held_leads', 'held_reason')) { $fill['held_reason'] = 'flow_other'; }
            if (Schema::hasColumn('held_leads', 'topic')) { $fill['topic'] = $topic; $fill['topic_confidence'] = 1.0; }
            $row = HeldLead::where('company_id', $companyId)->where('contact_id', $contactId)->where('source', $source)->where('status', 'held')->where('held_reason', 'flow_other')->first();
            if ($row) { $row->fill($fill)->forceFill(['hits' => $row->hits + 1, 'last_captured_at' => $now])->save(); return; }
            $row = HeldLead::create($fill + ['company_id' => $companyId, 'contact_id' => $contactId, 'source' => $source, 'status' => 'held', 'hits' => 1, 'first_captured_at' => $now, 'last_captured_at' => $now]);
            app(\App\Modules\Lead\Services\HeldLeadService::class)->autoAssign($row);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Flow "other" capture failed: ' . $e->getMessage());   // never breaks the chat
        }
    }
}
