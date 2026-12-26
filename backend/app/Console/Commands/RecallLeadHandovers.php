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
        return self::SUCCESS;
    }
}
