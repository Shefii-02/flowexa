<?php

namespace App\Console\Commands;

use App\Models\LeadAssignment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * An unassigned lead that nobody could take used to get a NEW pending assignment row on every auto-assign sweep, so a few dozen leads piled up thousands of rows.
 * The sweep no longer does that. This closes the old pile: for each lead, every staff-less pending / notified row except its newest becomes "dropped" — nothing
 * is deleted, and a row that reached a person is never touched.
 *
 *   php artisan leads:prune-stale-assignments            # report only: leads and rows affected
 *   php artisan leads:prune-stale-assignments --apply    # close them (--company=3 for one company)
 */
class PruneStaleAssignments extends Command
{
    protected $signature = 'leads:prune-stale-assignments {--apply : close the stale rows (default: report only)} {--company= : limit to one company id}';
    protected $description = 'Close the piled-up staff-less pending assignment rows of leads nobody could take';

    public function handle(): int
    {
        $base = fn () => LeadAssignment::query()->whereNull('staff_id')->whereIn('status', ['pending', 'notified'])->whereNotNull('lead_id')
            ->when($this->option('company'), fn ($q) => $q->where('company_id', (int) $this->option('company')));
        $newest = $base()->select('lead_id', DB::raw('MAX(id) as keep_id'))->groupBy('lead_id')->pluck('keep_id', 'lead_id');
        $stale = fn () => $base()->whereNotIn('id', $newest->values());
        $rows = $stale()->count();
        $leads = $stale()->distinct('lead_id')->count('lead_id');
        $this->info("{$rows} stale pending row(s) across {$leads} lead(s) (the newest per lead is kept).");
        if (! $this->option('apply')) { if ($rows) { $this->line('Report only — add --apply to close them.'); } return self::SUCCESS; }
        $closed = 0;
        $stale()->orderBy('id')->chunkById(1000, function ($chunk) use (&$closed) { $closed += LeadAssignment::whereIn('id', $chunk->pluck('id'))->update(['status' => 'dropped']); });
        $this->info("{$closed} row(s) closed.");
        return self::SUCCESS;
    }
}
