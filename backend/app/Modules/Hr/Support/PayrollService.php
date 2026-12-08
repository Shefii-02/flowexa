<?php

namespace App\Modules\Hr\Support;

use App\Models\CompanyHoliday;
use App\Models\CompanyWorkingHour;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Hr\Models\HrLeaveEncashment;
use App\Modules\Hr\Models\HrLeaveRequest;
use App\Modules\Hr\Models\HrPayrollItem;
use App\Modules\Hr\Models\HrPayrollRun;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use Illuminate\Support\Carbon;

/**
 * Builds a monthly payroll run: pulls attendance, leave and incentives for the
 * period and computes each staff member's pay. Every number is stored so an
 * admin can see how it was derived and override individual lines.
 */
class PayrollService
{
    public function generate(int $companyId, string $period, ?int $generatedBy = null): HrPayrollRun
    {
        $month = Carbon::createFromFormat('Y-m', $period)->startOfMonth();
        $end   = $month->copy()->endOfMonth();
        $settings = HrSetting::forCompany($companyId);

        $run = HrPayrollRun::firstOrCreate(
            ['company_id' => $companyId, 'period' => $period],
            ['status' => 'draft', 'generated_by' => $generatedBy],
        );

        if ($run->isReleased()) {
            return $run->load('items.user:id,name,department');
        }

        // a re-generate rebuilds the draft from attendance, but must not throw away what a person typed in: remember each line's
        // allowances, adjustments, note and hand-set amounts, and put them back on the rebuilt line
        $kept = $run->items()->get()->keyBy('user_id');
        HrIncentive::whereIn('payroll_item_id', $kept->pluck('id'))->update(['payroll_item_id' => null]);   // free the incentives this draft held, so the rebuild (and any rolled-forward ones) pick them up again
        HrLeaveEncashment::whereIn('payroll_item_id', $kept->pluck('id'))->where('status', 'approved')->update(['payroll_item_id' => null]);   // same for approved leave encashments
        $run->items()->delete();

        foreach (HrStaffProfile::where('company_id', $companyId)->where('is_active', true)->with('user:id,name,department,created_at')->get() as $profile) {
            // someone who joined mid-month is not marked absent for the days before their account existed
            $from = $profile->user?->created_at && $profile->user->created_at->greaterThan($month) ? $profile->user->created_at->copy()->startOfDay() : $month;
            $workingDaysElapsed = $this->workingDaysElapsed($companyId, $from, $end, $settings);
            $attrs = $this->computeItem($profile, $month, $end, $settings, $workingDaysElapsed, $run->id);
            $item = $run->items()->create($attrs);
            if ($old = $kept->get($profile->user_id)) {
                $overrides = (array) ($old->computed['overrides'] ?? []);
                $manualAdj = array_values(array_filter((array) $old->adjustments, fn ($a) => ($a['source'] ?? null) !== 'encashment'));   // typed-in lines stay; encashment lines are rebuilt below
                $item->fill(array_filter(['allowances' => $old->allowances, 'note' => $old->note], fn ($v) => $v !== null && $v !== []) + []);
                $item->adjustments = array_merge($manualAdj, (array) ($attrs['adjustments'] ?? []));
                foreach ($overrides as $field => $value) { $item->{$field} = $value; }
                $item->computed = array_merge($item->computed ?? [], $overrides ? ['overrides' => $overrides] : []);
                $item->recompute();
                $item->save();
            }

            if ($encIds = $attrs['computed']['encashment_ids'] ?? []) {
                HrLeaveEncashment::whereIn('id', $encIds)->update(['payroll_item_id' => $item->id]);
            }

            // Attach the month's incentives to this pay line so "release" can pay them.
            $ids = $attrs['computed']['incentive_ids'] ?? [];
            if ($ids) {
                HrIncentive::whereIn('id', $ids)->update(['payroll_item_id' => $item->id, 'status' => 'approved']);
            }
        }

        $run->update(['totals' => $this->totals($run)]);

        return $run->fresh()->load('items.user:id,name,department');
    }

