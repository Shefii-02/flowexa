<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\LeadEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Joins repeated leads of the same customer: same company + same phone number (whatever its spelling, so a customer saved as two contact rows is one
 * customer), all still open. The category does not matter — an extra lead's categories are added to the kept one.
 * The oldest open lead is kept; the others' history, tasks, assignments and notes move onto it and the extras are soft-deleted.
 * Won/lost leads are never touched (they are finished opportunities, not repeats) — that includes a company's own won / lost stages.
 * The product / service is NOT part of the match: one customer has one open lead whatever they asked about.
 * Each extra lead's channel is recorded on the kept lead ("New request from the same customer via …", timeline + activity table). A lead with
 * an installment plan, a sale value or a running cover is not merged automatically — it is listed for a person to decide.
 *
 *   php artisan leads:merge-duplicates --dry-run        # list what would be merged
 *   php artisan leads:merge-duplicates                  # merge   (--company=3 for one company)
 */
class MergeDuplicateLeads extends Command
{
    protected $signature = 'leads:merge-duplicates {--company= : only this company id} {--dry-run : show what would be merged, change nothing}';
    protected $description = 'Merge a customer\'s repeated open leads (same number, any source / contact row / category) into the oldest one';

    /** Tables whose lead_id must follow the merged lead. */
    private const LEAD_ID_TABLES = [
        'lead_events', 'lead_activities', 'lead_visits', 'lead_assignments', 'crm_tasks', 'calendar_events', 'lead_scores', 'lead_conversion_events',
        'widget_conversations', 'meta_leads', 'instagram_conversations', 'listing_sales', 'flow_node_hits',
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $closed = Schema::hasTable('companies')
            ? DB::table('companies')->pluck('id')->flatMap(fn ($id) => \App\Modules\Lead\Services\LeadFollowUpService::closedStages((int) $id))->push('enrolled', 'lost')->unique()->values()->all()   // + each company's own won / lost stages
            : ['enrolled', 'lost'];
        // one group per customer: their number in one spelling (a chat id that is not a number: the contact itself)
        $byCustomer = [];
        Lead::query()
            ->when($this->option('company'), fn ($q, $c) => $q->where('company_id', (int) $c))
            ->whereNotIn('stage', $closed)->whereNotNull('contact_id')->with('contact:id,phone,wa_id')->orderBy('id')
            ->chunkById(1000, function ($chunk) use (&$byCustomer) {
                foreach ($chunk as $l) { $byCustomer[$this->customerKey($l)][] = (int) $l->id; }
            });
        $groups = collect($byCustomer)->filter(fn ($ids) => count($ids) > 1)->map(fn ($ids, $key) => (object) ['key' => $key, 'ids' => $ids, 'n' => count($ids)])->values();

        $merged = 0;
        foreach ($groups as $g) {
            $leads = Lead::whereIn('id', $g->ids)->orderBy('id')->get()
                ->reject(fn ($l) => in_array($l->stage, \App\Modules\Lead\Services\LeadFollowUpService::closedStages((int) $l->company_id), true))->values();
            if ($leads->count() < 2) { continue; }
            $keep = $leads->shift();
            $leads = $leads->filter(function ($dup) {   // money, a sale or a running cover on it: a person decides, not a script
                $why = $this->blocked($dup);
                if ($why) { $this->warn("   lead #{$dup->id} left alone — {$why}"); }
                return ! $why;
            })->values();
            if ($leads->isEmpty()) { continue; }
            $this->line(($dry ? '[dry-run] ' : '') . "customer {$g->key} (company {$keep->company_id}): keep lead #{$keep->id} [" . ($keep->source ?: '—') . '], join ' . $leads->map(fn ($d) => "#{$d->id} [" . ($d->source ?: '—') . ']')->implode(', '));
            if ($dry) { $merged += $leads->count(); continue; }

            DB::transaction(function () use ($keep, $leads) {
                foreach ($leads as $dup) {
                    foreach (self::LEAD_ID_TABLES as $table) {
                        if (Schema::hasTable($table) && Schema::hasColumn($table, 'lead_id')) {
                            DB::table($table)->where('lead_id', $dup->id)->update(['lead_id' => $keep->id]);
                        }
                    }
                    $patch = [];
                    if (!$keep->assigned_to && $dup->assigned_to) { $patch['assigned_to'] = $dup->assigned_to; $patch['assigned_at'] = $dup->assigned_at; }
                    if (!$keep->source && $dup->source) { $patch['source'] = $dup->source; }
                    $this->carryCategories($keep, $dup);
                    if (!$keep->contact_id && $dup->contact_id) { $patch['contact_id'] = $dup->contact_id; }
                    if (filled($dup->notes)) { $patch['notes'] = trim(($keep->notes ? $keep->notes . "\n" : '') . "[merged from lead #{$dup->id}] " . $dup->notes); }
                    if ($patch) { $keep->forceFill($patch)->save(); }
                    LeadEvent::create(['lead_id' => $keep->id, 'company_id' => $keep->company_id, 'user_id' => null, 'event' => 'lead_merged',
                        'payload' => ['merged_lead_id' => $dup->id, 'stage' => $dup->stage, 'created_at' => $dup->created_at?->toDateTimeString()]]);
                    \App\Services\OpenLeadResolver::noteRepeat($keep->fresh(), (string) ($dup->source ?: 'unknown'), ['origin' => $dup->origin_label, 'note' => 'merged from lead #' . $dup->id]);   // its channel stays on the kept lead's activities
                    if (Schema::hasColumn('leads', 'delete_reason')) { $dup->forceFill(['delete_reason' => "Merged into lead #{$keep->id}"])->save(); }
                    $dup->delete();   // soft delete
                }
            });
            $merged += $leads->count();
        }

        $this->info(($dry ? 'Would merge ' : 'Merged ') . "{$merged} repeated lead(s) across {$groups->count()} customer(s).");
        return self::SUCCESS;
    }

    /** company + number in one spelling; a contact without a real number (a chat privacy id) is its own customer. */
    private function customerKey(Lead $l): string
    {
        $c = $l->contact;
        if ($c && \App\Models\Contact::isRealPhone((string) $c->phone, $c->wa_id)) { return $l->company_id . '|' . \App\Support\Phone::normalize((string) $c->phone); }

        return $l->company_id . '|contact-' . $l->contact_id;
    }

    /** The extra lead's categories stay with the customer: added to the kept lead (a lead may carry several). */
    private function carryCategories(Lead $keep, Lead $dup): void
    {
        try {
            $have = array_map('mb_strtolower', $keep->categoryNames());
            foreach ($dup->categoryNames() as $name) {
                if (in_array(mb_strtolower($name), $have, true)) { continue; }
                if (!$keep->category) { $keep->forceFill(['category' => $name])->save(); }
                elseif (Lead::linksAvailable()) { \App\Models\LeadCategoryLink::firstOrCreate(['company_id' => $keep->company_id, 'lead_id' => $keep->id, 'name' => $name]); }
                $have[] = mb_strtolower($name);
            }
        } catch (\Throwable $e) { report($e); }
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
