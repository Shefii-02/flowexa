<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Modules\Lead\Services\LeadAttendSweeper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Assignment rules → "Not attended": takes new / transferred / missed leads back from staff who did not pick them up, per each company's own switches and times. */
class SweepNotAttendedLeads extends Command
{
    protected $signature   = 'leads:sweep-not-attended';
    protected $description = 'Unassign or reassign leads their staff did not attend within the company’s set time';

    public function handle(LeadAttendSweeper $sweeper): int
    {
        if (!Schema::hasTable('lead_attend_rules')) { return self::SUCCESS; }
        $total = 0;
        foreach (DB::table('lead_attend_rules')->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->pluck('company_id') as $cid) {
            if (!($company = Company::find($cid))) { continue; }
            try { $total += array_sum($sweeper->run($company)); }
            catch (\Throwable $e) { Log::warning('leads:sweep-not-attended failed', ['company_id' => $cid, 'error' => $e->getMessage()]); }
        }
        $this->info("Moved {$total} lead(s).");
        return self::SUCCESS;
    }
}
