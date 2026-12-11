<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\AccVoucher;
use Carbon\Carbon;

/**
 * Builds the JSON files the GST portal's offline tools accept — GSTR-1 (outward supplies) and GSTR-3B (summary return) — from the books.
 * Each builder returns [file, warnings]: the warnings list what the books could not say (missing GSTIN / HSN, unregistered credit notes …)
 * so it can be fixed before filing. Check the file on the portal's own utility before submitting; it is a convenience, not a filing.
 */
class GstReturns
{
    public function __construct(private readonly AccountsService $acc) {}

    private function fp(string $to): string { return Carbon::parse($to)->format('mY'); }
    private function r2(float $v): float { return round($v, 2); }

    /** Two-digit state code of a voucher's place of supply: its own, else the buyer's, else the GSTIN prefix, else the company's. */
    private function pos(AccVoucher $v, string $companyState): string
    {
        $p = $v->place_of_supply ?: $v->party?->state_code ?: ($v->party?->gstin ? substr($v->party->gstin, 0, 2) : null) ?: $companyState;
        return str_pad(preg_replace('/\D/', '', (string) $p) ?: $companyState, 2, '0', STR_PAD_LEFT);
    }

    /** The invoice lines grouped by GST rate, the way the portal wants them. */
    private function itms(AccVoucher $v): array
    {
        $by = [];
        foreach ($v->items as $it) {
            $k = (string) $it->gst_rate;
            $by[$k] ??= ['rt' => (float) $it->gst_rate, 'txval' => 0.0, 'iamt' => 0.0, 'camt' => 0.0, 'samt' => 0.0, 'csamt' => 0.0];
            $by[$k]['txval'] += $it->amount; $by[$k]['iamt'] += $it->igst; $by[$k]['camt'] += $it->cgst; $by[$k]['samt'] += $it->sgst;
        }
        ksort($by, SORT_NUMERIC);
        $out = []; $n = 0;
        foreach ($by as $d) { $out[] = ['num' => ++$n, 'itm_det' => array_map(fn ($x) => $this->r2((float) $x), $d)]; }
        return $out;
    }

    /** @return array{0: array<string,mixed>, 1: string[]} */
    public function gstr1(int $cid, string $from, string $to): array
    {
        $set = $this->acc->settings($cid);
        $warn = [];
        if (! $set->gstin) { $warn[] = 'Your company GSTIN is not set (Accounts → Settings) — it is required in the file.'; }
        if (! $set->gst_registered) { $warn[] = 'The company is marked as not GST registered.'; }
        $state = str_pad(preg_replace('/\D/', '', (string) ($set->state_code ?: substr((string) $set->gstin, 0, 2))) ?: '00', 2, '0', STR_PAD_LEFT);

        $vs = AccVoucher::with(['party:id,name,gstin,state_code', 'items'])->where('company_id', $cid)->where('is_cancelled', false)->whereBetween('date', [$from, $to])
            ->whereIn('type', ['sales', 'income', 'credit_note'])->orderBy('date')->orderBy('id')->get();
        $sales = $vs->filter(fn ($x) => AccountsService::isTaxableSupply($x)); $notes = $vs->where('type', 'credit_note');   // untaxed other income is not a supply

        $b2b = []; $b2cl = []; $b2cs = [];
        foreach ($sales as $v) {
            if ($v->items->isEmpty()) { $warn[] = "{$v->number} has no item lines, so it is left out."; continue; }
            $pos = $this->pos($v, $state);
            $inv = ['inum' => $v->number, 'idt' => $v->date->format('d-m-Y'), 'val' => $this->r2((float) $v->total), 'pos' => $pos, 'rchrg' => 'N', 'inv_typ' => 'R', 'itms' => $this->itms($v)];
            if ($v->party?->gstin) {
                $b2b[$v->party->gstin][] = $inv;
            } elseif ($pos !== $state && $v->total > 250000) {   // big inter-state sale to an unregistered buyer: listed invoice by invoice
                $b2cl[$pos][] = ['inum' => $inv['inum'], 'idt' => $inv['idt'], 'val' => $inv['val'], 'itms' => $inv['itms']];
            } else {   // the rest is summarised by state and rate
                foreach ($inv['itms'] as $i) {
                    $d = $i['itm_det']; $k = $pos . '|' . $d['rt'];
                    $b2cs[$k] ??= ['sply_ty' => $pos === $state ? 'INTRA' : 'INTER', 'rt' => $d['rt'], 'typ' => 'OE', 'pos' => $pos, 'txval' => 0.0, 'iamt' => 0.0, 'camt' => 0.0, 'samt' => 0.0, 'csamt' => 0.0];
                    foreach (['txval', 'iamt', 'camt', 'samt'] as $f) { $b2cs[$k][$f] += $d[$f]; }
                }
            }
        }

        $cdnr = []; $unreg = 0;
        foreach ($notes as $v) {
            if (! $v->party?->gstin) { $unreg++; continue; }
            $cdnr[$v->party->gstin][] = ['ntty' => 'C', 'nt_num' => $v->number, 'nt_dt' => $v->date->format('d-m-Y'), 'val' => $this->r2((float) $v->total),
                'pos' => $this->pos($v, $state), 'rchrg' => 'N', 'inv_typ' => 'R', 'itms' => $this->itms($v)];
        }
        if ($unreg) { $warn[] = "{$unreg} credit note(s) to buyers without a GSTIN are not in the file (they go in the unregistered credit-note table — add them on the portal)."; }

        // HSN summary of what was sold, net of credit notes (same figures as the GST report)
        $g = $this->acc->gst($cid, $from, $to);
        $hsn = []; $n = 0; $noHsn = 0;
        foreach ($g['hsn'] as $h) {
            if ($h['hsn'] === '—') { $noHsn++; continue; }
            $hsn[] = ['num' => ++$n, 'hsn_sc' => (string) $h['hsn'], 'desc' => '', 'uqc' => 'NOS', 'qty' => $this->r2((float) $h['qty']), 'rt' => (float) $h['gst_rate'],
                'txval' => $this->r2($h['taxable']), 'iamt' => $this->r2($h['igst']), 'camt' => $this->r2($h['cgst']), 'samt' => $this->r2($h['sgst']), 'csamt' => 0,
                'val' => $this->r2($h['taxable'] + $h['igst'] + $h['cgst'] + $h['sgst'])];
        }
        if ($noHsn) { $warn[] = 'Some sold items have no HSN/SAC code — they are missing from the HSN summary (the portal requires it).'; }

        $fmtB2b = fn () => collect($b2b)->map(fn ($inv, $ctin) => ['ctin' => $ctin, 'inv' => $inv])->values()->all();
        $file = array_filter([
            'gstin' => $set->gstin, 'fp' => $this->fp($to), 'version' => 'GST3.0.4', 'hash' => 'hash',
            'b2b' => $fmtB2b(),
            'b2cl' => collect($b2cl)->map(fn ($inv, $pos) => ['pos' => (string) $pos, 'inv' => $inv])->values()->all(),
            'b2cs' => collect($b2cs)->map(fn ($x) => array_map(fn ($v) => is_float($v) ? $this->r2($v) : $v, $x))->values()->all(),
            'cdnr' => collect($cdnr)->map(fn ($nt, $ctin) => ['ctin' => $ctin, 'nt' => $nt])->values()->all(),
            'hsn' => $hsn ? ['data' => $hsn] : null,
        ], fn ($v) => $v !== null && $v !== []);
        $file += ['gstin' => $set->gstin, 'fp' => $this->fp($to)];

        return [$file, $warn];
    }

