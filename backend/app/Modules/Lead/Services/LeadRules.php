<?php

namespace App\Modules\Lead\Services;

use App\Models\Company;

/**
 * Company-wide lead rules set in Leads Settings (companies.settings.lead_rules):
 *   verify_converted  — converted / enrolled leads wait for a person to verify them (off = approved automatically)
 *   verify_closed     — closed / lost leads wait for verification (off = approved automatically)
 *   verify_deleted    — a deleted lead must be verified before it can be deleted permanently
 *   held_discard_approval — a staff member's "not a lead" on a held contact is only a request until a manager approves it
 *   held_auto_assign  — new held contacts are handed to staff automatically (to the person who already has that customer, else round robin over held_staff_ids / everyone)
 *   count_approved_only — targets and incentives count only admissions that have been approved (default off: every conversion counts at once)
 *   handover_recall   — a temporary cover is recalled automatically when it ends ('auto', default) or only when a person recalls it ('manual')
 *   leave_distribution — when someone goes on leave: 'manual' (default, an admin picks the cover) | 'even' | 'least_loaded' (their leads are covered temporarily by the staff who are present)
 *   leave_return      — when a cover ends: 'restore' (default, work goes back) | 'keep' (follow-up stays with the cover; the owner never changes) | 'ask' (an admin decides per lead)
 *   handover_recall 'approval' — a due cover waits in the "Waiting for your decision" list
 *   recall_time       — 'HH:MM': automatic recall waits until this time of day (empty = at the next hourly run)
 *   leave_new_leads   — 'rules' (default) | 'cover': a new lead picked for someone on leave goes to whoever covers them
 *   leave_extend_allowed — an approved leave that continues a cover extends it (default on)
 *   reassign_permission — 'manage' (anyone who manages leads, default) | 'admin' (company owner only) may start / hand on a cover
 *   handover_notify_admin — tell the company owner(s) when a cover starts, is handed on or recalled (default on)
 *   cover_approval    — 'none' (default) | 'required': a temporary assignment or reassignment made by anyone but the company owner waits for the owner's approval
 *   switch_approval   — 'required' (default): a staff member's switch-leads request waits for a manager | 'none': it is approved and the leads move at once
 *   show_lead_cost    — the "Lead cost" (what a lead cost to get: ad spend etc.) is shown and asked for on conversion, lead edit and verification (default on; off hides it everywhere)
 *   show_deal_value   — "Deal value" (the product / service cost) is shown and asked for on conversion, lead edit and the sales lists (default on; off: it is taken from the product's listed price)
 *   show_purchase_amount — "Purchase amount" (what the customer pays: the whole price for a one-time purchase, the FIRST payment for installments) is shown and asked for (default on)
 *   lost_returns_to_same_staff — a customer whose earlier lead was marked Lost and who comes back goes straight to the SAME staff member: no routing rules, pool, working hours or lead limit are asked (default on)
 *   require_item_on_enroll — a lead cannot be enrolled / converted without choosing its product / service (default on)
 *   cover_mode        — Follow-up Cover works on the 'date' alone, or on 'datetime' (date + a time of day)
 */
class LeadRules
{
    public const DEFAULTS = ['verify_converted' => true, 'verify_closed' => true, 'verify_deleted' => false, 'cover_mode' => 'datetime', 'held_discard_approval' => false, 'held_auto_assign' => true, 'held_staff_ids' => [], 'handover_recall' => 'auto', 'count_approved_only' => false, 'count_approved_since' => null, 'leave_distribution' => 'manual', 'leave_return' => 'restore', 'recall_time' => '', 'leave_new_leads' => 'rules', 'leave_extend_allowed' => true, 'reassign_permission' => 'manage', 'handover_notify_admin' => true, 'cover_approval' => 'none', 'switch_approval' => 'required', 'show_lead_cost' => true, 'show_deal_value' => true, 'show_purchase_amount' => true, 'require_item_on_enroll' => true, 'lost_returns_to_same_staff' => true];

