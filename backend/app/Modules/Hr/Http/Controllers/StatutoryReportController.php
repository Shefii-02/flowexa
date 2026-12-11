<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\HrPayrollRun;
use Illuminate\Http\JsonResponse;

/** GET /hr/payroll/runs/{id}/statutory — PF, ESI and professional tax per person for one payroll run, from the amounts already computed on each payslip. */
class StatutoryReportController extends Controller
{
    public function show(int $id): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless(($u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.leave.approve'])) && $u->hrScopeIds() === null, 403, 'No payroll permission.');
        $run = HrPayrollRun::where('company_id', $u->company_id)->with('items.user:id,name')->findOrFail($id);

        $rows = $run->items->map(function ($i) {
            $s = (array) (($i->computed['statutory'] ?? null) ?: []);
            return ['name' => $i->user?->name, 'gross' => (float) $i->gross_pay,
                'pf_employee' => (float) ($s['pf_employee'] ?? 0), 'pf_employer' => (float) ($s['pf_employer'] ?? 0),
                'esi_employee' => (float) ($s['esi_employee'] ?? 0), 'esi_employer' => (float) ($s['esi_employer'] ?? 0), 'pt' => (float) ($s['professional_tax'] ?? 0)];
        })->filter(fn ($r) => $r['pf_employee'] + $r['esi_employee'] + $r['pt'] + $r['pf_employer'] + $r['esi_employer'] > 0)->values();
        $total = fn (string $k) => round($rows->sum($k), 2);

        return response()->json(['run' => ['id' => $run->id, 'period' => $run->period, 'status' => $run->status], 'rows' => $rows,
            'totals' => ['pf_employee' => $total('pf_employee'), 'pf_employer' => $total('pf_employer'), 'esi_employee' => $total('esi_employee'), 'esi_employer' => $total('esi_employer'), 'pt' => $total('pt')]]);
    }
}
