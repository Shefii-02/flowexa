<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\HrPayrollRun;
use App\Modules\Hr\Models\HrStaffProfile;
use Illuminate\Http\JsonResponse;

/** GET /hr/payroll/runs/{id}/statutory — PF, ESI and professional tax per person for one payroll run, from the amounts already computed on each payslip. */
class StatutoryReportController extends Controller
{
    private function run(int $id): HrPayrollRun
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless(($u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.leave.approve'])) && $u->hrScopeIds() === null, 403, 'No payroll permission.');
        return HrPayrollRun::where('company_id', $u->company_id)->with('items.user:id,name')->findOrFail($id);
    }

    public function show(int $id): JsonResponse
    {
        $run = $this->run($id);
        $ids = HrStaffProfile::where('company_id', $run->company_id)->whereIn('user_id', $run->items->pluck('user_id'))->get(['user_id', 'uan', 'esi_ip_number', 'pf_applicable', 'esi_applicable'])->keyBy('user_id');

        $rows = $run->items->map(function ($i) {
            $s = (array) (($i->computed['statutory'] ?? null) ?: []);
            return ['name' => $i->user?->name, 'gross' => (float) $i->gross_pay,
                'pf_employee' => (float) ($s['pf_employee'] ?? 0), 'pf_employer' => (float) ($s['pf_employer'] ?? 0),
                'esi_employee' => (float) ($s['esi_employee'] ?? 0), 'esi_employer' => (float) ($s['esi_employer'] ?? 0), 'pt' => (float) ($s['professional_tax'] ?? 0)];
        })->filter(fn ($r) => $r['pf_employee'] + $r['esi_employee'] + $r['pt'] + $r['pf_employer'] + $r['esi_employer'] > 0)->values();
        $total = fn (string $k) => round($rows->sum($k), 2);

        $missing = ['uan' => $run->items->filter(fn ($i) => (float) (($i->computed['statutory'] ?? [])['pf_employee'] ?? 0) > 0 && empty($ids[$i->user_id]->uan))->map(fn ($i) => $i->user?->name)->values(),
            'esi' => $run->items->filter(fn ($i) => (float) (($i->computed['statutory'] ?? [])['esi_employee'] ?? 0) > 0 && empty($ids[$i->user_id]->esi_ip_number))->map(fn ($i) => $i->user?->name)->values()];

        return response()->json(['missing_ids' => $missing, 'run' => ['id' => $run->id, 'period' => $run->period, 'status' => $run->status], 'rows' => $rows,
            'totals' => ['pf_employee' => $total('pf_employee'), 'pf_employer' => $total('pf_employer'), 'esi_employee' => $total('esi_employee'), 'esi_employer' => $total('esi_employer'), 'pt' => $total('pt')]]);
    }

    /** One member's ECR v2 line. EPF wages = what the employee's 12% was taken on; EPS wages cap at ₹15,000 (EPS 8.33%); the employer's 12% minus EPS is the EPF/EPS difference. */
    public static function ecrLine(string $uan, string $name, float $gross, float $pfEmployee, float $pfEmployer, int $ncpDays): string
    {
        $epfWages = (int) round($pfEmployee / 0.12);
        $epsWages = min($epfWages, 15000);
        $eps = (int) round($epsWages * 0.0833);
        return implode('#~#', [$uan, mb_strtoupper(trim(preg_replace('/[^A-Za-z .]/', '', $name))), (int) round($gross), $epfWages, $epsWages, $epsWages, (int) round($pfEmployee), $eps, max(0, (int) round($pfEmployer) - $eps), $ncpDays, 0]);
    }

    /**
     * GET /hr/payroll/runs/{id}/ecr — the EPFO ECR text file (version 2, "#~#" separated, one member per line, whole rupees) for the run's PF members.
     * EPF wages = the wage the employee's 12% was taken on; EPS wages are capped at ₹15,000 and EPS is 8.33% of them; the employer's remaining 12% share is the EPF/EPS difference.
     * Members without a UAN are listed in the file header comment of the response so they can be fixed — they are left out of the file (EPFO rejects blank UANs).
     */
    public function ecr(int $id)
    {
        $run = $this->run($id);
        $profiles = HrStaffProfile::where('company_id', $run->company_id)->whereIn('user_id', $run->items->pluck('user_id'))->get()->keyBy('user_id');
        $lines = []; $skipped = [];
        foreach ($run->items as $i) {
            $s = (array) (($i->computed['statutory'] ?? null) ?: []);
            $pfEmp = (float) ($s['pf_employee'] ?? 0);
            if ($pfEmp <= 0) { continue; }
            $uan = trim((string) ($profiles[$i->user_id]->uan ?? ''));
            if ($uan === '') { $skipped[] = $i->user?->name; continue; }
            $lines[] = self::ecrLine($uan, (string) $i->user?->name, (float) $i->gross_pay, $pfEmp, (float) ($s['pf_employer'] ?? $pfEmp), (int) $i->absent_days + (int) ceil((float) $i->unpaid_leave_days));
        }
        return response(implode("\r\n", $lines), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Content-Disposition' => 'attachment; filename="ECR-' . $run->period . '.txt"', 'X-Skipped-No-UAN' => implode(', ', array_filter($skipped))]);
    }

    /**
     * GET /hr/payroll/runs/{id}/esi — the ESIC monthly contribution upload (CSV): IP number, name, days paid, total monthly wages, reason code (0, or 1 when no days were paid)
     * and last working day (for people leaving this month). Members without an IP number are left out.
     */
    public function esi(int $id)
    {
        $run = $this->run($id);
        $profiles = HrStaffProfile::where('company_id', $run->company_id)->whereIn('user_id', $run->items->pluck('user_id'))->get()->keyBy('user_id');
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['IP Number', 'IP Name', 'No of Days for which wages paid/payable during the month', 'Total Monthly Wages', 'Reason Code for Zero workings days(numeric only; provide 0 for all other reasons)', 'Last Working Day (Format DD/MM/YYYY or DD-MM-YYYY)']);
        foreach ($run->items as $i) {
            $s = (array) (($i->computed['statutory'] ?? null) ?: []);
            $ip = trim((string) ($profiles[$i->user_id]->esi_ip_number ?? ''));
            if ((float) ($s['esi_employee'] ?? 0) <= 0 || $ip === '') { continue; }
            $days = (float) $i->present_days + (float) $i->paid_leave_days;
            $last = ($i->computed['final_settlement'] ?? false) && !empty($i->computed['last_working_day']) ? \Illuminate\Support\Carbon::parse($i->computed['last_working_day'])->format('d/m/Y') : '';
            fputcsv($out, [$ip, $i->user?->name, rtrim(rtrim(number_format($days, 1, '.', ''), '0'), '.') ?: '0', (int) round((float) $i->gross_pay), $days <= 0 ? 1 : 0, $last]);
        }
        rewind($out);
        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="ESI-' . $run->period . '.csv"']);
    }
}