    /** @return array{0: array<string,mixed>, 1: string[]} */
    public function gstr3b(int $cid, string $from, string $to): array
    {
        $set = $this->acc->settings($cid);
        $g = $this->acc->gst($cid, $from, $to);
        $warn = [];
        if (! $set->gstin) { $warn[] = 'Your company GSTIN is not set (Accounts → Settings) — it is required in the file.'; }

        $taxed = array_filter($g['by_rate'], fn ($r) => (float) $r['gst_rate'] > 0);
        $nil = array_filter($g['by_rate'], fn ($r) => (float) $r['gst_rate'] <= 0);
        $sum = fn (array $rows, string $k) => $this->r2((float) array_sum(array_column($rows, $k)));
        $o = $g['summary']['outward']; $i = $g['summary']['itc'];

        $file = [
            'gstin' => $set->gstin, 'ret_period' => $this->fp($to),
            'sup_details' => [
                'osup_det' => ['txval' => $sum($taxed, 'taxable'), 'iamt' => $o['igst'], 'camt' => $o['cgst'], 'samt' => $o['sgst'], 'csamt' => 0],
                'osup_zero' => ['txval' => 0, 'iamt' => 0, 'csamt' => 0],
                'osup_nil_exmp' => ['txval' => $sum($nil, 'taxable')],
                'isup_rev' => ['txval' => 0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0],
                'osup_nongst' => ['txval' => 0],
            ],
            'itc_elg' => [
                'itc_avl' => [['ty' => 'OTH', 'iamt' => $i['igst'], 'camt' => $i['cgst'], 'samt' => $i['sgst'], 'csamt' => 0]],
                'itc_rev' => [['ty' => 'RUL', 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0]],
                'itc_net' => ['iamt' => $i['igst'], 'camt' => $i['cgst'], 'samt' => $i['sgst'], 'csamt' => 0],
                'itc_inelg' => [['ty' => 'RUL', 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0]],
            ],
        ];
        if (! $set->gst_registered) { $warn[] = 'The company is marked as not GST registered, so no input tax credit is claimed.'; }
        $warn[] = 'Not filled from the books: zero-rated / export supplies, reverse-charge purchases, the state-wise inter-state table and interest / late fee. Add them on the portal if you have any.';
        $warn[] = 'Input credit is all of the GST on your purchases and expenses — reverse ineligible items (blocked credits) on the portal.';

        return [$file, $warn];
    }
}
