<?php

namespace App\Support;

/** PF, ESI and professional tax for one month of one person, from the rates in config/india_payroll.php (the same rules Accounts payroll uses). */
class IndiaStatutory
{
    /**
     * @param float $basicWage  the basic pay actually earned this month
     * @param float $grossWage  wages actually earned this month (ESI is on this)
     * @param float $contractualGross  the monthly salary terms (ESI applies while these are within the ceiling)
     * @return array{pf_employee:float,pf_employer:float,esi_employee:float,esi_employer:float,professional_tax:float,total_employee:float}
     */
    public static function monthly(float $basicWage, float $grossWage, float $contractualGross, bool $pf, bool $pfCapWage, bool $esi, float $professionalTax): array
    {
        $cfg = config('india_payroll');
        $pfWage = $pf ? ($pfCapWage ? min($basicWage, (float) $cfg['pf_wage_ceiling']) : $basicWage) : 0.0;
        $pfEmp = round(max(0, $pfWage) * $cfg['pf_rate'] / 100, 2);
        $esiOn = $esi && $contractualGross <= (float) $cfg['esi_wage_ceiling'];
        $esiEmp = $esiOn ? round(max(0, $grossWage) * $cfg['esi_employee_rate'] / 100, 2) : 0.0;
        $esiEr = $esiOn ? round(max(0, $grossWage) * $cfg['esi_employer_rate'] / 100, 2) : 0.0;
        $pt = $grossWage > 0 ? round($professionalTax, 2) : 0.0;
        return ['pf_employee' => $pfEmp, 'pf_employer' => $pfEmp, 'esi_employee' => $esiEmp, 'esi_employer' => $esiEr, 'professional_tax' => $pt, 'total_employee' => round($pfEmp + $esiEmp + $pt, 2)];
    }
}
