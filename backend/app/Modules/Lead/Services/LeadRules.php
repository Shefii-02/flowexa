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
 *   cover_mode        — Follow-up Cover works on the 'date' alone, or on 'datetime' (date + a time of day)
 */
class LeadRules
{
    public const DEFAULTS = ['verify_converted' => true, 'verify_closed' => true, 'verify_deleted' => false, 'cover_mode' => 'datetime', 'held_discard_approval' => false, 'held_auto_assign' => true, 'held_staff_ids' => [], 'handover_recall' => 'auto', 'count_approved_only' => false];

    public static function get(int $companyId): array
    {
        $saved = (array) ((Company::find($companyId)?->settings ?? [])['lead_rules'] ?? []);
        $r = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        $r['cover_mode'] = $r['cover_mode'] === 'date' ? 'date' : 'datetime';
        $r['count_approved_only'] = (bool) $r['count_approved_only'];
        $r['handover_recall'] = $r['handover_recall'] === 'manual' ? 'manual' : 'auto';   // temporary cover ends by itself, or waits for a person to press Recall
        foreach (['verify_converted', 'verify_closed', 'verify_deleted', 'held_discard_approval', 'held_auto_assign'] as $k) { $r[$k] = (bool) $r[$k]; }
        $r['held_staff_ids'] = array_values(array_filter(array_map('intval', (array) ($r['held_staff_ids'] ?? []))));
        return $r;
    }

    /** Do targets and incentives wait for an admission to be approved? */
    public static function countApprovedOnly(int $companyId): bool
    {
        return self::get($companyId)['count_approved_only'];
    }

    /** Does a lead that just reached this stage have to wait for verification? */
    public static function needsVerification(int $companyId, string $stage): bool
    {
        $r = self::get($companyId);
        if ($stage === 'enrolled') { return $r['verify_converted']; }
        if ($stage === 'lost') { return $r['verify_closed']; }
        return true;
    }
}
