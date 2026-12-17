<?php

namespace App\Modules\Hr\Support;

use App\Modules\Accounts\Models\AccPayrollRun;
use App\Modules\Hr\Models\HrPayrollRun;

/**
 * A company has TWO payroll records for the same month: the HR payroll run (draft, released, payslips) and the Accounts payroll run (draft, posted,
 * paid, booked through vouchers). They are separate on purpose, but each side used to say nothing about the other, so a month could read "Paid" in one
 * place and "draft" in the other. This gives each screen the other side's status for the same month, so a disagreement is shown and explained.
 */
class PayrollCrossStatus
{
    /** @param string[] $periods "YYYY-MM" @return array<string,array{id:int,status:string,paid_on:?string,net:float}> the Accounts run of each month */
    public static function accounts(int $companyId, array $periods): array
    {
        if (!$periods) { return []; }
        try {
            return AccPayrollRun::where('company_id', $companyId)->whereIn('period', $periods)->get(['id', 'period', 'status', 'paid_on', 'total_net'])
                ->mapWithKeys(fn ($r) => [$r->period => ['id' => (int) $r->id, 'status' => (string) $r->status, 'paid_on' => $r->paid_on?->toDateString(), 'net' => round((float) $r->total_net, 2)]])->all();
        } catch (\Throwable) {
            return [];   // the Accounts tables are not there for this company: nothing to compare
        }
    }

    /** @param string[] $periods @return array<string,array{id:int,status:string,released_at:?string,net:?float,items:int}> the main (an HR run with no pay lines has items 0: an empty draft is nothing to release) (not supplementary) HR run of each month */
    public static function hr(int $companyId, array $periods): array
    {
        if (!$periods) { return []; }
        try {
            return HrPayrollRun::where('company_id', $companyId)->whereIn('period', $periods)->where('seq', 0)->withCount('items')->get()
                ->mapWithKeys(fn ($r) => [$r->period => ['id' => (int) $r->id, 'status' => (string) $r->status, 'released_at' => $r->released_at?->toIso8601String(), 'net' => isset($r->totals['net_pay']) ? round((float) $r->totals['net_pay'], 2) : null, 'items' => (int) $r->items_count]])->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
