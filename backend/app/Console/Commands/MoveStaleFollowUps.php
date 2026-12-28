<?php

namespace App\Console\Commands;

use App\Models\CrmTask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Open follow-ups that still sit with someone who no longer holds the lead (it was transferred, switched or reassigned before follow-ups moved with it)
 * stay in that person's My Day as overdue. This moves them to whoever holds the lead now. Dry run unless --apply. A follow-up handed to a running cover
 * (the lead stays with its owner) is left alone.
 */
class MoveStaleFollowUps extends Command
{
    protected $signature = 'leads:move-stale-followups {--apply : actually move them (default: only list)} {--company= : one company id}';
    protected $description = "Move open follow-ups to the lead's current holder when they are still with a previous one";

    public function handle(): int
    {
        $rows = DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')
            ->where('t.type', 'followup')->where('t.status', 'open')->whereNotNull('t.assigned_to')->whereNotNull('l.assigned_to')->whereNull('l.deleted_at')
            ->whereColumn('t.assigned_to', '!=', 'l.assigned_to')
            ->when($this->option('company'), fn ($q) => $q->where('t.company_id', (int) $this->option('company')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('lead_handovers as h')->whereColumn('h.lead_id', 't.lead_id')->where('h.status', 'active')->whereColumn('h.to_user_id', 't.assigned_to'))   // a running cover keeps its tasks
            ->get(['t.id', 't.lead_id', 't.assigned_to as from_user', 'l.assigned_to as to_user']);

        $this->info($rows->count() . ' stale follow-up(s) found.');
        if (! $this->option('apply')) { $this->line('Dry run — add --apply to move them.'); return self::SUCCESS; }

        foreach ($rows as $r) {
            CrmTask::whereKey($r->id)->update(['assigned_to' => $r->to_user]);
            $linked = CrmTask::whereKey($r->id)->value('synced_task_id');
            if ($linked) { CrmTask::whereKey($linked)->update(['assigned_to' => $r->to_user]); }
        }
        $this->info('Moved.');
        return self::SUCCESS;
    }
}
