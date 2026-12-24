<?php

namespace App\Modules\Lead\Services;

use App\Models\Company;

/**
 * Company-wide lead rules set in Leads Settings (companies.settings.lead_rules):
 *   verify_converted  — converted / enrolled leads wait for a person to verify them (off = approved automatically)
 *   verify_closed     — closed / lost leads wait for verification (off = approved automatically)
 *   verify_deleted    — a deleted lead must be verified before it can be deleted permanently
 *   held_discard_approval — a staff member's "not a lead" on a held contact is only a request until a manager approves it
 *   cover_mode        — Follow-up Cover works on the 'date' alone, or on 'datetime' (date + a time of day)
 */
class LeadRules
{
    public const DEFAULTS = ['verify_converted' => true, 'verify_closed' => true, 'verify_deleted' => false, 'cover_mode' => 'datetime', 'held_discard_approval' => false];

    public static function get(int $companyId): array
    {
        $saved = (array) ((Company::find($companyId)?->settings ?? [])['lead_rules'] ?? []);
        $r = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        $r['cover_mode'] = $r['cover_mode'] === 'date' ? 'date' : 'datetime';
        foreach (['verify_converted', 'verify_closed', 'verify_deleted', 'held_discard_approval'] as $k) { $r[$k] = (bool) $r[$k]; }
        return $r;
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
