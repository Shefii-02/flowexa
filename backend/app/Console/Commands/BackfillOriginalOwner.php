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
 */
class BackfillOriginalOwner extends Command
{
    protected $signature = 'leads:backfill-original-owner {--apply : write the original owners (default: report only)} {--company= : limit to one company id}';
    protected $description = 'Fill in the original owner of older leads from their move history';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $total = 0; $moved = 0; $set = 0;
        Lead::query()->whereNull('original_owner_id')->whereNotNull('assigned_to')->when($this->option('company'), fn ($q) => $q->where('company_id', (int) $this->option('company')))
            ->chunkById(200, function ($leads) use ($apply, &$total, &$moved, &$set) {
                foreach ($leads as $lead) {
                    $total++;
                    $id = $lead->resolveOriginalOwnerId();
                    if (! $id) { continue; }
                    if ($id !== (int) $lead->assigned_to) { $moved++; }   // it has been moved off its first owner: this is who "Back to original owner" will return it to
                    if ($apply) { $lead->forceFill(['original_owner_id' => $id])->save(); $set++; }
                }
            });
        $this->info("{$total} lead(s) without an original owner · {$moved} of them are no longer with the person they first came from." . ($apply ? " {$set} written." : ''));
        if (! $apply && $total) { $this->line('Report only — add --apply to write them.'); }
        return self::SUCCESS;
    }
}
