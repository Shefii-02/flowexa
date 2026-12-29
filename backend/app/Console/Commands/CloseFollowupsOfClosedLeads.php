<?php

namespace App\Console\Commands;

use App\Modules\Lead\Services\LeadFollowUpService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cross-checks and fixes follow-ups that still sit on closed leads. A lead is closed when its stage is Enrolled / Lost or a company-defined won / lost stage.
 * Closing a lead closes its follow-ups (the Lead model does it), but leads closed BEFORE that rule, closed by a route that skips model events, or given a
 * follow-up AFTER closing still carry open follow-ups, to-dos and scheduled call-backs — they show as pending / missed. This lists them per staff member and
 * (without --dry-run) cancels them: cancelled, never deleted.
 *
 *   php artisan leads:close-stale-followups --dry-run     # cross-check only: counts per company and staff member
 *   php artisan leads:close-stale-followups --company=1   # one company
 *   php artisan leads:close-stale-followups               # every company
 */
class CloseFollowupsOfClosedLeads extends Command
{
    protected $signature = 'leads:close-stale-followups {--company= : limit to one company id} {--dry-run : show the counts, change nothing}';
    protected $description = 'Cross-check and cancel open follow-ups / to-dos / scheduled call-backs of leads that are already enrolled or lost';

    public function handle(): int
    {
        $companies = DB::table('companies')->when($this->option('company'), fn ($q) => $q->where('id', (int) $this->option('company')))->pluck('id');
        $totalT = 0; $totalE = 0;

        foreach ($companies as $cid) {
            $stages = LeadFollowUpService::closedStages((int) $cid);   // enrolled + lost + the company's own won / lost stages
            $closed = fn () => DB::table('leads')->where('company_id', $cid)->whereIn('stage', $stages)->select('id');
            $tasks = fn () => DB::table('crm_tasks')->where('crm_tasks.company_id', $cid)->where('crm_tasks.status', 'open')->whereIn('crm_tasks.lead_id', $closed());
            $events = fn () => DB::table('calendar_events')->where('company_id', $cid)->where('status', 'scheduled')->whereIn('type', ['followup', 'callback'])->whereIn('lead_id', $closed());

            $t = $tasks()->count(); $e = $events()->count();
            if ($t + $e === 0) { continue; }
            $totalT += $t; $totalE += $e;
            $this->line("Company #{$cid}: {$t} open follow-up(s)/task(s) · {$e} scheduled call-back(s) on closed leads (" . implode(', ', $stages) . ')');

            $rows = $tasks()->leftJoin('users as u', 'u.id', '=', 'crm_tasks.assigned_to')->leftJoin('leads as l', 'l.id', '=', 'crm_tasks.lead_id')
                ->selectRaw("coalesce(u.name, 'Unassigned') as who, l.stage, count(*) as n, min(crm_tasks.due_at) as oldest")->groupBy('who', 'l.stage')->orderByDesc('n')->get();
            $this->table(['Staff', 'Lead stage', 'Open', 'Oldest due'], $rows->map(fn ($r) => [$r->who, $r->stage, $r->n, $r->oldest])->all());

            if (! $this->option('dry-run')) {
                $tasks()->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Lead closed']);
                $events()->update(['status' => 'cancelled']);
            }
        }

        $this->info("Open tasks / follow-ups / to-dos on closed leads: {$totalT} · scheduled call-backs: {$totalE}");
        $this->line($this->option('dry-run') ? 'Dry run — nothing changed.' : ($totalT + $totalE ? 'Done — they are now cancelled.' : 'Nothing to fix.'));
        return self::SUCCESS;
    }
}
