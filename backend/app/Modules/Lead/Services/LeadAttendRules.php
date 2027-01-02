<?php

namespace App\Modules\Lead\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Assignment rules → "Not attended": what happens to a lead its staff member does not pick up. Three kinds are set apart, each with its own switch, time and action:
 *   new_leads         a fresh lead nobody has contacted within N minutes of it being assigned
 *   transferred_leads a lead moved to someone (by hand or by a rule) that the new owner has not contacted within N minutes
 *   missed_leads      a lead whose follow-up went overdue by N minutes without a call, and/or that has had no contact for N days
 * action: reassign = straight to an available colleague · unassign = back to the unassigned pool, for auto-assign to route again.
 */
class LeadAttendRules
{
    public const KINDS = ['new_leads', 'transferred_leads', 'missed_leads'];

    public static function defaults(): array
    {
        $base = ['enabled' => false, 'action' => 'reassign', 'max_moves' => 3, 'working_hours_only' => true, 'avoid_previous' => true];
        return [
            'new_leads'         => $base + ['minutes' => 30],
            'transferred_leads' => $base + ['minutes' => 60],
            'missed_leads'      => $base + ['minutes' => 60, 'idle_days' => 0],
        ];
    }

    /** The company's rules with every missing value filled from the defaults (nothing saved yet = all off). */
    public static function for(int $companyId): array
    {
        $saved = Schema::hasTable('lead_attend_rules') ? json_decode((string) DB::table('lead_attend_rules')->where('company_id', $companyId)->value('rules'), true) : null;
        $out = self::defaults();
        foreach (self::KINDS as $k) { $out[$k] = array_merge($out[$k], is_array($saved[$k] ?? null) ? $saved[$k] : []); }
        return $out;
    }

    public static function save(int $companyId, array $in): array
    {
        $clean = self::defaults();
        foreach (self::KINDS as $k) {
            $r = is_array($in[$k] ?? null) ? $in[$k] : [];
            $clean[$k]['enabled'] = (bool) ($r['enabled'] ?? false);
            $clean[$k]['minutes'] = max(5, min(60 * 24 * 30, (int) ($r['minutes'] ?? $clean[$k]['minutes'])));
            $clean[$k]['action'] = in_array($r['action'] ?? '', ['reassign', 'unassign'], true) ? $r['action'] : 'reassign';
            $clean[$k]['max_moves'] = max(1, min(10, (int) ($r['max_moves'] ?? 3)));
            $clean[$k]['working_hours_only'] = (bool) ($r['working_hours_only'] ?? true);
            $clean[$k]['avoid_previous'] = (bool) ($r['avoid_previous'] ?? true);
            if ($k === 'missed_leads') { $clean[$k]['idle_days'] = max(0, min(365, (int) ($r['idle_days'] ?? 0))); }
        }
        DB::table('lead_attend_rules')->updateOrInsert(['company_id' => $companyId], ['rules' => json_encode($clean), 'updated_at' => now(), 'created_at' => now()]);
        return $clean;
    }
}
