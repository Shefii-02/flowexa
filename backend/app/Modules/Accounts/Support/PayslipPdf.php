<?php

namespace App\Modules\Accounts\Support;

use App\Models\Company;
use App\Modules\Accounts\Models\AccPayrollLine;
use App\Modules\Accounts\Models\AccPayrollRun;
use App\Modules\Accounts\Models\AccSetting;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Payslips (one page per employee) and the salary register for a payroll run. */
class PayslipPdf
{
    private function inr(float $v): string
    {
        return '₹ ' . number_format($v, 2);
    }

    private function lines(AccPayrollRun $run, ?int $lineId)
    {
        return AccPayrollLine::with('employee')->where('run_id', $run->id)->when($lineId, fn ($q) => $q->where('id', $lineId))->get()->sortBy(fn ($l) => $l->employee?->name);
    }

    /** @return string PDF bytes */
    public function render(AccPayrollRun $run, ?int $lineId = null): string
    {
        $company = Company::find($run->company_id);
        $set = AccSetting::where('company_id', $run->company_id)->first();
        $name = $set?->legal_name ?: $company?->name ?: 'Company';
        $month = Carbon::createFromFormat('Y-m-d', $run->period . '-01')->format('F Y');

        $pages = [];
        foreach ($this->lines($run, $lineId) as $l) {
            $e = $l->employee;
            $earn = [['Basic', $l->basic], ['Allowances', $l->allowance], ['Commission', $l->commission]];
            $ded = [['Unpaid days (' . rtrim(rtrim(number_format($l->unpaid_days, 1), '0'), '.') . ')', $l->unpaid_deduction], ['Provident fund (employee)', $l->pf_employee], ['ESI (employee)', $l->esi_employee],
                    ['Professional tax', $l->professional_tax], ['TDS on salary', $l->tds], ['Advance / loan recovery', $l->advance_recovery], ['Other deductions', $l->other_deductions]];
            $rows = fn (array $set) => implode('', array_map(fn ($r) => $r[1] > 0 ? '<tr><td>' . e($r[0]) . '</td><td class="r">' . $this->inr((float) $r[1]) . '</td></tr>' : '', $set));
            $gross = (float) ($l->basic + $l->allowance + $l->commission);
            $totalDed = (float) ($l->unpaid_deduction + $l->pf_employee + $l->esi_employee + $l->professional_tax + $l->tds + $l->advance_recovery + $l->other_deductions);
            $employer = ($l->pf_employer > 0 || $l->esi_employer > 0)
                ? '<p class="muted">Employer contributions (not deducted from pay): PF ' . $this->inr((float) $l->pf_employer) . ' · ESI ' . $this->inr((float) $l->esi_employer) . '</p>' : '';
            $pages[] = '<div class="page"><h1>' . e($name) . '</h1><p class="muted">Payslip for ' . e($month) . '</p>'
                . '<table class="info"><tr><td><b>' . e($e?->name) . '</b><br>' . e(implode(' · ', array_filter([$e?->code, $e?->designation]))) . '</td>'
                . '<td class="r muted">' . ($e?->uan ? 'UAN ' . e($e->uan) . '<br>' : '') . ($e?->pan ? 'PAN ' . e($e->pan) . '<br>' : '') . ($e?->esic_no ? 'ESIC ' . e($e->esic_no) : '') . '</td></tr></table>'
                . '<table class="cols"><tr><td class="half"><h3>Earnings</h3><table class="t">' . $rows($earn) . '<tr class="tot"><td>Gross earnings</td><td class="r">' . $this->inr($gross) . '</td></tr></table></td>'
                . '<td class="half"><h3>Deductions</h3><table class="t">' . $rows($ded) . '<tr class="tot"><td>Total deductions</td><td class="r">' . $this->inr($totalDed) . '</td></tr></table></td></tr></table>'
                . '<p class="net">Net pay: ' . $this->inr((float) $l->net) . '</p>' . $employer
                . '<p class="muted small">This is a computer-generated payslip.</p></div>';
        }
        if (!$pages) { $pages[] = '<div class="page"><p>No pay lines in this run.</p></div>'; }

        $css = 'body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#111}h1{font-size:18px;margin:0}h3{font-size:12px;margin:10px 0 4px;border-bottom:1px solid #ddd;padding-bottom:3px}'
            . '.muted{color:#666}.small{font-size:9px}.r{text-align:right}.page{page-break-after:always}.page:last-child{page-break-after:auto}'
            . 'table{width:100%;border-collapse:collapse}.t td{padding:3px 0}.tot td{border-top:1px solid #999;font-weight:bold;padding-top:5px}.cols td.half{width:50%;vertical-align:top;padding-right:12px}'
            . '.info{margin:10px 0}.info td{vertical-align:top}.net{font-size:15px;font-weight:bold;margin:14px 0 4px;padding:8px;background:#f1f5f9}';
        $options = new Options(); $options->set('isRemoteEnabled', false); $options->set('defaultFont', 'DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->loadHtml('<html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>' . implode('', $pages) . '</body></html>');
        $pdf->setPaper('A4');
        $pdf->render();
        return $pdf->output();
    }

    /** @return array<int, array<int, string|float>> header + one row per employee + totals */
    public function register(AccPayrollRun $run): array
    {
        $head = ['Code', 'Name', 'Designation', 'UAN', 'PAN', 'Basic', 'Allowances', 'Commission', 'Unpaid days', 'Unpaid deduction', 'PF (employee)', 'PF (employer)', 'ESI (employee)', 'ESI (employer)',
                 'Professional tax', 'TDS', 'Advance recovery', 'Other deductions', 'Net pay', 'Gratuity accrual'];
        $keys = ['basic', 'allowance', 'commission', 'unpaid_days', 'unpaid_deduction', 'pf_employee', 'pf_employer', 'esi_employee', 'esi_employer', 'professional_tax', 'tds', 'advance_recovery', 'other_deductions', 'net', 'gratuity_accrual'];
        $rows = [$head]; $tot = array_fill_keys($keys, 0.0);
        foreach ($this->lines($run, null) as $l) {
            $e = $l->employee;
            $rows[] = array_merge([$e?->code, $e?->name, $e?->designation, $e?->uan, $e?->pan], array_map(fn ($k) => (float) $l->{$k}, $keys));
            foreach ($keys as $k) { $tot[$k] += (float) $l->{$k}; }
        }
        $rows[] = array_merge(['', 'TOTAL', '', '', ''], array_map(fn ($k) => round($tot[$k], 2), $keys));
        return $rows;
    }
}
