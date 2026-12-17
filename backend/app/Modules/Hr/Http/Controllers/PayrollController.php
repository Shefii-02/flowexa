<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\HrPayrollItem;
use App\Modules\Hr\Models\HrPayrollRun;
use App\Modules\Hr\Support\PayrollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PayrollController extends Controller
{
    public function __construct(private readonly PayrollService $payroll) {}

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function guard(): void
    {
        $u = auth()->user();
        abort_unless(
            $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.leave.approve']),
            403, 'No payroll permission.',
        );
        // payroll runs are company-wide totals — a "my team only" role can't see them
        abort_if($u->hrScopeIds() !== null, 403, 'Payroll is company-wide; your role is set to “my team only”.');
    }

    public function runs(): JsonResponse
    {
        $this->guard();

        $runs = HrPayrollRun::where('company_id', $this->companyId())
            ->withCount('items')->with('generator:id,name', 'releaser:id,name')->orderByDesc('period')->orderBy('seq')->get();
        // what the Accounts payroll says about the same month (a separate record), so a "Paid" there and a "draft" here is visible, not a surprise
        $acc = \App\Modules\Hr\Support\PayrollCrossStatus::accounts($this->companyId(), $runs->pluck('period')->unique()->values()->all());

        return response()->json(['data' => $runs->map(fn ($r) => array_merge($r->toArray(), ['accounts_payroll' => (int) $r->seq === 0 ? ($acc[$r->period] ?? null) : null]))->values()]);
    }

    public function show(int $id): JsonResponse
    {
        $this->guard();

        $run = HrPayrollRun::where('company_id', $this->companyId())
            ->with('items.user:id,name,department', 'generator:id,name', 'releaser:id,name')->findOrFail($id);

        return response()->json(['data' => $run]);
    }

    /** POST /hr/payroll/runs { period: YYYY-MM } — generate or re-generate a draft run. */
    public function generate(Request $request): JsonResponse
    {
        $this->guard();
        $data = $request->validate(['period' => 'required|date_format:Y-m', 'allow_current' => 'nullable|boolean']);

        // payroll is for months that have happened: a future month has no attendance (everyone would be paid in full), and the current
        // month is unfinished — ask for an explicit yes
        $month = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $data['period']);
        if ($month->gt(now()->startOfMonth())) {
            throw ValidationException::withMessages(['period' => 'Payroll for ' . $month->format('F Y') . ' cannot be generated yet — that month has not started.']);
        }
        if ($month->isSameMonth(now()) && empty($data['allow_current'])) {
            throw ValidationException::withMessages([
                'period' => $month->format('F Y') . ' is not over yet (' . now()->format('d M') . ' today), so attendance and absences are incomplete.',
                'current_month' => ['1'],
            ]);
        }

        $run = $this->payroll->generate($this->companyId(), $data['period'], (int) auth()->id());

        return response()->json(['data' => $run], 201);
    }

    /** POST /hr/payroll/runs/supplementary { period, label?, people: [{ user_id, include_pay?, arrears?: [{label, amount}] }] } — new joiners / arrears after the regular run was released. */
    public function supplementary(Request $request): JsonResponse
    {
        $this->guard();
        $d = $request->validate([
            'period' => 'required|date_format:Y-m', 'label' => 'nullable|string|max:120',
            'people' => 'required|array|min:1|max:200', 'people.*.user_id' => 'required|integer', 'people.*.include_pay' => 'nullable|boolean', 'people.*.note' => 'nullable|string|max:255',
            'people.*.arrears' => 'nullable|array|max:10', 'people.*.arrears.*.label' => 'required_with:people.*.arrears|string|max:80', 'people.*.arrears.*.amount' => 'required_with:people.*.arrears|numeric|between:-10000000,10000000',
        ]);
        $run = $this->payroll->generateSupplementary($this->companyId(), $d['period'], $d['people'], $d['label'] ?: 'Supplementary', (int) auth()->id());
        return response()->json(['data' => $run, 'message' => 'Supplementary run created — review it, then release it.'], 201);
    }

    /** PATCH /hr/payroll/runs/{id} { notes } — edit the run's own note (draft or released). */
    public function updateRun(Request $request, int $id): JsonResponse
    {
        $this->guard();
        $data = $request->validate(['notes' => 'nullable|string|max:1000']);
        $run = HrPayrollRun::where('company_id', $this->companyId())->findOrFail($id);
        $run->update(['notes' => $data['notes'] ?? null]);

        return response()->json(['data' => $run->fresh()->load('generator:id,name', 'releaser:id,name')]);
    }

    /** DELETE /hr/payroll/runs/{id} — remove a DRAFT run (a released one must be reopened first). Incentives it had picked up become available again. */
    public function destroyRun(int $id): JsonResponse
    {
        $this->guard();
        $run = HrPayrollRun::where('company_id', $this->companyId())->findOrFail($id);
        if ($run->isReleased()) {
            throw ValidationException::withMessages(['payroll' => 'A released payroll cannot be deleted. Reopen it first.']);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($run) {
            \App\Modules\Hr\Models\HrIncentive::whereIn('payroll_item_id', $run->items()->pluck('id'))->update(['payroll_item_id' => null]);
            \App\Modules\Hr\Models\HrLeaveEncashment::whereIn('payroll_item_id', $run->items()->pluck('id'))->where('status', 'approved')->update(['payroll_item_id' => null]);
            \App\Modules\Accounts\Models\AccExpenseClaim::whereIn('payroll_item_id', $run->items()->pluck('id'))->where('status', 'approved')->update(['payroll_item_id' => null]);
            $run->items()->delete();
            $run->delete();
        });

        return response()->json(['message' => 'Payroll deleted.']);
    }

    /** POST /hr/payroll/runs/{id}/reopen — take a released run back to draft so it can be corrected; its incentives go back to approved (not paid). */
    public function reopen(int $id): JsonResponse
    {
        $this->guard();
        $run = HrPayrollRun::where('company_id', $this->companyId())->findOrFail($id);
        if (!$run->isReleased()) {
            throw ValidationException::withMessages(['payroll' => 'This payroll is not released.']);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($run) {
            \App\Modules\Hr\Models\HrIncentive::whereIn('payroll_item_id', $run->items()->pluck('id'))->where('status', 'paid')->update(['status' => 'approved']);
            \App\Modules\Hr\Models\HrLeaveEncashment::whereIn('payroll_item_id', $run->items()->pluck('id'))->where('status', 'paid')->update(['status' => 'approved']);
            \App\Modules\Accounts\Models\AccExpenseClaim::whereIn('payroll_item_id', $run->items()->pluck('id'))->where('status', 'paid')->update(['status' => 'approved', 'paid_at' => null]);
            $this->payroll->removeAccountingEntry($run);   // a reopened run is a draft again — the entry it booked is taken back
            $this->payroll->undoLoanRecoveries($run);
            $run->update(['status' => 'draft', 'released_by' => null, 'released_at' => null]);
        });

        return response()->json(['data' => $run->fresh()->load('items.user:id,name,department', 'generator:id,name', 'releaser:id,name')]);
    }

    /** POST /hr/payroll/runs/{id}/review { reviewed: bool } — mark a draft run as checked (the Review step of Generate → Review → Approve → Release), or clear it. */
    public function review(Request $request, int $id): JsonResponse
    {
        $this->guard();
        $run = HrPayrollRun::where('company_id', $this->companyId())->findOrFail($id);
        if ($run->isReleased()) { throw ValidationException::withMessages(['payroll' => 'This payroll is already released.']); }
        $on = $request->boolean('reviewed', true);
        $run->update(['reviewed_at' => $on ? now() : null, 'reviewed_by' => $on ? auth()->id() : null]);
        return response()->json(['data' => $run->fresh()]);
    }

    /** PATCH /hr/payroll/items/{id} — custom edit one staff member's pay line. */
    public function updateItem(Request $request, int $id): JsonResponse
    {
        $this->guard();

        $item = HrPayrollItem::whereHas('run', fn ($q) => $q->where('company_id', $this->companyId()))->findOrFail($id);
        if ($item->run->isReleased()) {
            throw ValidationException::withMessages(['payroll' => 'This run is released and cannot be edited.']);
        }

        $data = $request->validate([
            'base_pay'      => 'nullable|numeric|min:0',
            'overtime_pay'  => 'nullable|numeric|min:0',
            'incentive_pay' => 'nullable|numeric|min:0',
            'allowances'    => 'nullable|numeric|min:0',
            'deductions'    => 'nullable|numeric|min:0',
            'note'          => 'nullable|string|max:500',
            'adjustments'              => 'nullable|array',
            'adjustments.*.label'      => 'required_with:adjustments|string|max:80',
            'adjustments.*.amount'     => 'required_with:adjustments|numeric',
        ]);

        $item->fill($data);
        // remember hand-set amounts so a re-generate puts them back instead of recomputing over them
        $computed = $item->computed ?? [];
        foreach (['base_pay', 'overtime_pay', 'incentive_pay', 'deductions'] as $f) {
            if (array_key_exists($f, $data) && $data[$f] !== null && (float) $data[$f] !== (float) $item->getOriginal($f)) {
                $computed['overrides'][$f] = (float) $data[$f];
            }
        }
        $item->computed = $computed;
        $item->recompute();
        $item->save();

        $item->run->update(['totals' => $this->payroll->totals($item->run->fresh())]);

        return response()->json(['data' => $item->fresh()->load('user:id,name')]);
    }

    /** POST /hr/payroll/runs/{id}/release — lock the run + mark incentives paid. */
    public function release(int $id): JsonResponse
    {
        $this->guard();

        $run = HrPayrollRun::where('company_id', $this->companyId())->findOrFail($id);
        if ($run->isReleased()) {
            throw ValidationException::withMessages(['payroll' => 'Already released.']);
        }
        if (!$run->items()->exists()) {
            throw ValidationException::withMessages(['payroll' => 'This run has no pay lines — generate it first.']);
        }

        $released = $this->payroll->release($run, (int) auth()->id());
        return response()->json(['data' => $released, 'accounting' => $this->payroll->accountingNote]);
    }

    /** GET /hr/payroll/runs/{id}/compare-accounts — this run against the Accounts payroll of the same month, person by person, with which part differs. Read-only. */
    public function compareAccounts(int $id): JsonResponse
    {
        $this->guard();

        $run = HrPayrollRun::where('company_id', $this->companyId())->findOrFail($id);

        return response()->json(['data' => \App\Modules\Hr\Support\PayrollCompare::forRun($run)]);
    }

    /** GET /hr/payroll/runs/{id}/report — flat rows for export / a payslip view. */
    public function report(int $id): JsonResponse
    {
        $this->guard();

        $run = HrPayrollRun::where('company_id', $this->companyId())
            ->with('items.user:id,name,email,department')->findOrFail($id);

        $rows = $run->items->map(fn (HrPayrollItem $i) => [
            'staff'         => $i->user?->name,
            'department'    => $i->user?->department,
            'present_days'  => $i->present_days,
            'paid_leave'    => $i->paid_leave_days,
            'unpaid_leave'  => $i->unpaid_leave_days,
            'absent_days'   => $i->absent_days,
            'late_days'     => $i->late_days,
            'worked_hours'  => $i->worked_hours,
            'overtime_hours' => $i->overtime_hours,
            'base_pay'      => $i->base_pay,
            'overtime_pay'  => $i->overtime_pay,
            'incentive_pay' => $i->incentive_pay,
            'allowances'    => $i->allowances,
            'deductions'    => $i->deductions,
            'gross_pay'     => $i->gross_pay,
            'net_pay'       => $i->net_pay,
            'note'          => $i->note,
        ]);

        return response()->json([
            'period'   => $run->period,
            'status'   => $run->status,
            'released_at' => $run->released_at,
            'totals'   => $run->totals,
            'rows'     => $rows,
        ]);
    }

    /**
     * GET /hr/payroll/me?period=YYYY-MM — the caller's own payslip for that period (default:
     * latest released one). Only released runs are visible to staff — a draft's numbers aren't
     * final and admins may still edit them.
     */
    public function me(Request $request): JsonResponse
    {
        $companyId = $this->companyId();
        $userId = (int) auth()->id();

        $query = HrPayrollItem::where('company_id', $companyId)->where('user_id', $userId)
            ->whereHas('run', fn ($q) => $q->where('status', 'released'));

        if ($request->filled('period')) {
            $query->whereHas('run', fn ($q) => $q->where('period', $request->string('period')));
        }

        $item = $query->with('run:id,period,status,released_at')->latest('id')->first();

        return response()->json(['data' => $item]);
    }

    /** GET /hr/payroll/me/history — the caller's past released payslips, most recent first. */
    public function meHistory(): JsonResponse
    {
        $items = HrPayrollItem::where('company_id', $this->companyId())->where('user_id', auth()->id())
            ->whereHas('run', fn ($q) => $q->where('status', 'released'))
            ->with('run:id,period,status,released_at')
            ->get()
            ->sortByDesc(fn (HrPayrollItem $i) => $i->run->period)
            ->values();

        return response()->json(['data' => $items]);
    }
}
