<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Modules\Lead\Services\LeadFollowUpService;
use App\Services\OpenLeadResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Normalises customers who already have SEVERAL open leads for the same product / service (or all without one) — the rule today is one open lead per customer.
 * Only OPEN leads are considered: enrolled / lost leads are history and stay as they are (a returning customer is a new enquiry).
 *
 * The lead kept is the oldest one that has an owner (else the oldest). Every other open lead of that customer is folded into it:
 *   · its activities, follow-ups / tasks, calendar entries, visits and timeline move to the kept lead,
 *   · the channel it came through is recorded on the kept lead as "New request from the same customer via …" (timeline + activity table),
 *   · the extra lead is deleted (soft — it appears under Deleted Leads with "Merged into lead #N" and can be restored).
 * A lead with money on it (installments), or a running handover, is never merged — it is listed for a person to decide.
 *
 *   php artisan leads:merge-duplicates                 # report only (default)
 *   php artisan leads:merge-duplicates --apply         # do it
 *   php artisan leads:merge-duplicates --company=3 --apply
 */
class MergeDuplicateOpenLeads extends Command
{
    protected $signature = 'leads:merge-duplicates {--apply : actually merge (default: only report)} {--company= : limit to one company id}';
    protected $description = 'Fold customers\' duplicate open leads (same product / service) into one, keeping every source on its activity table';

    /** tables whose rows follow the lead when it is merged */
    private const MOVE = ['lead_activities', 'crm_tasks', 'calendar_events', 'lead_events', 'lead_visits'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $groups = 0; $merged = 0; $held = 0;

        foreach (DB::table('companies')->when($this->option('company'), fn ($q) => $q->where('id', (int) $this->option('company')))->pluck('id') as $cid) {
            $closed = LeadFollowUpService::closedStages((int) $cid);
            $dupes = Lead::where('company_id', $cid)->whereNotIn('stage', $closed)->whereNotNull('contact_id')
                ->get()->groupBy(fn ($l) => $l->contact_id . ':' . ($l->listing_id ?: 0))->filter(fn ($g) => $g->count() > 1);

            foreach ($dupes as $leads) {
                $groups++;
                $leads = $leads->sortBy('id')->values();
                $keep = $leads->first(fn ($l) => $l->assigned_to) ?? $leads->first();
                $name = DB::table('contacts')->where('id', $keep->contact_id)->value('name') ?: 'Contact #' . $keep->contact_id;
                $this->line("Company #{$cid} · {$name}: keep lead #{$keep->id} ({$keep->source}) ← " . $leads->where('id', '!=', $keep->id)->map(fn ($l) => "#{$l->id} ({$l->source}, {$l->stage})")->implode(', '));

                foreach ($leads->where('id', '!=', $keep->id) as $dup) {
                    if ($why = $this->blocked($dup)) { $held++; $this->warn("   #{$dup->id} left alone — {$why}"); continue; }
                    $merged++;
                    if (! $apply) { continue; }
                    DB::transaction(function () use ($keep, $dup) {
                        foreach (self::MOVE as $table) {
                            if (Schema::hasTable($table)) { DB::table($table)->where('lead_id', $dup->id)->update(['lead_id' => $keep->id]); }
                        }
                        OpenLeadResolver::noteRepeat($keep->fresh(), (string) ($dup->source ?: 'unknown'), ['origin' => $dup->origin_label, 'note' => 'merged from lead #' . $dup->id]);
                        $dup->forceFill(['delete_reason' => "Merged into lead #{$keep->id}", 'deleted_by' => null])->save();
                        $dup->delete();
                    });
                }
            }
        }

        $this->info("{$groups} customer(s) with duplicate open leads · {$merged} extra lead(s) " . ($apply ? 'merged' : 'would be merged') . " · {$held} left for a person to decide.");
        if (! $apply && $merged) { $this->line('Report only — add --apply to merge.'); }
        return self::SUCCESS;
    }

    /** Why this lead must not be merged automatically, or null. */
    private function blocked(Lead $l): ?string
    {
        if (Schema::hasTable('lead_installment_plans') && DB::table('lead_installment_plans')->where('lead_id', $l->id)->exists()) { return 'it has an installment plan'; }
        if (Schema::hasTable('lead_handovers') && DB::table('lead_handovers')->where('lead_id', $l->id)->where('status', 'active')->exists()) { return 'it is on a running cover'; }
        if ($l->sale_value) { return 'it has a sale value'; }
        return null;
    }
}