    public static function get(int $companyId): array
    {
        $saved = (array) ((Company::find($companyId)?->settings ?? [])['lead_rules'] ?? []);
        $r = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        $r['cover_mode'] = $r['cover_mode'] === 'date' ? 'date' : 'datetime';
        $r['count_approved_only'] = (bool) $r['count_approved_only'];
        $r['count_approved_since'] = $r['count_approved_only'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['count_approved_since']) ? (string) $r['count_approved_since'] : null;   // admissions before this day are not held to the new rule
        $r['leave_distribution'] = in_array($r['leave_distribution'], ['even', 'least_loaded'], true) ? $r['leave_distribution'] : 'manual';
        $r['leave_return'] = in_array($r['leave_return'], ['keep', 'ask'], true) ? $r['leave_return'] : 'restore';
        $r['handover_recall'] = in_array($r['handover_recall'], ['manual', 'approval'], true) ? $r['handover_recall'] : 'auto';
        $r['recall_time'] = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $r['recall_time']) ? (string) $r['recall_time'] : '';
        $r['leave_new_leads'] = $r['leave_new_leads'] === 'cover' ? 'cover' : 'rules';
        $r['reassign_permission'] = $r['reassign_permission'] === 'admin' ? 'admin' : 'manage';
        $r['cover_approval'] = $r['cover_approval'] === 'required' ? 'required' : 'none';
        $r['switch_approval'] = $r['switch_approval'] === 'none' ? 'none' : 'required';
        foreach (['show_lead_cost', 'show_deal_value', 'show_purchase_amount', 'require_item_on_enroll', 'lost_returns_to_same_staff'] as $k) { $r[$k] = (bool) $r[$k]; }
        foreach (['leave_extend_allowed', 'handover_notify_admin'] as $k) { $r[$k] = (bool) $r[$k]; }   // temporary cover ends by itself, or waits for a person to press Recall
        foreach (['verify_converted', 'verify_closed', 'verify_deleted', 'held_discard_approval', 'held_auto_assign'] as $k) { $r[$k] = (bool) $r[$k]; }
        $r['held_staff_ids'] = array_values(array_filter(array_map('intval', (array) ($r['held_staff_ids'] ?? []))));
        return $r;
    }

    /** Narrows a leads query (Eloquent or DB::table) to the admissions that count: all of them, or — when approval is required — the approved ones plus those converted before the rule began. */
    public static function onlyCountedAdmissions($q, int $companyId, string $table = 'leads')
    {
        if (!self::countApprovedOnly($companyId)) { return $q; }
        $since = self::approvedSince($companyId);
        return $q->where(fn ($w) => $w->whereNotNull("{$table}.verified_at")->when($since, fn ($x) => $x->orWhere("{$table}.enrolled_at", '<', $since)));
    }

    /** Same for a listing_sales query: sales with no lead, sales from before the rule began, and sales of approved admissions that are still admissions. */
    public static function onlyCountedSales($q, int $companyId, string $table = 'listing_sales')
    {
        if (!self::countApprovedOnly($companyId)) { return $q; }
        $since = self::approvedSince($companyId);
        $approved = \Illuminate\Support\Facades\DB::table('leads')->where('company_id', $companyId)->where('stage', 'enrolled')->whereNotNull('verified_at')->select('id');
        return $q->where(fn ($w) => $w->whereNull("{$table}.lead_id")->when($since, fn ($x) => $x->orWhere("{$table}.sold_at", '<', $since))->orWhereIn("{$table}.lead_id", $approved));
    }

    /** SQL fragment for a raw "converted" subquery on a leads row aliased `l` (no bindings; the date comes from a validated setting). */
    public static function countedAdmissionsSql(int $companyId, string $alias = 'l'): string
    {
        if (!self::countApprovedOnly($companyId)) { return ''; }
        $since = self::approvedSince($companyId);
        return " AND ({$alias}.verified_at IS NOT NULL" . ($since ? " OR {$alias}.enrolled_at < '{$since}'" : '') . ')';
    }

    /** Do targets and incentives wait for an admission to be approved? */
    public static function countApprovedOnly(int $companyId): bool
    {
        return self::get($companyId)['count_approved_only'];
    }

    /** The day the "approved only" rule began: sales and conversions before it keep counting as they did. Null = no cut-off. */
    public static function approvedSince(int $companyId): ?string
    {
        return self::get($companyId)['count_approved_since'];
    }

    /** Does a lead that just reached this stage have to wait for verification? */
    public static function needsVerification(int $companyId, string $stage): bool
    {
        $r = self::get($companyId);
        if ($stage === 'enrolled') { return $r['verify_converted']; }
        if ($stage === 'lost') { return $r['verify_closed']; }
        return true;
    }

    /** May this person start, hand on or recall a temporary cover? Everyone with the permission, or — when the company says so — only the company owner. */
    public static function canReassign(?\App\Models\User $user, int $companyId): bool
    {
        if (!$user) { return false; }
        return self::get($companyId)['reassign_permission'] !== 'admin' || $user->isSuperAdmin() || $user->isOwner();
    }

    /** Does this person's temporary assignment have to be approved first? (the company asks for approval and they are not the company owner) */
    public static function coverNeedsApproval(?\App\Models\User $user, int $companyId): bool
    {
        return $user && self::get($companyId)['cover_approval'] === 'required' && !self::canApproveCover($user);
    }

    public static function canApproveCover(?\App\Models\User $user): bool
    {
        return $user && ($user->isSuperAdmin() || $user->isOwner());
    }
}
