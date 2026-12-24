<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Leads that were enrolled / lost BEFORE closing a lead started closing its follow-ups still carry open follow-ups, to-dos and scheduled
 * call-backs (they show as pending / missed). This closes them the same way the Lead model does now: cancelled, never deleted.
 *
 *   php artisan leads:close-stale-followups --dry-run     # only count
 *   php artisan leads:close-stale-followups --company=1   # one company
 *   php artisan leads:close-stale-followups               # every company
 */
class CloseFollowupsOfClosedLeads extends Command
{
    protected $signature = 'leads:close-stale-followups {--company= : limit to one company id} {--dry-run : show the counts, change nothing}';
    protected $description = 'Cancel open follow-ups / to-dos / scheduled call-backs of leads that are already enrolled or lost';

    public function handle(): int
    {
        $company = $this->option('company') ? (int) $this->option('company') : null;
        $closed = fn () => DB::table('leads')->whereIn('stage', ['enrolled', 'lost'])->when($company, fn ($q) => $q->where('company_id', $company))->select('id');

        $tasks = fn () => DB::table('crm_tasks')->where('status', 'open')->whereIn('lead_id', $closed());
        $events = fn () => DB::table('calendar_events')->where('status', 'scheduled')->whereIn('type', ['followup', 'callback'])->whereIn('lead_id', $closed());

        $t = $tasks()->count(); $e = $events()->count();
        $this->info("Open tasks / follow-ups / to-dos on closed leads: {$t} · scheduled call-backs: {$e}");
        if ($this->option('dry-run')) { $this->line('Dry run — nothing changed.'); return self::SUCCESS; }

        $tasks()->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Lead closed']);
        $events()->update(['status' => 'cancelled']);
        $this->info('Done — they are now cancelled.');
        return self::SUCCESS;
    }
}
