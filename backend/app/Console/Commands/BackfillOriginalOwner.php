<?php

namespace App\Console\Commands;

use App\Models\Lead;
use Illuminate\Console\Command;

/**
 * Older leads that were moved BEFORE the original owner was recorded have none, so "Back to original owner" could not work on them. This works it out from
 * each lead's history — the person it first came FROM in its earliest move (or, when that move gave it its first owner, the person it went to), else whoever
 * holds it now — and writes it on the lead. A lead that already has an original owner is never changed.
 *
 *   php artisan leads:backfill-original-owner            # report only: how many, and how many would differ from today's holder
 *   php artisan leads:backfill-original-owner --apply    # write them
 *   php artisan leads:backfill-original-owner --company=3 --apply
 *   php artisan leads:backfill-original-owner --repair   # also lists leads whose stored original owner contradicts their history (add --apply to correct them)
 */
class BackfillOriginalOwner extends Command
{
    protected $signature = 'leads:backfill-original-owner {--apply : write the original owners (default: report only)} {--repair : ALSO correct leads whose stored original owner disagrees with their history (the first person it was given to)} {--company= : limit to one company id}';
    protected $description = 'Fill in the original owner of older leads from their move history';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $total = 0; $moved = 0; $set = 0;
        $repair = (bool) $this->option('repair'); $wrong = 0;
        Lead::query()->whereNotNull('assigned_to')->when(! $repair, fn ($q) => $q->whereNull('original_owner_id'))->when($this->option('company'), fn ($q) => $q->where('company_id', (int) $this->option('company')))
            ->chunkById(200, function ($leads) use ($apply, $repair, &$total, &$moved, &$set, &$wrong) {
                foreach ($leads as $lead) {
                    if ($lead->original_owner_id) {   // --repair: only when the history clearly names someone else
                        $h = $lead->resolveOriginalOwnerId(true);
                        if ($h && $h !== (int) $lead->original_owner_id) {
                            $wrong++;
                            $this->line("   lead #{$lead->id}: stored original owner #{$lead->original_owner_id}, history says #{$h}");
                            if ($apply) { $lead->forceFill(['original_owner_id' => $h])->save(); $set++; }
                        }
                        continue;
                    }
                    $total++;
                    $id = $lead->resolveOriginalOwnerId();
                    if (! $id) { continue; }
                    if ($id !== (int) $lead->assigned_to) { $moved++; }   // it has been moved off its first owner: this is who "Back to original owner" will return it to
                    if ($apply) { $lead->forceFill(['original_owner_id' => $id])->save(); $set++; }
                }
            });
        $this->info("{$total} lead(s) without an original owner · {$moved} of them are no longer with the person they first came from." . ($repair ? " {$wrong} stored owner(s) contradict the history." : '') . ($apply ? " {$set} written." : ''));
        if (! $apply && ($total || $wrong)) { $this->line('Report only — add --apply to write them.'); }
        return self::SUCCESS;
    }
}
