<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Loans & advances recovered through payroll: the monthly instalment is deducted on each payslip until the balance reaches zero (see PayrollService). */
class HrLoanController extends Controller
{
    private function guard(): array
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless($u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('hr.manage'), 403, 'No HR permission.');
        return [(int) $u->company_id, $u->hrScopeIds(), $u];
    }

    public function index(): JsonResponse
    {
        [$cid, $scope] = $this->guard();
        $rows = DB::table('hr_loans as l')->join('users as u', 'u.id', '=', 'l.user_id')->where('l.company_id', $cid)->when($scope !== null, fn ($q) => $q->whereIn('l.user_id', $scope))
            ->orderByRaw("l.status = 'active' desc")->orderByDesc('l.id')->get(['l.*', 'u.name']);
        return response()->json(['data' => $rows]);
    }

    public function store(Request $r): JsonResponse
    {
        [$cid, $scope, $u] = $this->guard();
        $d = $r->validate(['user_id' => 'required|integer', 'kind' => 'required|in:advance,loan', 'amount' => 'required|numeric|min:1', 'monthly_deduction' => 'required|numeric|min:1',
            'issued_on' => 'nullable|date', 'note' => 'nullable|string|max:255']);
        abort_unless(DB::table('users')->where('company_id', $cid)->where('id', $d['user_id'])->exists(), 422, 'Unknown employee.');
        abort_if($scope !== null && !in_array((int) $d['user_id'], $scope, true), 403, 'Not one of your people.');
        $d['monthly_deduction'] = min($d['monthly_deduction'], $d['amount']);
        $id = DB::table('hr_loans')->insertGetId($d + ['company_id' => $cid, 'balance' => $d['amount'], 'status' => 'active', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['data' => DB::table('hr_loans')->find($id)], 201);
    }

    /** Change the instalment, or close (write off) a loan. */
    public function update(Request $r, int $id): JsonResponse
    {
        [$cid, $scope] = $this->guard();
        $loan = DB::table('hr_loans')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($loan && ($scope === null || in_array((int) $loan->user_id, $scope, true)), 404);
        $d = $r->validate(['monthly_deduction' => 'nullable|numeric|min:1', 'status' => 'nullable|in:active,closed', 'note' => 'nullable|string|max:255']);
        DB::table('hr_loans')->where('id', $id)->update(array_filter($d, fn ($v) => $v !== null) + ['updated_at' => now()]);
        return response()->json(['data' => DB::table('hr_loans')->find($id)]);
    }

    public function destroy(int $id): JsonResponse
    {
        [$cid, $scope] = $this->guard();
        $loan = DB::table('hr_loans')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($loan && ($scope === null || in_array((int) $loan->user_id, $scope, true)), 404);
        abort_if((float) $loan->balance < (float) $loan->amount, 422, 'Part of this has already been recovered — close it instead of deleting.');
        DB::table('hr_loans')->where('id', $id)->delete();
        return response()->json(['message' => 'Deleted.']);
    }
}