    public function release(HrPayrollRun $run, ?int $releasedBy = null): HrPayrollRun
    {
        $run->update(['status' => 'released', 'released_by' => $releasedBy, 'released_at' => now()]);

        // Freeze the incentives that fed this run.
        HrIncentive::whereIn('payroll_item_id', $run->items()->pluck('id'))->update(['status' => 'paid']);
        HrLeaveEncashment::whereIn('payroll_item_id', $run->items()->pluck('id'))->update(['status' => 'paid']);

        $this->accountingNote = $this->postToAccounts($run, $releasedBy);

        return $run->fresh()->load('items.user:id,name,department');
    }

    /** What happened to the accounting entry on the last release() — shown to the person who released ("booked as JV-0042", or why it was not). */
    public ?string $accountingNote = null;

    /**
     * Books a released run in Accounts when the company has turned that on (HR settings → "Post payroll to Accounts"):
     * Dr Salaries & Wages / Commission, Cr Salary Payable (net pay) and Payroll Deductions Payable (deductions). Never blocks the release — a problem
     * (closed period, the same month already booked through Accounts payroll …) is reported instead.
     */
    private function postToAccounts(HrPayrollRun $run, ?int $by): ?string
    {
        if (!HrSetting::forCompany((int) $run->company_id)->post_payroll_to_accounts) { return null; }
        $cid = (int) $run->company_id;
        if (\App\Modules\Accounts\Models\AccPayrollRun::where('company_id', $cid)->where('period', $run->period)->whereIn('status', ['posted', 'paid'])->exists()) {
            return 'Not booked in Accounts: the Accounts payroll for ' . $run->period . ' is already posted, so booking this too would count the salaries twice.';
        }
        $items = $run->items()->get();
        $gross = round($items->sum('gross_pay'), 2); $incentive = round($items->sum('incentive_pay'), 2); $net = round($items->sum('net_pay'), 2);
        $deductions = round($gross - $net, 2);
        if ($gross <= 0) { return null; }

        try {
            $acc = app(\App\Modules\Accounts\Support\AccountsService::class);
            $acc->seedDefaults($cid);
            $end = Carbon::createFromFormat('Y-m', $run->period)->endOfMonth()->startOfDay();
            $date = $end->gt(today()) ? today() : $end;
            $entries = [];
            foreach ([['salaries', round($gross - $incentive, 2), 'debit'], ['commission', $incentive, 'debit'], ['salary_payable', $net, 'credit'], ['payroll_deductions', $deductions, 'credit']] as [$key, $amt, $side]) {
                if ($amt > 0) { $entries[] = ['ledger_id' => $acc->sys($cid, $key), $side => $amt]; }
            }
            $v = $acc->saveVoucher($cid, $by, ['type' => 'journal', 'date' => $date->toDateString(), 'sub_type' => 'adjusting', 'source_type' => 'hr_payroll', 'source_id' => $run->id,
                'entries' => $entries, 'narration' => 'HR payroll for ' . $end->format('F Y')]);
            $run->update(['accounting_voucher_id' => $v->id]);
            return "Booked in Accounts as {$v->number}.";
        } catch (\Throwable $e) {
            return 'Released, but not booked in Accounts: ' . ($e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage());
        }
    }

    /** Takes the accounting entry back when a released run is reopened (the run goes back to draft, so what it booked must go too). */
    public function removeAccountingEntry(HrPayrollRun $run): void
    {
        if (!$run->accounting_voucher_id) { return; }
        $cid = (int) $run->company_id;
        $v = \App\Modules\Accounts\Models\AccVoucher::where('company_id', $cid)->find($run->accounting_voucher_id);
        if ($v) { app(\App\Modules\Accounts\Support\AccountsService::class)->deleteVoucher($cid, $v); }
        $run->update(['accounting_voucher_id' => null]);
    }

