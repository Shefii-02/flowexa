<?php

namespace App\Console\Commands;

use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Console\Command;

class RecallLeadHandovers extends Command
{
    protected $signature   = 'leads:recall-handovers {--all : recall every cover that has ended, even for companies set to manual recall}';
    protected $description = 'Hand temporary lead cover back to the original owner once its end date has passed';

    public function handle(LeadHandoverService $handovers): int
    {
        $n = $handovers->recallDue((bool) $this->option('all'));
        $this->info("{$n} cover(s) handed back.");
        $on = 0;
        foreach (\App\Modules\Lead\Models\LeadHandover::where('status', 'active')->where('type', 'temporary')->distinct()->pluck('company_id') as $cid) { $on += $handovers->handOnUnavailableCovers((int) $cid); }   // a cover who is on leave too: hand on
        if ($on) { $this->info("{$on} cover(s) handed on."); }
        return self::SUCCESS;
    }
}
