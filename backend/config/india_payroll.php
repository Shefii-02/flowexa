<?php

/*
| Statutory payroll rates used by Accounts payroll. They are kept here (not in code) so a change in law is a one-line edit.
| Check these against the current EPFO / ESIC notifications before relying on them for filings.
*/
return [
    // Provident fund — employee 12% of PF wages; the employer also pays 12% (3.67% EPF + 8.33% EPS; the split matters for the return, not for the books).
    'pf_rate' => 12.0,
    'pf_wage_ceiling' => 15000.0,   // PF wages are capped here unless the employee is set to "PF on full wages"

    // Employees' State Insurance — only while monthly gross wages are at or below the ceiling.
    'esi_employee_rate' => 0.75,
    'esi_employer_rate' => 3.25,
    'esi_wage_ceiling' => 21000.0,

    // Gratuity (Payment of Gratuity Act): 15 days of last-drawn basic for every year of service, on a 26-day month; payable after 5 years.
    'gratuity_days' => 15,
    'gratuity_month_days' => 26,
    'gratuity_min_years' => 5,
    'gratuity_cap' => 2000000.0,    // tax-free / statutory ceiling

    // TDS on salary — new-regime slabs used by the "estimate" helper (income tax is a projection; the monthly figure stored on the employee is what is deducted).
    'tds' => [
        'standard_deduction' => 75000.0,
        'rebate_limit' => 1200000.0,     // no tax up to this taxable income (section 87A)
        'cess' => 4.0,
        'slabs' => [   // [upto, rate %]
            [400000, 0], [800000, 5], [1200000, 10], [1600000, 15], [2000000, 20], [2400000, 25], [PHP_INT_MAX, 30],
        ],
    ],
];