    /** @return array<string, mixed> */
    private function computeItem(HrStaffProfile $profile, Carbon $month, Carbon $end, HrSetting $settings, int $workingDaysElapsed, int $runId): array
    {
        $companyId = $profile->company_id;
        $userId = $profile->user_id;

        $att = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereBetween('work_date', [$month, $end])->get();

        $present   = $att->where('status', 'present')->count();
        $lateDays  = $att->where('late_minutes', '>', 0)->count();
        $worked    = app(AttendanceService::class)->workedHours($att);   // a day with a clock-in and no clock-out is estimated, not 0
        $otHours   = round($att->where('overtime_status', 'approved')->sum('overtime_minutes') / 60, 2);

        // Leave days for the month, split paid / unpaid by leave type.
        $leaves = HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)
            ->where('status', 'approved')
            ->where('start_date', '<=', $end)->where('end_date', '>=', $month)
            ->with('leaveType:id,is_paid')->get();

        $paidLeave = 0.0;
        $unpaidLeave = 0.0;
        foreach ($leaves as $lv) {
            $days = $this->leaveDaysInMonth($lv, $month, $end);
            $lv->leaveType?->is_paid ? $paidLeave += $days : $unpaidLeave += $days;
        }

        $absent = app(AttendanceService::class)->absentDays($companyId, $userId, $month, $end);   // the same count every attendance screen shows

        $wd = max(1, $settings->payroll_working_days);
        // The salary that applies IN THIS MONTH (a raise that starts next month does not change this month's payroll).
        $sal = app(StaffCompensation::class)->salaryFor($profile, $month);
        $monthlySalary = $sal['monthly_salary'];
        $dayRate = $monthlySalary ? round($monthlySalary / $wd, 2) : null;
        $hourRate = $sal['hourly_rate'] ?? ($dayRate ? round($dayRate / 8, 2) : null);

        $basePay = $monthlySalary !== null
            ? (float) $monthlySalary
            : round($worked * ($hourRate ?? 0), 2);

        $otPay = $hourRate !== null ? round($otHours * $hourRate * $settings->overtime_multiplier, 2) : 0.0;

        // Incentives earned in the month → attach to this item.
        // Incentives earned in the month — plus any earned EARLIER that no payroll has picked up yet. An incentive logged after its month's payroll
        // was released (a late sale, an installment) is not lost: nothing paid it, so it rolls forward into this month's payroll.
        $incentives = HrIncentive::where('company_id', $companyId)->where('user_id', $userId)
            ->where(fn ($q) => $q->whereBetween('earned_on', [$month, $end])
                ->orWhere(fn ($late) => $late->where('earned_on', '<', $month)->whereNull('payroll_item_id')))
            ->whereIn('status', ['pending', 'approved'])
            ->get();
        $incentivePay = round($incentives->sum('amount'), 2);

        $deductions = round($lateDays * (float) $settings->late_penalty_amount, 2);
        if ($settings->deduct_unpaid_leave && $dayRate) {
            $deductions += round($unpaidLeave * $dayRate, 2);
        }
        if ($settings->deduct_absent_days && $dayRate) {
            $deductions += round($absent * $dayRate, 2);
        }
        // hourly staff already lose absent/leave pay via worked hours
        if ($monthlySalary === null) {
            $deductions = round($lateDays * (float) $settings->late_penalty_amount, 2);
        }

        // approved leave encashments not yet paid out: a "Leave encashment" line on this month's pay
        $encashments = HrLeaveEncashment::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')->whereNull('payroll_item_id')->get();
        $encashLines = $encashments->map(fn ($e) => ['label' => 'Leave encashment (' . rtrim(rtrim(number_format($e->days, 1), '0'), '.') . ' days)', 'amount' => (float) $e->amount, 'source' => 'encashment'])->values()->all();
        $encashTotal = round($encashments->sum('amount'), 2);

