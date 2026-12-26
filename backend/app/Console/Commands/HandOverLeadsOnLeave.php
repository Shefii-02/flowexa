<?php

namespace App\Console\Commands;

use App\Modules\Hr\Models\HrSetting;
use App\Services\LeadAssignment\LeadHandoverService;
use Illuminate\Console\Command;

/** For companies that turned on "hand over leads on leave": people on approved leave today give their open leads to colleagues. */
class HandOverLeadsOnLeave extends Command
{
    protected $signature = 'leads:handover-on-leave';
    protected $description = 'Re-assign the open leads of staff who are on approved leave today';

    public function handle(LeadHandoverService $svc): int
    {
        foreach (HrSetting::where('auto_handover_on_leave', true)->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->get() as $settings) {
            $cid = (int) $settings->company_id;
            foreach ($svc->onLeaveToday($cid) as $uid) {
                if (app(\App\Modules\Lead\Services\LeadHandoverService::class)->coverIfConfigured($cid, $uid, null)) { continue; }   // covered temporarily by the company's rule
                $r = $svc->handOver($cid, $uid, 'on leave');
                if ($r['moved'] || $r['left']) { $this->info("company {$cid} user {$uid}: moved {$r['moved']}, left {$r['left']}"); }
            }
        }
        return self::SUCCESS;
    }
}
