<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Modules\Lead\Services\LeadFollowUpService;
use App\Services\OpenLeadResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-checks customers who have several leads for the SAME product / service where one is already Enrolled — the "3 leads, 2 converted, 1 still in
 * follow-up" pile-up. A customer is enrolled once per product, so:
 *   · an OPEN lead for a product the customer is already enrolled in is a repeat enquiry — with --fix it is folded into the enrolled lead (its history and
 *     its source move over as "New request from the same customer via …", its follow-ups are cancelled, the extra lead is soft-deleted and restorable);
 *   · a SECOND ENROLLED lead for that product is listed for a person to decide: it carries a sale, incentive and maybe installments, so it is never merged
 *     by a script.
 * Leads with no product cannot be matched — they are counted at the end: set their product (it is required to convert now) and run this again.
 *
 *   php artisan leads:check-repeat-enrolments            # report only
 *   php artisan leads:check-repeat-enrolments --fix      # fold the open repeats into the enrolled lead
 *   php artisan leads:check-repeat-enrolments --company=3
 */
class CheckRepeatEnrolments extends Command
{
    protected $signature = 'leads:check-repeat-enrolments {--fix : fold open repeat leads into the enrolled one (default: report only)} {--company= : limit to one company id}';
    protected $description = 'Find customers with several leads for the same product where one is already enrolled, and fold the open repeats into it';

    private const MOVE = ['lead_activities', 'lead_events', 'lead_visits', 'calendar_events'];

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');
        $groups = 0; $folded = 0; $double = 0; $held = 0; $noProduct = 0;

        foreach (DB::table('companies')->when($this->option('company'), fn ($q) => $q->where('id', (int) $this->option('company')))->pluck('id') as $cid) {
            $closed = LeadFollowUpService::closedStages((int) $cid);
            $noProduct += Lead::where('company_id', $cid)->where('stage', 'enrolled')->whereNull('listing_id')->count();

            $byKey = Lead::where('company_id', $cid)->whereNotNull('contact_id')->whereNotNull('listing_id')->with('assignedTo:id,name')->get()
                ->groupBy(fn ($l) => $l->contact_id . ':' . $l->listing_id)
                ->filter(fn ($g) => $g->count() > 1 && $g->contains('stage', 'enrolled'));

            foreach ($byKey as $leads) {
                $groups++;
                $leads = $leads->sortBy('id')->values();
                $enrolled = $leads->where('stage', 'enrolled')->sortBy([['verified_at', 'desc'], ['id', 'asc']])->values();
                $primary = $enrolled->first();
                $first = $leads->first();
                $name = DB::table('contacts')->where('id', $first->contact_id)->value('name') ?: 'Contact #' . $first->contact_id;
                $item = DB::table('listings')->where('id', $first->listing_id)->value('title') ?: 'product #' . $first->listing_id;
                $this->line("Company #{$cid} · {$name} · {$item}");
                foreach ($leads as $l) {
                    $status = $l->stage === 'enrolled' ? ($l->verified_at ? 'approved' : ($l->verification_rejected_at ? 'rejected' : 'confirmation pending')) : $l->stage;
                    $this->line(sprintf('   #%d %-10s %-12s %-18s %s%s', $l->id, $l->stage, (string) $l->source, $l->assignedTo?->name ?? 'unassigned', $status, $l->sale_value ? " · ₹{$l->sale_value}" : '') . ($l->id === $primary->id ? '   ← kept' : ''));
                }

                foreach ($leads->where('id', '!=', $primary->id) as $dup) {
                    if ($dup->stage === 'enrolled') { $double++; $this->warn("   #{$dup->id} is a second enrolment for the same product — a person must decide (sale / incentive / installments)."); continue; }
                    if (in_array($dup->stage, $closed, true)) { continue; }   // lost etc.: history, leave it
                    if ($why = $this->blocked($dup)) { $held++; $this->warn("   #{$dup->id} left alone — {$why}"); continue; }
                    $folded++;
                    if (! $fix) { $this->line("   #{$dup->id} would be folded into #{$primary->id}."); continue; }
                    DB::transaction(function () use ($primary, $dup) {
                        DB::table('crm_tasks')->where('lead_id', $dup->id)->where('status', 'open')->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Customer already enrolled for this product']);
                        foreach (self::MOVE as $table) {
                            if (Schema::hasTable($table) && Schema::hasColumn($table, 'lead_id')) { DB::table($table)->where('lead_id', $dup->id)->update(['lead_id' => $primary->id]); }
                        }
                        OpenLeadResolver::noteRepeat($primary->fresh(), (string) ($dup->source ?: 'unknown'), ['origin' => $dup->origin_label, 'note' => 'merged from lead #' . $dup->id . ' — customer already enrolled for this product']);
                        if (Schema::hasColumn('leads', 'delete_reason')) { $dup->forceFill(['delete_reason' => "Customer already enrolled (lead #{$primary->id})"])->save(); }
                        $dup->delete();
                    });
                }
            }
        }

        $this->info("{$groups} customer/product group(s) · {$folded} open repeat(s) " . ($fix ? 'folded' : 'would be folded') . " · {$double} second enrolment(s) for a person to decide · {$held} left alone.");
        if ($noProduct) { $this->line("{$noProduct} enrolled lead(s) have no product / service set, so repeats of them cannot be matched — set the product on them, then run this again."); }
        if (! $fix && $folded) { $this->line('Report only — add --fix to fold the open repeats.'); }
        return self::SUCCESS;
    }

    private function blocked(Lead $l): ?string
    {
        if (Schema::hasTable('lead_installment_plans') && DB::table('lead_installment_plans')->where('lead_id', $l->id)->exists()) { return 'it has an installment plan'; }
        if (Schema::hasTable('lead_handovers') && DB::table('lead_handovers')->where('lead_id', $l->id)->where('status', 'active')->exists()) { return 'it is on a running cover'; }
        if ($l->sale_value) { return 'it has a sale value'; }
        return null;
    }
}