        $gross = round($basePay + $otPay + $incentivePay + $encashTotal, 2);
        $net   = round($gross - $deductions, 2);

        return [
            'company_id'        => $companyId,
            'user_id'           => $userId,
            'present_days'      => $present,
            'paid_leave_days'   => $paidLeave,
            'unpaid_leave_days' => $unpaidLeave,
            'absent_days'       => $absent,
            'late_days'         => $lateDays,
            'worked_hours'      => $worked,
            'overtime_hours'    => $otHours,
            'base_pay'          => $basePay,
            'overtime_pay'      => $otPay,
            'incentive_pay'     => $incentivePay,
            'allowances'        => 0,
            'deductions'        => $deductions,
            'gross_pay'         => $gross,
            'net_pay'           => $net,
            'adjustments'       => $encashLines,
            'computed'          => [
                'working_days_elapsed' => $workingDaysElapsed,
                'day_rate'             => $dayRate,
                'hour_rate'            => $hourRate,
                'incentive_ids'        => $incentives->pluck('id')->all(),
                'encashment_ids'       => $encashments->pluck('id')->all(),
                'carried_incentive'    => round($incentives->filter(fn ($i) => $i->earned_on->lt($month))->sum('amount'), 2),   // earned in an earlier month, paid now
                'late_penalty_each'    => (float) $settings->late_penalty_amount,
            ],
            'status'            => 'draft',
        ];
    }

    private function workingDaysElapsed(int $companyId, Carbon $month, Carbon $end, HrSetting $settings): int
    {
        $openWeekdays = CompanyWorkingHour::where('company_id', $companyId)->where('is_open', true)->pluck('weekday')->all();
        if (empty($openWeekdays)) {
            $openWeekdays = [1, 2, 3, 4, 5];
        }
        $holidays = CompanyHoliday::where('company_id', $companyId)
            ->whereBetween('date', [$month, $end])->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())->all();

        $stop = min($end->timestamp, now()->timestamp);
        $count = 0;
        for ($d = $month->copy(); $d->timestamp <= $stop; $d->addDay()) {
            if (in_array((int) $d->dayOfWeek, $openWeekdays, true) && !in_array($d->toDateString(), $holidays, true)) {
                $count++;
            }
        }
        return $count;
    }

    private function leaveDaysInMonth(HrLeaveRequest $lv, Carbon $month, Carbon $end): float
    {
        // whole calendar days: $end is 23:59:59 of the last day, so compare start-of-day to start-of-day (a raw diff gave 5.99… → 6.99 days)
        $from = ($lv->start_date->greaterThan($month) ? $lv->start_date : $month)->copy()->startOfDay();
        $to   = ($lv->end_date->lessThan($end) ? $lv->end_date : $end)->copy()->startOfDay();
        $days = (int) $from->diffInDays($to) + 1;
        return $lv->half_day ? min(0.5, $days) : $days;
    }

    /** @return array<string, float> — one set of totals for the run, used by generate and by every later edit */
    public function totals(HrPayrollRun $run): array
    {
        $items = $run->items()->get();
        return [
            'staff'         => $items->count(),
            'base_pay'      => round($items->sum('base_pay'), 2),
            'overtime_pay'  => round($items->sum('overtime_pay'), 2),
            'incentive_pay' => round($items->sum('incentive_pay'), 2),
            'allowances'    => round($items->sum('allowances'), 2),
            'adjustments'   => round($items->sum(fn ($i) => collect($i->adjustments ?? [])->sum(fn ($a) => (float) ($a['amount'] ?? 0))), 2),
            'gross_pay'     => round($items->sum('gross_pay'), 2),
            'deductions'    => round($items->sum('deductions'), 2),
            'net_pay'       => round($items->sum('net_pay'), 2),
        ];
    }
}
