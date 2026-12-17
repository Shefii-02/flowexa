<?php

namespace App\Modules\Hr\Support;

use App\Modules\Accounts\Models\AccPayrollLine;
use App\Modules\Accounts\Models\AccPayrollRun;
use App\Modules\Hr\Models\HrPayrollRun;

/**
 * Lines the HR payroll of a month up against the Accounts payroll of the same month, person by person, and says WHICH PART differs (wages, incentive /
 * commission, overtime, reimbursements and other extras, deductions). The two are computed separately, so their net pay can differ; this is what lets
 * someone see why before releasing payslips. Read-only: it changes nothing.
 */
class PayrollCompare
{
    /** @return array{period:string, accounts_status:?string, hr_net:float, accounts_net:float, difference:float, rows:array<int,array<string,mixed>>} */
    public static function forRun(HrPayrollRun $run): array
    {
        $acc = AccPayrollRun::where('company_id', $run->company_id)->where('period', $run->period)->first();
        $items = $run->items()->with('user:id,name')->get()->keyBy('user_id');
        $lines = $acc ? AccPayrollLine::where('run_id', $acc->id)->with('employee:id,user_id,name')->get() : collect();
        $byUser = $lines->filter(fn ($l) => $l->employee?->user_id)->keyBy(fn ($l) => (int) $l->employee->user_id);
        $r2 = fn ($v) => round((float) $v, 2);

        $rows = [];
        foreach ($items->keys()->merge($byUser->keys())->unique() as $uid) {
            $hr = $items->get($uid);
            $ac = $byUser->get($uid);
            $hrNet = $hr ? $r2($hr->net_pay) : null;
            $accNet = $ac ? $r2($ac->net) : null;
            $parts = [];
            if ($hr && $ac) {
                $extras = $r2(collect((array) $hr->adjustments)->sum(fn ($a) => (float) ($a['amount'] ?? 0)));
                $accDeduct = $r2($ac->other_deductions + $ac->pf_employee + $ac->esi_employee + $ac->professional_tax + $ac->tds + $ac->advance_recovery);
                $candidates = [
                    ['label' => 'Wages (basic + allowances, after unpaid days)', 'hr' => $r2($hr->base_pay), 'accounts' => $r2($ac->basic + $ac->allowance - $ac->unpaid_deduction)],
                    ['label' => 'Incentive / commission', 'hr' => $r2($hr->incentive_pay), 'accounts' => $r2($ac->commission)],
                    ['label' => 'Overtime', 'hr' => $r2($hr->overtime_pay), 'accounts' => 0.0],
                    ['label' => 'Leave encashment, reimbursements, arrears (HR extras)', 'hr' => $extras, 'accounts' => 0.0],
                    ['label' => 'Deductions (late penalty, PF, ESI, tax, loans / advances)', 'hr' => -$r2($hr->deductions), 'accounts' => -$accDeduct],
                ];
                foreach ($candidates as $c) {
                    $d = $r2($c['hr'] - $c['accounts']);
                    if (abs($d) >= 0.5) { $parts[] = $c + ['difference' => $d]; }
                }
                $explained = $r2(array_sum(array_column($parts, 'difference')));
                $left = $r2(($hrNet - $accNet) - $explained);
                if (abs($left) >= 0.5) { $parts[] = ['label' => 'Other (the two records add this up differently)', 'hr' => null, 'accounts' => null, 'difference' => $left]; }
            }
            $rows[] = [
                'user_id' => (int) $uid,
                'name' => $hr?->user?->name ?? $ac?->employee?->name ?? ('#' . $uid),
                'hr_net' => $hrNet, 'accounts_net' => $accNet,
                'difference' => $r2(($hrNet ?? 0) - ($accNet ?? 0)),
                'status' => !$hr ? 'only_in_accounts' : (!$ac ? 'only_in_hr' : (abs(($hrNet ?? 0) - ($accNet ?? 0)) < 0.5 ? 'same' : 'differs')),
                'parts' => $parts,
            ];
        }
        usort($rows, fn ($a, $b) => abs($b['difference']) <=> abs($a['difference']));

        $hrTotal = $r2($items->sum('net_pay'));
        $accTotal = $r2($lines->sum('net'));

        return ['period' => $run->period, 'accounts_status' => $acc?->status, 'hr_net' => $hrTotal, 'accounts_net' => $accTotal, 'difference' => $r2($hrTotal - $accTotal), 'rows' => $rows];
    }
}
