<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\AccEmployee;
use App\Modules\Accounts\Models\AccEmployeeAdvance;
use App\Modules\Accounts\Models\AccLedger;
use App\Modules\Accounts\Models\AccPayrollLine;
use App\Modules\Accounts\Models\AccPayrollRun;
use App\Modules\Accounts\Models\AccVoucher;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly payroll, in strict order:  create run → review lines → post (accrues salary + leave/ticket/end-of-service provisions)
 * → pay. Months are run one after another with no gaps, and only the latest run can be taken back.
 * Final settlement pays out what the provisions hold and trues the difference up through expense.
 */
class PayrollService
{
    public function __construct(private readonly AccountsService $svc) {}

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => [$msg]]);
    }

    // ─── One salary master ───────────────────────────────────────────────────
    /**
     * For an employee linked to a staff login the salary is NOT kept here: it is the staff member's HR pay record (the month's salary, the basic share,
     * and PF / ESI / professional tax). Returns those terms as employee fields, or null when there is nothing to follow (not linked / no HR salary).
     * @return array{basic:float,allowance:float,pf_applicable:bool,pf_cap_wage:bool,esi_applicable:bool,professional_tax:float}|null
     */
    public static function hrTerms(int $cid, ?int $userId, ?Carbon $month = null): ?array
    {
        if (!$userId) { return null; }
        $profile = \App\Modules\Hr\Models\HrStaffProfile::where('company_id', $cid)->where('user_id', $userId)->first();
        if (!$profile) { return null; }
        $sal = app(\App\Modules\Hr\Support\StaffCompensation::class)->salaryFor($profile, ($month ?? now())->copy()->startOfMonth())['monthly_salary'] ?? null;
        if (!$sal || $sal <= 0) { return null; }
        $basic = round($sal * max(1, min(100, (int) ($profile->basic_percent ?: 50))) / 100, 2);
        return ['basic' => $basic, 'allowance' => round($sal - $basic, 2), 'pf_applicable' => (bool) $profile->pf_applicable, 'pf_cap_wage' => (bool) $profile->pf_cap_wage,
                'esi_applicable' => (bool) $profile->esi_applicable, 'professional_tax' => (float) $profile->professional_tax];
    }

    /** Copies the HR terms onto the linked employee's stored fields (so lists and reports show the same numbers). Called when HR pay changes. */
    public static function syncLinkedEmployee(int $cid, int $userId): void
    {
        $e = AccEmployee::where('company_id', $cid)->where('user_id', $userId)->where('status', 'active')->whereNull('settled_on')->first();
        $t = $e ? self::hrTerms($cid, $userId) : null;
        if ($e && $t) { $e->update($t); }
    }

    // ─── Employees ────────────────────────────────────────────────────────────
    public function employee(int $cid, int $id): AccEmployee
    {
        return AccEmployee::where('company_id', $cid)->findOrFail($id);
    }

    public function saveEmployee(int $cid, array $d, ?AccEmployee $e = null): AccEmployee
    {
        if (!empty($d['left_on']) && !empty($d['joined_on']) && Carbon::parse($d['left_on'])->lt(Carbon::parse($d['joined_on']))) { $this->fail('left_on', 'The last working day is before the joining date.'); }
        if (!empty($d['code']) && AccEmployee::where('company_id', $cid)->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($d['code']))])->when($e, fn ($q) => $q->where('id', '!=', $e->id))->exists()) {
            $this->fail('code', "Employee code {$d['code']} is already used — choose a different one.");
        }
        if (!empty($d['user_id'])) {
            if (!\App\Models\User::where('company_id', $cid)->whereKey($d['user_id'])->exists()) { $this->fail('user_id', 'That staff member is not in this company.'); }
            if (AccEmployee::where('company_id', $cid)->where('user_id', $d['user_id'])->when($e, fn ($q) => $q->where('id', '!=', $e->id))->exists()) {
                $this->fail('user_id', 'That staff member is already linked to another payroll employee.');
            }
        }
        // a linked employee follows the HR pay record — what was typed for the salary here is replaced by it
        if (!empty($d['user_id']) && ($t = self::hrTerms($cid, (int) $d['user_id']))) { $d = array_merge($d, $t); }
        if ($e && $e->status === 'left' && $e->settled_on) { $this->fail('employee', 'This employee has been settled and can no longer be edited.'); }
        if ($e && AccPayrollLine::where('employee_id', $e->id)->exists()) {
            // pay terms of past months are history — only change them going forward via a new run, not by rewriting joining date
            if (isset($d['joined_on']) && Carbon::parse($d['joined_on'])->toDateString() !== $e->joined_on->toDateString()) { $this->fail('joined_on', 'The joining date cannot change once payroll has been run for this employee.'); }
        }
        if ($e) { $e->update($d); return $e->fresh(); }
        return AccEmployee::create($d + ['company_id' => $cid]);
    }

    public function deleteEmployee(int $cid, int $id): void
    {
        $e = $this->employee($cid, $id);
        if (AccPayrollLine::where('employee_id', $id)->exists()) { $this->fail('employee', 'This employee is on payroll history — mark them as left instead.'); }
        $e->delete();
    }

    /** Provisions accrued so far (posted and paid runs only). */
    public function accrued(int $employeeId): array
    {
        $q = AccPayrollLine::where('employee_id', $employeeId)->whereIn('run_id', AccPayrollRun::whereIn('status', ['posted', 'paid'])->select('id'));
        return ['leave' => round((float) (clone $q)->sum('leave_accrual'), 2), 'ticket' => round((float) (clone $q)->sum('ticket_accrual'), 2), 'eos' => round((float) (clone $q)->sum('eos_accrual'), 2), 'gratuity' => round((float) (clone $q)->sum('gratuity_accrual'), 2)];
    }

    /** Staff who have no payroll employee record yet — the ones the "import from staff" screen offers. */
    public function staffCandidates(int $cid): array
    {
        $linked = AccEmployee::where('company_id', $cid)->whereNotNull('user_id')->pluck('user_id')->all();
        $comp = app(\App\Modules\Hr\Support\StaffCompensation::class);
        return \App\Models\User::where('company_id', $cid)->where('is_active', true)->whereNotIn('id', $linked)->orderBy('name')->get()->map(function ($u) use ($cid, $comp) {
            $profile = \App\Modules\Hr\Models\HrStaffProfile::where('company_id', $cid)->where('user_id', $u->id)->first();
            $salary = $profile ? ($comp->salaryFor($profile, now()->startOfMonth())['monthly_salary'] ?? null) : null;
            return ['user_id' => $u->id, 'name' => $u->name, 'designation' => $u->designation, 'joined_on' => ($u->joined_on ?? $u->created_at)?->toDateString(),
                    'monthly_salary' => $salary, 'ready' => $salary !== null && $salary > 0];
        })->values()->all();
    }

    /**
     * One person, one record: creates payroll employees from existing staff (name, designation, joining date and the HR monthly salary as the basic),
     * linked through user_id so HR and Accounts stay the same person. Staff with no monthly salary in HR are skipped and listed — set it there first.
     * @return array{created: array, skipped: array}
     */
    public function createFromStaff(int $cid, array $userIds): array
    {
        $created = []; $skipped = [];
        $comp = app(\App\Modules\Hr\Support\StaffCompensation::class);
        foreach (\App\Models\User::where('company_id', $cid)->whereIn('id', $userIds)->get() as $u) {
            if (AccEmployee::where('company_id', $cid)->where('user_id', $u->id)->exists()) { $skipped[] = ['name' => $u->name, 'reason' => 'Already has a payroll record.']; continue; }
            $profile = \App\Modules\Hr\Models\HrStaffProfile::where('company_id', $cid)->where('user_id', $u->id)->first();
            $salary = $profile ? ($comp->salaryFor($profile, now()->startOfMonth())['monthly_salary'] ?? null) : null;
            if (!$salary || $salary <= 0) { $skipped[] = ['name' => $u->name, 'reason' => 'No monthly salary in HR — set it under Staff Setup first.']; continue; }
            $n = AccEmployee::where('company_id', $cid)->count() + 1;
            do { $code = 'EMP-' . str_pad((string) $n++, 3, '0', STR_PAD_LEFT); } while (AccEmployee::where('company_id', $cid)->where('code', $code)->exists());
            $created[] = AccEmployee::create([
                'company_id' => $cid, 'user_id' => $u->id, 'code' => $code, 'name' => $u->name, 'designation' => $u->designation,
                'joined_on' => ($u->joined_on ?? $u->created_at)->toDateString(), 'basic' => $salary, 'allowance' => 0,
                'annual_ticket' => 0, 'leave_days_per_year' => 30, 'eos_days_per_year' => 21,
            ]);
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    public function employees(int $cid): array
    {
        $rows = AccEmployee::where('company_id', $cid)->orderBy('status')->orderBy('name')->get()->map(function ($e) use ($cid) {
            $t = $e->status === 'active' ? self::hrTerms($cid, $e->user_id ? (int) $e->user_id : null) : null;
            if ($t) { $e->forceFill($t); }   // shown as it will be paid: from the HR record
            return tap($e, fn ($x) => $x->setAttribute('salary_from_hr', (bool) $t));
        })->map(fn ($e) => $e->toArray() + ['accrued' => $this->accrued($e->id), 'gross_monthly' => round($e->basic + $e->allowance, 2)]);
        // a person linked to a staff login has a salary in HR too — flag it when the two differ (two salaries for one person)
        $comp = app(\App\Modules\Hr\Support\StaffCompensation::class);
        $rows = $rows->map(function ($r) use ($cid, $comp) {
            $r['hr_salary'] = null; $r['salary_mismatch'] = false;
            if (!empty($r['user_id']) && ($r['status'] ?? '') === 'active' && empty($r['salary_from_hr'])) {
                try {
                    $hr = $comp->salaryFor(\App\Modules\Hr\Models\HrStaffProfile::forUser($cid, (int) $r['user_id']), now()->startOfMonth())['monthly_salary'] ?? null;
                    $r['hr_salary'] = $hr !== null ? round((float) $hr, 2) : null;
                    $r['salary_mismatch'] = $hr !== null && (float) $hr > 0 && abs((float) $hr - (float) $r['gross_monthly']) > 0.5;
                } catch (\Throwable) {}
            }
            return $r;
        });
        $active = $rows->where('status', 'active');
        return ['rows' => $rows->values(), 'active' => $active->count(), 'monthly_gross' => round($active->sum('gross_monthly'), 2),
                'provisions_held' => round($active->sum(fn ($r) => array_sum($r['accrued'])), 2)];
    }

    // ─── Runs ─────────────────────────────────────────────────────────────────
    private function bounds(string $period): array
    {
        $s = Carbon::createFromFormat('Y-m-d', $period . '-01')->startOfDay();
        return [$s, $s->copy()->endOfMonth()->startOfDay()];
    }

    /** One employee's figures for a month. */
    public function calc(AccEmployee $e, string $period, float $commission = 0, float $unpaidDays = 0, float $other = 0): ?array
    {
        [$start, $end] = $this->bounds($period);
        if ($t = self::hrTerms((int) $e->company_id, $e->user_id ? (int) $e->user_id : null, $start)) { $e = clone $e; $e->forceFill($t); }   // linked: the HR pay record for that month is the master
        $from = $e->joined_on->gt($start) ? $e->joined_on : $start;
        $to = $e->left_on && $e->left_on->lt($end) ? $e->left_on : $end;
        if ($from->gt($to)) { return null; }
        $factor = ($from->diffInDays($to) + 1) / $start->daysInMonth;
        $basic = round($e->basic * $factor, 2); $allow = round($e->allowance * $factor, 2);
        // an unpaid day costs a day of pay on the SAME basis as HR payroll (salary ÷ the company's payroll working days, default 26) —
        // dividing by 30 here and 26 there made the same absence cost different amounts. The leave / end-of-service accruals below stay on the
        // statutory 30-day basis.
        $wd = max(1, (int) \App\Modules\Hr\Models\HrSetting::forCompany((int) $e->company_id)->payroll_working_days);
        $unpaid = min(round(($e->basic + $e->allowance) / $wd * $unpaidDays, 2), round($basic + $allow, 2));
        $gross = round($basic + $allow + $commission - $unpaid, 2);   // wages for the month, after unpaid days

        // ── India statutory deductions (rates live in config/india_payroll.php) ──
        $cfg = config('india_payroll');
        // unpaid days come off the basic in proportion, so PF is on what was actually earned
        $earnedBasic = ($basic + $allow) > 0 ? max(0.0, round($basic - $unpaid * ($basic / ($basic + $allow)), 2)) : 0.0;
        $pfWage = $e->pf_applicable ? ($e->pf_cap_wage ? min($earnedBasic, (float) $cfg['pf_wage_ceiling']) : $earnedBasic) : 0.0;
        $pfEmployee = round($pfWage * $cfg['pf_rate'] / 100, 2);
        $pfEmployer = $pfEmployee;   // the employer pays the same 12% (3.67% EPF + 8.33% EPS)
        // ESI applies while the contractual monthly wages are within the ceiling (judged on the salary terms, not the month's earnings)
        $esiOn = $e->esi_applicable && ($e->basic + $e->allowance) <= (float) $cfg['esi_wage_ceiling'];
        $esiEmployee = $esiOn ? round($gross * $cfg['esi_employee_rate'] / 100, 2) : 0.0;
        $esiEmployer = $esiOn ? round($gross * $cfg['esi_employer_rate'] / 100, 2) : 0.0;
        $pt = $gross > 0 ? round((float) $e->professional_tax, 2) : 0.0;
        $tds = $gross > 0 ? round((float) $e->tds_monthly, 2) : 0.0;
        // a salary advance / loan is recovered a fixed amount a month — never more than what is left of the pay
        $room = max(0.0, round($gross - $other - $pfEmployee - $esiEmployee - $pt - $tds, 2));
        $advance = min($this->advanceDue($e, $end), $room);
        $net = round($gross - $other - $pfEmployee - $esiEmployee - $pt - $tds - $advance, 2);
        $gratuity = $e->gratuity_applicable ? round(($e->basic / $cfg['gratuity_month_days'] * $cfg['gratuity_days']) / 12 * $factor, 2) : 0.0;

        return ['basic' => $basic, 'allowance' => $allow, 'commission' => round($commission, 2), 'unpaid_days' => $unpaidDays, 'unpaid_deduction' => $unpaid, 'other_deductions' => round($other, 2), 'net' => $net,
                'pf_employee' => $pfEmployee, 'pf_employer' => $pfEmployer, 'esi_employee' => $esiEmployee, 'esi_employer' => $esiEmployer,
                'professional_tax' => $pt, 'tds' => $tds, 'advance_recovery' => round($advance, 2), 'gratuity_accrual' => $gratuity,
                'leave_accrual' => round($e->basic / 30 * $e->leave_days_per_year / 12 * $factor, 2), 'ticket_accrual' => round($e->annual_ticket / 12 * $factor, 2),
                'eos_accrual' => round($e->basic / 30 * $e->eos_days_per_year / 12 * $factor, 2)];
    }

    /** What this month's payroll would recover from the employee's open advances / loans (the fixed instalment, or what is left of each). */
    private function advanceDue(AccEmployee $e, Carbon $monthEnd): float
    {
        return round((float) AccEmployeeAdvance::where('company_id', $e->company_id)->where('employee_id', $e->id)->where('status', 'open')
            ->whereDate('given_on', '<=', $monthEnd)->get()->sum(fn ($a) => min($a->monthly_recovery, $a->outstanding())), 2);
    }

    public function createRun(int $cid, ?int $userId, string $period): AccPayrollRun
    {
        $this->svc->seedDefaults($cid);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) { $this->fail('period', 'Use the format YYYY-MM.'); }
        [$start] = $this->bounds($period);
        if ($start->gt(now())) { $this->fail('period', 'Payroll cannot be run for a future month.'); }
        $latest = AccPayrollRun::where('company_id', $cid)->orderByDesc('period')->first();
        if ($latest) {
            $next = Carbon::createFromFormat('Y-m-d', $latest->period . '-01')->addMonth()->format('Y-m');
            if ($period !== $next) { $this->fail('period', $period <= $latest->period ? "Payroll for {$period} already exists or is behind the latest run ({$latest->period})." : "Run payroll month by month — the next one is {$next}."); }
            if ($latest->status === 'draft') { $this->fail('period', "Post the {$latest->period} payroll before starting {$period}."); }
        }
        return DB::transaction(function () use ($cid, $userId, $period) {
            $run = AccPayrollRun::create(['company_id' => $cid, 'period' => $period, 'status' => 'draft', 'created_by' => $userId]);
            $this->fillLines($run);
            return $this->show($cid, $run->id);
        });
    }

    /** (Re)build the lines for a draft run, keeping what was typed in for employees who are still in it. */
    public function fillLines(AccPayrollRun $run): void
    {
        $keep = AccPayrollLine::where('run_id', $run->id)->get()->keyBy('employee_id');
        AccPayrollLine::where('run_id', $run->id)->delete();
        foreach (AccEmployee::where('company_id', $run->company_id)->whereNull('settled_on')->orderBy('name')->get() as $e) {
            $k = $keep[$e->id] ?? null;
            $c = $this->calc($e, $run->period, $k->commission ?? 0, $k->unpaid_days ?? 0, $k->other_deductions ?? 0);
            if (!$c) { continue; }
            AccPayrollLine::create(['run_id' => $run->id, 'employee_id' => $e->id, 'notes' => $k->notes ?? null] + $c);
        }
        $this->totals($run);
    }

    private function totals(AccPayrollRun $run): void
    {
        $l = AccPayrollLine::where('run_id', $run->id)->get();
        $run->update(['total_gross' => round($l->sum(fn ($x) => $x->basic + $x->allowance + $x->commission), 2), 'total_deductions' => round($l->sum(fn ($x) => $x->unpaid_deduction + $x->other_deductions + $x->pf_employee + $x->esi_employee + $x->professional_tax + $x->tds + $x->advance_recovery), 2),
                      'total_net' => round($l->sum('net'), 2), 'total_provisions' => round($l->sum(fn ($x) => $x->leave_accrual + $x->ticket_accrual + $x->eos_accrual + $x->gratuity_accrual), 2)]);
    }

    public function show(int $cid, int $id): AccPayrollRun
    {
        return AccPayrollRun::with(['lines.employee:id,name,code,designation'])->where('company_id', $cid)->findOrFail($id);
    }

    public function runs(int $cid): array
    {
        $rows = AccPayrollRun::where('company_id', $cid)->orderByDesc('period')->get();
        $hr = \App\Modules\Hr\Support\PayrollCrossStatus::hr($cid, $rows->pluck('period')->unique()->values()->all());   // the HR payroll is a separate record for the same month

        return ['rows' => $rows->map(fn ($r) => array_merge($r->toArray(), ['hr_payroll' => $hr[$r->period] ?? null]))->values()->all(),
                'next_period' => ($l = AccPayrollRun::where('company_id', $cid)->orderByDesc('period')->first())
                    ? Carbon::createFromFormat('Y-m-d', $l->period . '-01')->addMonth()->format('Y-m') : now()->format('Y-m')];
    }

    private function draft(int $cid, int $id): AccPayrollRun
    {
        $r = AccPayrollRun::where('company_id', $cid)->findOrFail($id);
        if ($r->status !== 'draft') { $this->fail('status', "The {$r->period} payroll is already {$r->status} — take it back first to change it."); }
        return $r;
    }

    public function updateLine(int $cid, int $runId, int $lineId, array $d): AccPayrollRun
    {
        $run = $this->draft($cid, $runId);
        $line = AccPayrollLine::where('run_id', $run->id)->findOrFail($lineId);
        $e = $this->employee($cid, $line->employee_id);
        $c = $this->calc($e, $run->period, (float) ($d['commission'] ?? $line->commission), (float) ($d['unpaid_days'] ?? $line->unpaid_days), (float) ($d['other_deductions'] ?? $line->other_deductions));
        if ($c['net'] < 0) { $this->fail('other_deductions', 'Deductions are more than the pay for the month.'); }
        $line->update($c + ['notes' => $d['notes'] ?? $line->notes]);
        $this->totals($run);
        return $this->show($cid, $run->id);
    }

    /**
     * HR keeps its own payroll record for the same month (payslips). Posting or paying the books for a month while that HR payroll still exists as a
     * draft would leave "Paid" here and "draft, no payslips" there, so the HR payroll has to be released first. A month with no HR payroll is not affected.
     */
    private function requireHrReleased(int $cid, string $period): void
    {
        $hr = \App\Modules\Hr\Support\PayrollCrossStatus::hr($cid, [$period])[$period] ?? null;
        if ($hr && $hr['status'] !== 'released' && ($hr['items'] ?? 0) > 0) {   // an empty draft (no pay lines) is nothing to release and never blocks the books
            $this->fail('status', "Release the HR payroll for {$period} first (HR Admin → Payroll), so the payslips and the books agree. It is still {$hr['status']}.");
        }
    }

    public function post(int $cid, ?int $userId, int $id): AccPayrollRun
    {
        $run = $this->draft($cid, $id);
        $this->requireHrReleased($cid, $run->period);
        $this->fillLines($run);   // pick up any pay-term change since the draft was opened
        $lines = AccPayrollLine::where('run_id', $run->id)->get();
        if ($lines->isEmpty()) { $this->fail('lines', 'There are no employees to pay in this month.'); }
        if ($lines->contains(fn ($l) => $l->net < 0)) { $this->fail('lines', 'An employee has negative net pay — correct the deductions.'); }
        $earlier = AccPayrollRun::where('company_id', $cid)->where('period', '<', $run->period)->where('status', 'draft')->first();
        if ($earlier) { $this->fail('status', "Post {$earlier->period} first."); }

        $sum = fn (string $f) => round($lines->sum($f), 2);
        $wages = round($lines->sum(fn ($l) => $l->basic + $l->allowance - $l->unpaid_deduction), 2);
        $employerContrib = round($sum('pf_employer') + $sum('esi_employer'), 2);
        $dr = [['salaries', $wages], ['commission', $sum('commission')], ['employer_contrib_expense', $employerContrib], ['gratuity_expense', $sum('gratuity_accrual')],
               ['leave_expense', $sum('leave_accrual')], ['ticket_expense', $sum('ticket_accrual')], ['eos_expense', $sum('eos_accrual')]];
        $cr = [['salary_payable', $sum('net')], ['payroll_deductions', $sum('other_deductions')],
               ['pf_payable', round($sum('pf_employee') + $sum('pf_employer'), 2)], ['esi_payable', round($sum('esi_employee') + $sum('esi_employer'), 2)],
               ['pt_payable', $sum('professional_tax')], ['tds_payable', $sum('tds')], ['employee_advances', $sum('advance_recovery')],
               ['leave_provision', $sum('leave_accrual')], ['ticket_provision', $sum('ticket_accrual')], ['eos_provision', $sum('eos_accrual')], ['gratuity_provision', $sum('gratuity_accrual')]];
        $entries = [];
        foreach ($dr as [$k, $amt]) { if ($amt > 0) { $entries[] = ['ledger_id' => $this->svc->sys($cid, $k), 'debit' => $amt]; } }
        foreach ($cr as [$k, $amt]) { if ($amt > 0) { $entries[] = ['ledger_id' => $this->svc->sys($cid, $k), 'credit' => $amt]; } }

        return DB::transaction(function () use ($cid, $userId, $run, $entries, $lines) {
            [, $end] = $this->bounds($run->period);
            // booked at month end — but never in the future (payroll for the current month is booked today), so the salary is owed before it is paid
            $bookedOn = $end->gt(today()) ? today() : $end;
            $v = $this->svc->saveVoucher($cid, $userId, ['type' => 'journal', 'date' => $bookedOn->toDateString(), 'sub_type' => 'adjusting', 'source_type' => 'payroll', 'source_id' => $run->id,
                'entries' => $entries, 'narration' => 'Payroll for ' . $end->format('F Y')]);
            $run->update(['status' => 'posted', 'voucher_id' => $v->id]);
            $this->applyRecoveries($run, $lines);
            return $this->show($cid, $run->id);
        });
    }

    // ── Salary advances & loans ───────────────────────────────────────────────

    /** Takes each line's advance recovery off the employee's open advances, oldest first, and remembers it so an un-post can put it back. */
    private function applyRecoveries(AccPayrollRun $run, $lines): void
    {
        foreach ($lines as $line) {
            $left = (float) $line->advance_recovery;
            if ($left <= 0) { continue; }
            foreach (AccEmployeeAdvance::where('employee_id', $line->employee_id)->where('status', 'open')->orderBy('given_on')->orderBy('id')->get() as $adv) {
                if ($left <= 0.004) { break; }
                $take = round(min($left, $adv->monthly_recovery, $adv->outstanding()), 2);
                if ($take <= 0) { continue; }
                $adv->recovered = round($adv->recovered + $take, 2);
                $adv->status = $adv->outstanding() <= 0.004 ? 'closed' : 'open';
                $adv->save();
                DB::table('acc_advance_recoveries')->insert(['advance_id' => $adv->id, 'run_id' => $run->id, 'line_id' => $line->id, 'amount' => $take]);
                $left = round($left - $take, 2);
            }
        }
    }

    private function reverseRecoveries(AccPayrollRun $run): void
    {
        foreach (DB::table('acc_advance_recoveries')->where('run_id', $run->id)->get() as $r) {
            if ($adv = AccEmployeeAdvance::find($r->advance_id)) {
                $adv->recovered = max(0, round($adv->recovered - $r->amount, 2));
                $adv->status = 'open';
                $adv->save();
            }
        }
        DB::table('acc_advance_recoveries')->where('run_id', $run->id)->delete();
    }

    /** @return array{rows: array, outstanding: float} */
    public function advances(int $cid, ?int $employeeId = null): array
    {
        $rows = AccEmployeeAdvance::with('employee:id,name,code')->where('company_id', $cid)->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->orderByDesc('given_on')->orderByDesc('id')->get();
        return ['rows' => $rows->map(fn ($a) => $a->toArray() + ['outstanding' => $a->outstanding()])->values()->all(), 'outstanding' => round($rows->where('status', 'open')->sum(fn ($a) => $a->outstanding()), 2)];
    }

    /** Pays an advance / loan out of a bank or cash account: debit Employee Advances, credit the account. It is then recovered by payroll. */
    public function giveAdvance(int $cid, ?int $userId, array $d): AccEmployeeAdvance
    {
        $e = $this->employee($cid, (int) $d['employee_id']);
        if ($e->settled_on) { $this->fail('employee_id', 'This employee has been settled.'); }
        $amount = round((float) $d['amount'], 2); $per = round((float) $d['monthly_recovery'], 2);
        if ($amount <= 0) { $this->fail('amount', 'Enter the amount advanced.'); }
        if ($per <= 0 || $per > $amount) { $this->fail('monthly_recovery', 'The monthly recovery must be more than 0 and not more than the amount.'); }
        $acct = AccLedger::where('company_id', $cid)->whereIn('group', ['bank', 'cash'])->find($d['account_ledger_id'] ?? 0);
        if (!$acct) { $this->fail('account_ledger_id', 'Choose the cash or bank account it is paid from.'); }

        return DB::transaction(function () use ($cid, $userId, $d, $e, $amount, $per, $acct) {
            $adv = AccEmployeeAdvance::create(['company_id' => $cid, 'employee_id' => $e->id, 'kind' => ($d['kind'] ?? 'advance') === 'loan' ? 'loan' : 'advance', 'given_on' => $d['given_on'],
                'amount' => $amount, 'monthly_recovery' => $per, 'account_ledger_id' => $acct->id, 'notes' => $d['notes'] ?? null]);
            $v = $this->svc->saveVoucher($cid, $userId, ['type' => 'journal', 'date' => $d['given_on'], 'sub_type' => 'general', 'source_type' => 'employee_advance', 'source_id' => $adv->id,
                'entries' => [['ledger_id' => $this->svc->sys($cid, 'employee_advances'), 'debit' => $amount], ['ledger_id' => $acct->id, 'credit' => $amount]],
                'narration' => ucfirst($adv->kind) . ' to ' . $e->name]);
            $adv->update(['voucher_id' => $v->id]);
            return $adv->fresh();
        });
    }

    public function deleteAdvance(int $cid, int $id): void
    {
        $adv = AccEmployeeAdvance::where('company_id', $cid)->findOrFail($id);
        if ($adv->recovered > 0) { $this->fail('advance', 'Part of this has already been recovered through payroll — it cannot be deleted.'); }
        DB::transaction(function () use ($cid, $adv) {
            if ($v = AccVoucher::where('company_id', $cid)->find($adv->voucher_id)) { $this->svc->deleteVoucher($cid, $v); }
            $adv->delete();
        });
    }

    /** Income tax on salary for the year under the configured slabs, and the monthly TDS that spreads it. A projection to set tds_monthly from, not a filing. */
    public function estimateTds(AccEmployee $e): array
    {
        $cfg = config('india_payroll.tds');
        $annual = round(($e->basic + $e->allowance) * 12, 2);
        $taxable = max(0.0, $annual - (float) $cfg['standard_deduction']);
        $tax = 0.0; $prev = 0.0;
        foreach ($cfg['slabs'] as [$upto, $rate]) {
            if ($taxable > $prev) { $tax += (min($taxable, $upto) - $prev) * $rate / 100; }
            $prev = $upto;
        }
        if ($taxable <= (float) $cfg['rebate_limit']) { $tax = 0.0; }   // section 87A rebate
        $tax = round($tax * (1 + $cfg['cess'] / 100), 2);
        return ['annual_gross' => $annual, 'taxable_income' => round($taxable, 2), 'annual_tax' => $tax, 'monthly_tds' => round($tax / 12, 2),
                'note' => 'New-regime projection on salary only — adjust for other income, deductions and the regime the employee opted for.'];
    }

    private function latestRun(int $cid, AccPayrollRun $r): void
    {
        if (AccPayrollRun::where('company_id', $cid)->where('period', '>', $r->period)->exists()) { $this->fail('status', 'Only the most recent payroll can be taken back.'); }
    }

    public function unpost(int $cid, int $id): AccPayrollRun
    {
        $run = AccPayrollRun::where('company_id', $cid)->findOrFail($id);
        if ($run->status !== 'posted') { $this->fail('status', $run->status === 'paid' ? 'This payroll has been paid — reverse the payment first.' : 'This payroll is not posted.'); }
        $this->latestRun($cid, $run);
        if (AccEmployee::where('company_id', $cid)->whereNotNull('settled_on')->where('settled_on', '>=', $this->bounds($run->period)[0]->toDateString())->exists()) {
            $this->fail('status', 'An employee was settled after this month — their settlement relies on this payroll.');
        }
        return DB::transaction(function () use ($cid, $run) {
            if ($v = AccVoucher::where('company_id', $cid)->find($run->voucher_id)) { $this->svc->deleteVoucher($cid, $v); }
            $this->reverseRecoveries($run);
            $run->update(['status' => 'draft', 'voucher_id' => null]);
            return $this->show($cid, $run->id);
        });
    }

    public function pay(int $cid, ?int $userId, int $id, int $accountLedgerId, ?string $date = null): AccPayrollRun
    {
        $run = AccPayrollRun::where('company_id', $cid)->findOrFail($id);
        if ($run->status !== 'posted') { $this->fail('status', $run->status === 'paid' ? 'Salaries for this month are already paid.' : 'Post the payroll before paying it.'); }
        $this->requireHrReleased($cid, $run->period);
        $acct = AccLedger::where('company_id', $cid)->whereIn('group', ['bank', 'cash'])->find($accountLedgerId);
        if (!$acct) { $this->fail('account_ledger_id', 'Choose the cash or bank account the salaries are paid from.'); }
        $date = $date ?: now()->toDateString();
        if (Carbon::parse($date)->lt($this->bounds($run->period)[0])) { $this->fail('date', 'Salaries cannot be paid before the month starts.'); }
        $booked = AccVoucher::where('company_id', $cid)->find($run->voucher_id);
        if ($booked && Carbon::parse($date)->lt($booked->date)) {
            $this->fail('date', 'Salaries cannot be paid before they are booked (' . $booked->date->format('d M Y') . '). Pick that date or later.');
        }
        if ($run->total_net <= 0) { $this->fail('status', 'There is nothing to pay.'); }

        return DB::transaction(function () use ($cid, $userId, $run, $acct, $date) {
            $v = $this->svc->saveVoucher($cid, $userId, ['type' => 'journal', 'date' => $date, 'sub_type' => 'adjusting', 'source_type' => 'payroll_pay', 'source_id' => $run->id,
                'entries' => [['ledger_id' => $this->svc->sys($cid, 'salary_payable'), 'debit' => $run->total_net], ['ledger_id' => $acct->id, 'credit' => $run->total_net]],
                'narration' => 'Salaries paid for ' . $this->bounds($run->period)[0]->format('F Y')]);
            $run->update(['status' => 'paid', 'payment_voucher_id' => $v->id, 'paid_on' => $date]);
            return $this->show($cid, $run->id);
        });
    }

    public function unpay(int $cid, int $id): AccPayrollRun
    {
        $run = AccPayrollRun::where('company_id', $cid)->findOrFail($id);
        if ($run->status !== 'paid') { $this->fail('status', 'This payroll has not been paid.'); }
        return DB::transaction(function () use ($cid, $run) {
            if ($v = AccVoucher::where('company_id', $cid)->find($run->payment_voucher_id)) { $this->svc->deleteVoucher($cid, $v); }
            $run->update(['status' => 'posted', 'payment_voucher_id' => null, 'paid_on' => null]);
            return $this->show($cid, $run->id);
        });
    }

    public function deleteRun(int $cid, int $id): void
    {
        $run = $this->draft($cid, $id);
        $this->latestRun($cid, $run);
        DB::transaction(function () use ($run) { AccPayrollLine::where('run_id', $run->id)->delete(); $run->delete(); });
    }

    // ─── End-of-service settlement ────────────────────────────────────────────
    public function quote(int $cid, int $employeeId, ?string $date = null): array
    {
        $e = $this->employee($cid, $employeeId);
        $d = Carbon::parse($e->left_on ?? $date ?? now()->toDateString())->startOfDay();
        $years = max(0, $e->joined_on->diffInDays($d) / 365);
        $held = $this->accrued($e->id);
        $held['ticket'] = round($held['ticket'] - $e->ticket_used, 2);

        $eos = $years < 1 ? 0.0 : round($e->basic / 30 * $e->eos_days_per_year * $years, 2);   // not payable before one full year of service
        $leaveDays = max(0, round($e->leave_days_per_year * $years - $e->leave_taken_days, 2));
        // gratuity: 15 days of last basic per completed year (6+ months counts as a year), only after the minimum years of service, up to the statutory cap
        $gc = config('india_payroll');
        $gYears = floor($years) + (($years - floor($years)) >= 0.5 ? 1 : 0);
        $gratuity = ($e->gratuity_applicable && $years >= $gc['gratuity_min_years'] - 0.0001)
            ? min((float) $gc['gratuity_cap'], round($e->basic / $gc['gratuity_month_days'] * $gc['gratuity_days'] * $gYears, 2)) : 0.0;
        $due = ['eos' => $eos, 'leave' => round($e->basic / 30 * $leaveDays, 2), 'ticket' => max(0.0, $held['ticket']), 'gratuity' => $gratuity];
        $advanceOut = round((float) AccEmployeeAdvance::where('company_id', $cid)->where('employee_id', $e->id)->where('status', 'open')->get()->sum(fn ($a) => $a->outstanding()), 2);

        $problems = [];
        if ($e->settled_on) { $problems[] = 'Already settled.'; }
        if ($d->lt($e->joined_on)) { $problems[] = 'The last working day is before the joining date.'; }
        if (AccPayrollLine::where('employee_id', $e->id)->whereIn('run_id', AccPayrollRun::where('status', 'draft')->select('id'))->exists()) { $problems[] = 'Post or remove the draft payroll that includes this employee first.'; }
        $period = $d->format('Y-m');
        $finalRun = AccPayrollRun::where('company_id', $cid)->where('period', $period)->first();
        if (!$finalRun || $finalRun->status === 'draft') { $problems[] = "Post the payroll for {$period} first so the final month's salary and accruals are included."; }

        return ['employee' => $e, 'date' => $d->toDateString(), 'years_of_service' => round($years, 2), 'leave_days_balance' => $leaveDays,
                'due' => $due, 'provision_held' => $held, 'total_due' => round(array_sum($due), 2),
                'advance_outstanding' => $advanceOut, 'advance_recovered' => round(min($advanceOut, array_sum($due)), 2), 'net_payable' => round(array_sum($due) - min($advanceOut, array_sum($due)), 2),
                'problems' => $problems, 'can_settle' => !$problems];
    }

    public function settle(int $cid, ?int $userId, int $employeeId, array $d): AccEmployee
    {
        $q = $this->quote($cid, $employeeId, $d['date'] ?? null);
        if ($q['problems']) { $this->fail('employee', $q['problems'][0]); }
        $e = $q['employee']; $total = $q['total_due'];
        $recover = $q['advance_recovered'];   // advances / loans still owed are set off against what is paid out
        $payOut = round($total - $recover, 2);
        $acct = null;
        if ($payOut > 0) {
            $acct = AccLedger::where('company_id', $cid)->whereIn('group', ['bank', 'cash'])->find($d['account_ledger_id'] ?? 0);
            if (!$acct) { $this->fail('account_ledger_id', 'Choose the cash or bank account the settlement is paid from.'); }
        }
        return DB::transaction(function () use ($cid, $userId, $e, $q, $total, $acct, $recover, $payOut) {
            $entries = [];
            foreach ([['eos', 'eos_provision', 'eos_expense'], ['leave', 'leave_provision', 'leave_expense'], ['ticket', 'ticket_provision', 'ticket_expense'], ['gratuity', 'gratuity_provision', 'gratuity_expense']] as [$c, $prov, $exp]) {
                $held = max(0.0, $q['provision_held'][$c]); $diff = round($q['due'][$c] - $held, 2);
                if ($held > 0) { $entries[] = ['ledger_id' => $this->svc->sys($cid, $prov), 'debit' => $held]; }
                if ($diff > 0) { $entries[] = ['ledger_id' => $this->svc->sys($cid, $exp), 'debit' => $diff]; }
                if ($diff < 0) { $entries[] = ['ledger_id' => $this->svc->sys($cid, $exp), 'credit' => -$diff]; }
            }
            if ($payOut > 0) { $entries[] = ['ledger_id' => $acct->id, 'credit' => $payOut]; }
            if ($recover > 0) { $entries[] = ['ledger_id' => $this->svc->sys($cid, 'employee_advances'), 'credit' => $recover]; }
            $vid = null;
            if (count($entries) >= 2) {
                $vid = $this->svc->saveVoucher($cid, $userId, ['type' => 'journal', 'date' => $q['date'], 'sub_type' => 'adjusting', 'source_type' => 'settlement', 'source_id' => $e->id,
                    'entries' => $entries, 'narration' => "End-of-service settlement — {$e->name}"])->id;
            }
            if ($recover > 0) {   // close the advances the settlement cleared, oldest first
                $left = $recover;
                foreach (AccEmployeeAdvance::where('employee_id', $e->id)->where('status', 'open')->orderBy('given_on')->get() as $adv) {
                    $take = round(min($left, $adv->outstanding()), 2);
                    $adv->recovered = round($adv->recovered + $take, 2); $adv->status = $adv->outstanding() <= 0.004 ? 'closed' : 'open'; $adv->save();
                    $left = round($left - $take, 2);
                }
            }
            $e->update(['status' => 'left', 'left_on' => $q['date'], 'settled_on' => $q['date'], 'settlement_amount' => $payOut, 'settlement_voucher_id' => $vid]);
            return $e->fresh();
        });
    }
}
