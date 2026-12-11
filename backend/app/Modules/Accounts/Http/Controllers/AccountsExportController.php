<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Support\AccountsService;
use App\Support\AuditLog;
use App\Support\XlsxWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /accounts/export/vouchers?from=&to=&format=xlsx|tally — the vouchers of a period as an Excel workbook (a sheet of vouchers and a sheet of their ledger entries), or as a Tally
 * import file (XML). The Tally file carries each voucher's ledger entries; the ledgers (and their groups) must already exist in Tally under the same names.
 */
class AccountsExportController extends Controller
{
    public function __construct(private readonly AccountsService $svc) {}

    private const TALLY_TYPE = ['sales' => 'Sales', 'purchase' => 'Purchase', 'receipt' => 'Receipt', 'payment' => 'Payment', 'journal' => 'Journal', 'contra' => 'Contra', 'credit_note' => 'Credit Note', 'debit_note' => 'Debit Note', 'expense' => 'Journal', 'income' => 'Journal'];

    public function __invoke(Request $r)
    {
        $cid = (int) auth()->user()->company_id;
        [$fs, $fe] = $this->svc->fyRange($cid);
        $from = $r->query('from') ?: $fs; $to = $r->query('to') ?: $fe;
        $vs = DB::table('acc_vouchers as v')->leftJoin('acc_ledgers as p', 'p.id', '=', 'v.party_ledger_id')->where('v.company_id', $cid)->where('v.is_cancelled', false)->whereBetween('v.date', [$from, $to])
            ->where(fn ($q) => $q->whereNull('v.sub_type')->orWhere('v.sub_type', '!=', 'closing'))->orderBy('v.date')->orderBy('v.id')->limit(20000)->get(['v.id', 'v.date', 'v.number', 'v.type', 'p.name as party', 'v.narration', 'v.reference_no', 'v.total', 'v.taxable', 'v.cgst', 'v.sgst', 'v.igst']);
        $entries = DB::table('acc_entries as e')->join('acc_ledgers as l', 'l.id', '=', 'e.ledger_id')->whereIn('e.voucher_id', $vs->pluck('id'))->orderBy('e.id')->get(['e.voucher_id', 'l.name as ledger', 'e.debit', 'e.credit'])->groupBy('voucher_id');
        $format = $r->query('format') === 'tally' ? 'tally' : 'xlsx';
        AuditLog::record('data', 'exported', "Vouchers exported ({$format}) {$from} to {$to}: " . $vs->count(), ['count' => $vs->count()]);

        if ($format === 'tally') {
            $company = htmlspecialchars((string) ($this->svc->settings($cid)->legal_name ?: auth()->user()->company->name), ENT_XML1);
            $x = '<?xml version="1.0" encoding="UTF-8"?><ENVELOPE><HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER><BODY><IMPORTDATA><REQUESTDESC><REPORTNAME>Vouchers</REPORTNAME><STATICVARIABLES><SVCURRENTCOMPANY>' . $company . '</SVCURRENTCOMPANY></STATICVARIABLES></REQUESTDESC><REQUESTDATA>';
            foreach ($vs as $v) {
                $type = self::TALLY_TYPE[$v->type] ?? 'Journal';
                $x .= '<TALLYMESSAGE xmlns:UDF="TallyUDF"><VOUCHER VCHTYPE="' . $type . '" ACTION="Create" OBJVIEW="Accounting Voucher View"><DATE>' . date('Ymd', strtotime($v->date)) . '</DATE><VOUCHERTYPENAME>' . $type . '</VOUCHERTYPENAME><VOUCHERNUMBER>' . htmlspecialchars($v->number, ENT_XML1) . '</VOUCHERNUMBER>'
                    . '<NARRATION>' . htmlspecialchars((string) ($v->narration ?: $v->reference_no), ENT_XML1) . '</NARRATION>' . ($v->party ? '<PARTYLEDGERNAME>' . htmlspecialchars($v->party, ENT_XML1) . '</PARTYLEDGERNAME>' : '');
                foreach ($entries[$v->id] ?? [] as $e) {
                    $dr = (float) $e->debit > 0;   // Tally: a debit is "deemed positive" with a negative amount
                    $x .= '<ALLLEDGERENTRIES.LIST><LEDGERNAME>' . htmlspecialchars($e->ledger, ENT_XML1) . '</LEDGERNAME><ISDEEMEDPOSITIVE>' . ($dr ? 'Yes' : 'No') . '</ISDEEMEDPOSITIVE><AMOUNT>' . number_format($dr ? -(float) $e->debit : (float) $e->credit, 2, '.', '') . '</AMOUNT></ALLLEDGERENTRIES.LIST>';
                }
                $x .= '</VOUCHER></TALLYMESSAGE>';
            }
            $x .= '</REQUESTDATA></IMPORTDATA></BODY></ENVELOPE>';
            return response($x, 200, ['Content-Type' => 'application/xml; charset=utf-8', 'Content-Disposition' => 'attachment; filename="tally-vouchers-' . $from . '-to-' . $to . '.xml"']);
        }

        $v = [['Date', 'Number', 'Type', 'Party', 'Reference', 'Narration', 'Taxable', 'CGST', 'SGST', 'IGST', 'Total']]; $e = [['Date', 'Voucher', 'Type', 'Ledger', 'Debit', 'Credit']];
        foreach ($vs as $x) {
            $v[] = [$x->date, $x->number, $x->type, $x->party, $x->reference_no, $x->narration, (float) $x->taxable, (float) $x->cgst, (float) $x->sgst, (float) $x->igst, (float) $x->total];
            foreach ($entries[$x->id] ?? [] as $en) { $e[] = [$x->date, $x->number, $x->type, $en->ledger, (float) $en->debit ?: '', (float) $en->credit ?: '']; }
        }
        return XlsxWriter::make()->sheet('Vouchers', $v, ['widths' => [12, 14, 12, 26, 16, 36, 12, 10, 10, 10, 13], 'freeze' => [1, 0]])->sheet('Entries', $e, ['widths' => [12, 14, 12, 32, 13, 13], 'freeze' => [1, 0]])->download("vouchers-{$from}-to-{$to}.xlsx");
    }
}
