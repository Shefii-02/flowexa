<?php

namespace App\Modules\Hr\Support;

use App\Models\CompanyHoliday;
use App\Models\CompanyWorkingHour;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Accounts\Models\AccExpenseClaim;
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
            ['company_id' => $companyId, 'period' => $period, 'seq' => 0],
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
        AccExpenseClaim::whereIn('payroll_item_id', $kept->pluck('id'))->where('status', 'approved')->update(['payroll_item_id' => null]);   // and approved expense claims
        $run->items()->delete();

        // someone who already has a full-and-final settlement for this month is not paid again in the regular run
        $settled = $this->settledUserIds($companyId, $period);
        foreach (HrStaffProfile::where('company_id', $companyId)->where('is_active', true)->with('user:id,name,department,created_at')->get() as $profile) {
            if (in_array((int) $profile->user_id, $settled, true)) { continue; }
            // someone who joined mid-month is not marked absent for the days before their account existed
            $from = $profile->user?->created_at && $profile->user->created_at->greaterThan($month) ? $profile->user->created_at->copy()->startOfDay() : $month;
            $workingDaysElapsed = $this->workingDaysElapsed($companyId, $from, $end, $settings);
            $attrs = $this->computeItem($profile, $month, $end, $settings, $workingDaysElapsed, $run->id);
            $item = $run->items()->create($attrs);
            if ($old = $kept->get($profile->user_id)) {
                $overrides = (array) ($old->computed['overrides'] ?? []);
                $manualAdj = array_values(array_filter((array) $old->adjustments, fn ($a) => !in_array($a['source'] ?? null, ['encashment', 'expense_claim', 'arrears'], true)));   // typed-in lines stay; encashment / claim lines are rebuilt below
                $item->fill(array_filter(['allowances' => $old->allowances, 'note' => $old->note], fn ($v) => $v !== null && $v !== []) + []);
                $item->adjustments = array_merge($manualAdj, (array) ($attrs['adjustments'] ?? []));
                foreach ($overrides as $field => $value) { $item->{$field} = $value; }
                $item->computed = array_merge($item->computed ?? [], $overrides ? ['overrides' => $overrides] : []);
                $item->recompute();
                $item->save();
            }

            if ($claimIds = $attrs['computed']['claim_ids'] ?? []) {
                AccExpenseClaim::whereIn('id', $claimIds)->update(['payroll_item_id' => $item->id]);
            }
            if ($encIds = $attrs['computed']['encashment_ids'] ?? []) {
                HrLeaveEncashment::whereIn('id', $encIds)->update(['payroll_item_id' => $item->id]);
            }
            if ($arrIds = $attrs['computed']['arrears_ids'] ?? []) { try { \Illuminate\Support\Facades\DB::table('hr_arrears')->whereIn('id', $arrIds)->update(['payroll_item_id' => $item->id]); } catch (\Throwable) {} }

            // Attach the month's incentives to this pay line so "release" can pay them.
            $ids = $attrs['computed']['incentive_ids'] ?? [];
            if ($ids) {
                HrIncentive::whereIn('id', $ids)->update(['payroll_item_id' => $item->id, 'status' => 'approved']);
            }
        }

        $run->update(['totals' => $this->totals($run)]);

        return $run->fresh()->load('items.user:id,name,department');
    }

    /**
     * A supplementary run for a month whose regular payroll is already released: pays someone the regular run did not include (a new joiner
     * added after release — `include_pay` computes their month the normal way) and/or arrears lines for people who were paid.
     * @param array<int, array{user_id:int, include_pay?:bool, arrears?:array<int,array{label:string,amount:float}>, note?:?string}> $people
     */
    public function generateSupplementary(int $companyId, string $period, array $people, string $label, ?int $by = null): HrPayrollRun
    {
        $regular = HrPayrollRun::where('company_id', $companyId)->where('period', $period)->where('seq', 0)->first();
        if (!$regular || !$regular->isReleased()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['period' => 'A supplementary run follows a released payroll — release the regular ' . $period . ' payroll first (or just re-generate it while it is still a draft).']);
        }
        $paid = $regular->items()->pluck('user_id')->map(fn ($i) => (int) $i)->all();
        $month = Carbon::createFromFormat('Y-m', $period)->startOfMonth(); $end = $month->copy()->endOfMonth();
        $settings = HrSetting::forCompany($companyId);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($companyId, $period, $people, $label, $by, $paid, $month, $end, $settings) {
            $seq = (int) HrPayrollRun::where('company_id', $companyId)->where('period', $period)->max('seq') + 1;
            $run = HrPayrollRun::create(['company_id' => $companyId, 'period' => $period, 'seq' => $seq, 'label' => $label, 'status' => 'draft', 'generated_by' => $by]);
            $seen = [];
            foreach ($people as $p) {
                $uid = (int) $p['user_id'];
                if (isset($seen[$uid])) { continue; } $seen[$uid] = true;
                if (!\App\Models\User::where('company_id', $companyId)->whereKey($uid)->exists()) { continue; }
                $arrears = collect($p['arrears'] ?? [])->filter(fn ($a) => trim((string) ($a['label'] ?? '')) !== '' && (float) ($a['amount'] ?? 0) != 0)
                    ->map(fn ($a) => ['label' => mb_substr(trim($a['label']), 0, 80), 'amount' => round((float) $a['amount'], 2), 'source' => 'arrears'])->values()->all();
                if (!empty($p['include_pay'])) {
                    if (in_array($uid, $paid, true)) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['people' => 'That person was already paid in the regular run — add arrears lines instead of the full month.']);
                    }
                    $profile = HrStaffProfile::forUser($companyId, $uid);
                    $from = $profile->user?->created_at && $profile->user->created_at->greaterThan($month) ? $profile->user->created_at->copy()->startOfDay() : $month;
                    $attrs = $this->computeItem($profile, $month, $end, $settings, $this->workingDaysElapsed($companyId, $from, $end, $settings), $run->id);
                    $item = $run->items()->create($attrs);
                    if ($arrears) { $item->adjustments = array_merge((array) $item->adjustments, $arrears); $item->recompute(); $item->save(); }
                    if ($ids = $attrs['computed']['claim_ids'] ?? []) { AccExpenseClaim::whereIn('id', $ids)->update(['payroll_item_id' => $item->id]); }
                    if ($ids = $attrs['computed']['encashment_ids'] ?? []) { HrLeaveEncashment::whereIn('id', $ids)->update(['payroll_item_id' => $item->id]); }
                    if ($ids = $attrs['computed']['arrears_ids'] ?? []) { try { \Illuminate\Support\Facades\DB::table('hr_arrears')->whereIn('id', $ids)->update(['payroll_item_id' => $item->id]); } catch (\Throwable) {} }
                    if ($ids = $attrs['computed']['incentive_ids'] ?? []) { HrIncentive::whereIn('id', $ids)->update(['payroll_item_id' => $item->id, 'status' => 'approved']); }
                } elseif ($arrears) {
                    $item = $run->items()->create(['company_id' => $companyId, 'user_id' => $uid, 'adjustments' => $arrears, 'computed' => ['supplementary' => true], 'note' => $p['note'] ?? null, 'status' => 'draft']);
                    $item->recompute(); $item->save();
                }
            }
            if (!$run->items()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['people' => 'Nothing to pay — pick someone with their full month, or add at least one arrears line.']);
            }
            $run->update(['totals' => $this->totals($run)]);
            return $run->fresh()->load('items.user:id,name,department');
        });
    }

    public function release(HrPayrollRun $run, ?int $releasedBy = null): HrPayrollRun
    {
        $run->update(['status' => 'released', 'released_by' => $releasedBy, 'released_at' => now()]);

        // Loans & advances: bring each balance down by what this run recovered; a loan at zero closes.
        foreach ($run->items()->get() as $it) {
            foreach ((array) ($it->computed['loan_recoveries'] ?? []) as $rec) {
                try {
                    \Illuminate\Support\Facades\DB::table('hr_loans')->where('id', $rec['id'])->update([
                        'balance' => \Illuminate\Support\Facades\DB::raw('GREATEST(0, balance - ' . (float) $rec['amount'] . ')'), 'updated_at' => now()]);
                    \Illuminate\Support\Facades\DB::table('hr_loans')->where('id', $rec['id'])->where('balance', '<=', 0)->update(['status' => 'closed']);
                } catch (\Throwable $e) { report($e); }
            }
        }

        // Freeze the incentives that fed this run.
        HrIncentive::whereIn('payroll_item_id', $run->items()->pluck('id'))->update(['status' => 'paid']);
        HrLeaveEncashment::whereIn('payroll_item_id', $run->items()->pluck('id'))->update(['status' => 'paid']);
        try { \Illuminate\Support\Facades\DB::table('hr_arrears')->whereIn('payroll_item_id', $run->items()->pluck('id'))->update(['status' => 'paid', 'updated_at' => now()]); } catch (\Throwable) {}
        AccExpenseClaim::whereIn('payroll_item_id', $run->items()->pluck('id'))->where('status', 'approved')->update(['status' => 'paid', 'paid_at' => now()]);   // reimbursed with this pay

        $this->accountingNote = $this->postToAccounts($run, $releasedBy);

        return $run->fresh()->load('items.user:id,name,department');
    }

    /** People paid through a "Full & final" run for $period. */
    public function settledUserIds(int $companyId, string $period): array
    {
        return \Illuminate\Support\Facades\DB::table('hr_payroll_items as i')->join('hr_payroll_runs as r', 'r.id', '=', 'i.payroll_run_id')
            ->where('r.company_id', $companyId)->where('r.period', $period)->where('r.seq', '>', 0)->where('r.label', 'like', 'Full & final%')->pluck('i.user_id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * Full-and-final settlement for someone leaving: a separate draft run for the last working day's month holding ONE pay line worked out with the usual
     * payroll rules up to that day (attendance, unpaid leave, late/PF/ESI/PT, pending incentives, approved claims and arrears, this month's loan instalment),
     * plus the encashable leave still unused, minus whatever is still owed on loans. HR reviews and releases it like any run; the regular run then skips them.
     */
    public function generateFinalSettlement(int $companyId, int $userId, Carbon $lastDay, ?int $by = null): HrPayrollRun
    {
        $period = $lastDay->format('Y-m');
        if (in_array($userId, $this->settledUserIds($companyId, $period), true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['settlement' => 'A full-and-final settlement for this person already exists — open it under Payroll.']);
        }
        $regular = HrPayrollRun::where('company_id', $companyId)->where('period', $period)->where('seq', 0)->first();
        if ($regular && $regular->isReleased() && $regular->items()->where('user_id', $userId)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['settlement' => 'This person was already paid for ' . $period . ' in the released payroll. Add arrears through a supplementary run instead.']);
        }

        $user = \App\Models\User::where('company_id', $companyId)->findOrFail($userId);
        $profile = HrStaffProfile::forUser($companyId, $userId);
        $settings = HrSetting::forCompany($companyId);
        $month = $lastDay->copy()->startOfMonth();
        $from = $user->created_at && $user->created_at->greaterThan($month) ? $user->created_at->copy()->startOfDay() : $month;

        return \Illuminate\Support\Facades\DB::transaction(function () use ($companyId, $userId, $period, $lastDay, $by, $user, $profile, $settings, $month, $from) {
            $seq = (int) HrPayrollRun::where('company_id', $companyId)->where('period', $period)->max('seq') + 1;
            $run = HrPayrollRun::create(['company_id' => $companyId, 'period' => $period, 'seq' => $seq, 'label' => 'Full & final — ' . $user->name, 'status' => 'draft', 'generated_by' => $by]);
            $attrs = $this->computeItem($profile, $month, $lastDay->copy()->endOfDay(), $settings, $this->workingDaysElapsed($companyId, $from, $lastDay, $settings), $run->id);
            $item = $run->items()->create($attrs);

            // unused encashable leave, paid at the day rate
            $lines = [];
            $dayRate = (float) ($attrs['computed']['day_rate'] ?? 0);
            $balances = app(LeaveBalanceService::class);
            foreach (\App\Modules\Hr\Models\HrLeaveType::where('company_id', $companyId)->where('is_active', true)->where('encashable', true)->get() as $type) {
                if ($balances->ineligibleReason($type, $userId) !== null) { continue; }
                $left = (float) ($balances->balance($companyId, $userId, $type, $lastDay)['available'] ?? 0);
                if ($left > 0 && $dayRate > 0) { $lines[] = ['label' => 'Leave encashment: ' . $type->name . ' (' . rtrim(rtrim(number_format($left, 1), '0'), '.') . ' days)', 'amount' => round($left * $dayRate, 2), 'source' => 'settlement']; }
            }
            $item->adjustments = array_merge((array) $item->adjustments, $lines);
            $item->recompute();

            // whatever is still owed on loans / advances comes off the settlement (never below zero — the rest stays on the loan)
            $recoveries = (array) ($item->computed['loan_recoveries'] ?? []);
            $room = max(0.0, (float) $item->net_pay);
            $extraTotal = 0.0;
            foreach (\Illuminate\Support\Facades\DB::table('hr_loans')->where('company_id', $companyId)->where('user_id', $userId)->where('status', 'active')->where('balance', '>', 0)->get() as $loan) {
                $already = collect($recoveries)->where('id', $loan->id)->sum('amount');
                $extra = round(min((float) $loan->balance - $already, $room), 2);
                if ($extra <= 0) { continue; }
                $room -= $extra; $extraTotal += $extra;
                $found = false;
                foreach ($recoveries as &$r) { if ($r['id'] == $loan->id) { $r['amount'] = round($r['amount'] + $extra, 2); $found = true; } } unset($r);
                if (!$found) { $recoveries[] = ['id' => $loan->id, 'amount' => $extra]; }
            }
            $item->deductions = round((float) $item->deductions + $extraTotal, 2);
            $item->computed = array_merge((array) $item->computed, ['loan_recoveries' => $recoveries, 'loan_total' => round((float) ($item->computed['loan_total'] ?? 0) + $extraTotal, 2), 'final_settlement' => true,
                'last_working_day' => $lastDay->toDateString()]);
            $item->recompute();
            $item->save();

            // link what this line pays, exactly as a normal run does
            if ($ids = $attrs['computed']['claim_ids'] ?? []) { AccExpenseClaim::whereIn('id', $ids)->update(['payroll_item_id' => $item->id]); }
            if ($ids = $attrs['computed']['encashment_ids'] ?? []) { HrLeaveEncashment::whereIn('id', $ids)->update(['payroll_item_id' => $item->id]); }
            if ($ids = $attrs['computed']['arrears_ids'] ?? []) { try { \Illuminate\Support\Facades\DB::table('hr_arrears')->whereIn('id', $ids)->update(['payroll_item_id' => $item->id]); } catch (\Throwable) {} }
            if ($ids = $attrs['computed']['incentive_ids'] ?? []) { HrIncentive::whereIn('id', $ids)->update(['payroll_item_id' => $item->id, 'status' => 'approved']); }

            $run->update(['totals' => $this->totals($run)]);
            return $run->fresh()->load('items.user:id,name,department');
        });
    }

    /** A reopened run goes back to draft: give back what release() took off loan balances, so releasing it again does not recover the same instalment twice. */
    public function undoLoanRecoveries(HrPayrollRun $run): void
    {
        try { \Illuminate\Support\Facades\DB::table('hr_arrears')->whereIn('payroll_item_id', $run->items()->pluck('id'))->update(['status' => 'pending', 'updated_at' => now()]); } catch (\Throwable) {}   // arrears paid by this run go back to pending
        foreach ($run->items()->get() as $it) {
            foreach ((array) ($it->computed['loan_recoveries'] ?? []) as $rec) {
                try {
                    \Illuminate\Support\Facades\DB::table('hr_loans')->where('id', $rec['id'])->update([
                        'balance' => \Illuminate\Support\Facades\DB::raw('balance + ' . (float) $rec['amount']), 'status' => 'active', 'updated_at' => now()]);
                } catch (\Throwable $e) { report($e); }
            }
        }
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
        // expense reimbursements are not salary: they are booked against the expense account the approver chose
        $claims = AccExpenseClaim::whereIn('payroll_item_id', $items->pluck('id'))->get();
        $deductions = round($gross - $net, 2);
        if ($gross <= 0) { return null; }

        try {
            $acc = app(\App\Modules\Accounts\Support\AccountsService::class);
            $acc->seedDefaults($cid);
            $end = Carbon::createFromFormat('Y-m', $run->period)->endOfMonth()->startOfDay();
            $date = $end->gt(today()) ? today() : $end;
            $entries = [];
            $booked = 0.0;   // claims booked against their own expense account; any without one stay in salaries
            foreach ($claims->whereNotNull('expense_ledger_id')->groupBy('expense_ledger_id') as $lid => $group) {
                $amt = round($group->sum(fn ($c) => $c->payable()), 2);
                $entries[] = ['ledger_id' => (int) $lid, 'debit' => $amt]; $booked += $amt;
            }
            $gross = round($gross - $booked, 2);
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

        // approved leave decides the day: a leave day is never present and never late (no late-day penalty on a day the person was on approved leave)
        $dayCounts = app(AttendanceService::class)->countDays($att, app(AttendanceService::class)->approvedLeaveDays((int) $companyId, (int) $userId, $month, $end, $profile));
        $present   = $dayCounts['present'];
        $lateDays  = $dayCounts['late'];
        $worked    = app(AttendanceService::class)->workedHours($att);   // a day with a clock-in and no clock-out is estimated, not 0
        // only approved overtime of at least the company's minimum is paid (an approved 5-minute entry from before the minimum was set is not)
        $otMin = max(1, (int) $settings->overtime_min_minutes);
        $otHours   = round($att->where('overtime_status', 'approved')->where('overtime_minutes', '>=', $otMin)->sum('overtime_minutes') / 60, 2);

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

        $absentDates = app(AttendanceService::class)->absentDates($companyId, $userId, $month, $end);   // the same days every attendance screen shows
        $unlinked = app(AttendanceService::class)->unlinkedLeaveDates($companyId, $userId, $month, $end);   // "on leave" days with no leave behind them
        $unpaidLeave += count($unlinked);
        $absent = count($absentDates);
        $halfDates = app(AttendanceService::class)->halfDayDates($companyId, $userId, $month, $end);   // a half day is paid as a half day
        $halfDays = count($halfDates) * 0.5;
        // overtime that was worked but not approved yet is not paid — say so, so it is not a surprise
        $otPending = (int) $att->where('overtime_status', 'pending')->where('overtime_minutes', '>=', $otMin)->sum('overtime_minutes');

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
            ->whereIn('status', ['pending', 'approved'])->where('amount', '>', 0)   // a ₹0 row is never approved or paid
            ->get();
        $incentivePay = round($incentives->sum('amount'), 2);

        $deductions = round($lateDays * (float) $settings->late_penalty_amount, 2);
        $absenceCut = 0.0;   // pay lost to unpaid leave / absent days — PF and ESI are on what was actually earned
        if ($settings->deduct_unpaid_leave && $dayRate) {
            $absenceCut += round($unpaidLeave * $dayRate, 2);
        }
        if ($settings->deduct_absent_days && $dayRate) {
            $absenceCut += round(($absent + $halfDays) * $dayRate, 2);   // each half day costs half a day of pay
        }
        $deductions += $absenceCut;
        // hourly staff already lose absent/leave pay via worked hours
        if ($monthlySalary === null) {
            $deductions = round($lateDays * (float) $settings->late_penalty_amount, 2);
        }

        // PF / ESI / professional tax from the staff member's pay record (the one salary master — Accounts payroll reads the same settings)
        $stat = null;
        if ($monthlySalary !== null && ($profile->pf_applicable || $profile->esi_applicable || (float) $profile->professional_tax > 0)) {
            $earned = max(0.0, $basePay - $absenceCut);
            $basicShare = max(1, min(100, (int) ($profile->basic_percent ?: 50))) / 100;
            $stat = \App\Support\IndiaStatutory::monthly($earned * $basicShare, $earned + $otPay + $incentivePay, (float) $monthlySalary,
                (bool) $profile->pf_applicable, (bool) $profile->pf_cap_wage, (bool) $profile->esi_applicable, (float) $profile->professional_tax);
            $deductions = round($deductions + $stat['total_employee'], 2);
        }

        // loans & advances: this month's instalment of each active loan comes off the pay (never more than the balance, nor more than what is left to pay)
        $loanLines = [];
        try {
            $left = max(0.0, $basePay + $otPay + $incentivePay - $deductions);
            foreach (\Illuminate\Support\Facades\DB::table('hr_loans')->where('company_id', $companyId)->where('user_id', $userId)->where('status', 'active')->where('balance', '>', 0)->orderBy('id')->get() as $loan) {
                $amt = round(min((float) $loan->monthly_deduction, (float) $loan->balance, $left), 2);
                if ($amt <= 0) { continue; }
                $loanLines[] = ['id' => $loan->id, 'amount' => $amt]; $left -= $amt;
            }
        } catch (\Throwable) { /* loans table not migrated yet */ }
        $loanTotal = round(array_sum(array_column($loanLines, 'amount')), 2);
        $deductions = round($deductions + $loanTotal, 2);

        // approved leave encashments not yet paid out: a "Leave encashment" line on this month's pay
        $encashments = HrLeaveEncashment::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')->whereNull('payroll_item_id')->get();
        $encashLines = $encashments->map(fn ($e) => ['label' => 'Leave encashment (' . rtrim(rtrim(number_format($e->days, 1), '0'), '.') . ' days)', 'amount' => (float) $e->amount, 'source' => 'encashment'])->values()->all();
        $encashTotal = round($encashments->sum('amount'), 2);

        // approved expense claims not yet reimbursed: an "Expense reimbursement" line (not salary — kept separate for the books)
        $claims = AccExpenseClaim::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')->whereNull('payroll_item_id')->get();
        $claimLines = $claims->map(fn ($c) => ['label' => 'Expense reimbursement: ' . $c->title, 'amount' => $c->payable(), 'source' => 'expense_claim'])->values()->all();
        $claimTotal = round($claims->sum(fn ($c) => $c->payable()), 2);

        // arrears from back-dated salary revisions that no run has paid yet
        $arrearRows = collect();
        try { $arrearRows = \Illuminate\Support\Facades\DB::table('hr_arrears')->where('company_id', $companyId)->where('user_id', $userId)->where('status', 'pending')->orderBy('period')->get(); } catch (\Throwable) { /* not migrated yet */ }
        $arrearLines = $arrearRows->map(fn ($a) => ['label' => 'Arrears ' . $a->period . ($a->reason ? ' — ' . $a->reason : ''), 'amount' => (float) $a->amount, 'source' => 'arrears'])->values()->all();
        $arrearTotal = round($arrearRows->sum('amount'), 2);

        $gross = round($basePay + $otPay + $incentivePay + $encashTotal + $claimTotal + $arrearTotal, 2);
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
            'adjustments'       => array_merge($encashLines, $claimLines, $arrearLines),
            'computed'          => [
                'working_days_elapsed' => $workingDaysElapsed,
                'day_rate'             => $dayRate,
                'hour_rate'            => $hourRate,
                'statutory'            => $stat,   // employee PF / ESI / PT already inside the deductions; employer shares shown for cost
                'absent_dates'         => $absentDates,
                'unlinked_leave_dates' => $unlinked,   // marked on leave in attendance but no leave request: treated as unpaid
                'half_day_dates'       => $halfDates,
                'ot_pending_minutes'   => $otPending,
                'incentive_ids'        => $incentives->pluck('id')->all(),
                'encashment_ids'       => $encashments->pluck('id')->all(),
                'arrears_ids'          => $arrearRows->pluck('id')->all(),
                'loan_recoveries'      => $loanLines,   // [{id, amount}] — taken off the balances when the run is released
                'loan_total'           => $loanTotal,
                'claim_ids'            => $claims->pluck('id')->all(),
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
