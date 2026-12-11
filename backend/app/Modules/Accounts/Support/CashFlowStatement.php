<?php

namespace App\Modules\Accounts\Support;

use Illuminate\Support\Facades\DB;

/**
 * Cash flow statement (direct method): every movement on a cash or bank ledger in the period, grouped by what the other side of the voucher was — customers, suppliers,
 * expenses, taxes, fixed assets, loans and capital — into operating, investing and financing. Transfers between your own cash and bank accounts (contra) are left out.
 * The closing figure is checked against the cash + bank balances in the books.
 */
class CashFlowStatement
{
    public function __construct(private readonly AccountsService $acc) {}

    /** group → [section, label] by the ledger on the other side of the voucher */
    private const MAP = [
        'debtor' => ['operating', 'Receipts from customers'], 'creditor' => ['operating', 'Payments to suppliers'],
        'sales' => ['operating', 'Cash sales'], 'direct_income' => ['operating', 'Other operating income'], 'indirect_income' => ['operating', 'Other income received'], 'non_operating_income' => ['operating', 'Other income received'],
        'purchase' => ['operating', 'Cash purchases'], 'direct_expense' => ['operating', 'Operating expenses paid'], 'indirect_expense' => ['operating', 'Operating expenses paid'], 'non_operating_expense' => ['operating', 'Operating expenses paid'],
        'payroll' => ['operating', 'Salaries paid'], 'accrued' => ['operating', 'Operating expenses paid'], 'prepaid' => ['operating', 'Operating expenses paid'],
        'gst_output' => ['operating', 'GST and taxes paid'], 'gst_input' => ['operating', 'GST and taxes paid'], 'tds' => ['operating', 'GST and taxes paid'],
        'fixed_asset' => ['investing', 'Fixed assets bought or sold'], 'intangible' => ['investing', 'Fixed assets bought or sold'], 'inventory' => ['operating', 'Inventory'],
        'capital' => ['financing', 'Capital introduced or drawn'], 'retained' => ['financing', 'Capital introduced or drawn'], 'loan' => ['financing', 'Loans taken or repaid'], 'long_term_loan' => ['financing', 'Loans taken or repaid'],
    ];

    public function build(int $cid, string $from, string $to): array
    {
        $cashIds = DB::table('acc_ledgers')->where('company_id', $cid)->whereIn('group', ['cash', 'bank'])->pluck('id')->all();
        $closing = DB::table('acc_vouchers')->where('company_id', $cid)->where('sub_type', 'closing')->pluck('id')->all();
        $balAt = fn (string $asOf) => round(collect($this->acc->balances($cid, $asOf))->filter(fn ($b) => in_array($b['ledger']->group, ['cash', 'bank'], true))->sum('balance'), 2);
        $opening = $balAt(\Illuminate\Support\Carbon::parse($from)->subDay()->toDateString());

        $lines = [];
        if ($cashIds) {
            $vouchers = DB::table('acc_entries as e')->join('acc_vouchers as v', 'v.id', '=', 'e.voucher_id')->where('e.company_id', $cid)->whereIn('e.ledger_id', $cashIds)->whereBetween('e.date', [$from, $to])
                ->where('v.type', '!=', 'contra')->whereNotIn('v.id', $closing)->groupBy('e.voucher_id')->selectRaw('e.voucher_id, SUM(e.debit) money_in, SUM(e.credit) money_out')->get();
            foreach ($vouchers as $v) {
                // the other side of the voucher decides where this movement goes: the biggest non-cash entry
                $other = DB::table('acc_entries as e')->join('acc_ledgers as l', 'l.id', '=', 'e.ledger_id')->where('e.voucher_id', $v->voucher_id)->whereNotIn('e.ledger_id', $cashIds)
                    ->selectRaw('l.group g, SUM(e.debit + e.credit) amt')->groupBy('l.group')->orderByDesc('amt')->first();
                [$section, $label] = self::MAP[$other->g ?? ''] ?? ['operating', 'Other receipts and payments'];
                $k = $section . '|' . $label;
                $lines[$k] ??= ['section' => $section, 'label' => $label, 'in' => 0.0, 'out' => 0.0];
                $lines[$k]['in'] += (float) $v->money_in; $lines[$k]['out'] += (float) $v->money_out;
            }
        }
        $sections = ['operating' => [], 'investing' => [], 'financing' => []]; $totals = ['operating' => 0.0, 'investing' => 0.0, 'financing' => 0.0];
        foreach ($lines as $l) {
            $net = round($l['in'] - $l['out'], 2);
            $sections[$l['section']][] = ['label' => $l['label'], 'in' => round($l['in'], 2), 'out' => round($l['out'], 2), 'net' => $net];
            $totals[$l['section']] = round($totals[$l['section']] + $net, 2);
        }
        foreach ($sections as $k => $rows) { usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']); $sections[$k] = $rows; }
        $net = round(array_sum($totals), 2);
        $closingBooks = $balAt($to);
        return ['from' => $from, 'to' => $to, 'opening' => $opening, 'sections' => $sections, 'totals' => $totals, 'net_change' => $net, 'closing' => round($opening + $net, 2),
                'closing_in_books' => $closingBooks, 'reconciles' => abs(($opening + $net) - $closingBooks) < 0.01];
    }
}
