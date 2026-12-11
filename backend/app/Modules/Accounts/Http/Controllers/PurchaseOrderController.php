<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Support\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Purchase orders to suppliers: draft → sent → received (or cancelled). "Receive as bill" turns a PO into a purchase voucher (the bill) with the same lines. */
class PurchaseOrderController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    private function totals(array $items): array
    {
        $taxable = 0.0; $tax = 0.0;
        foreach ($items as $i) { $a = round((float) ($i['qty'] ?? 1) * (float) ($i['rate'] ?? 0), 2); $taxable += $a; $tax += round($a * (float) ($i['gst_rate'] ?? 0) / 100, 2); }
        return [round($taxable, 2), round($tax, 2), round($taxable + $tax, 2)];
    }

    public function index(): JsonResponse
    {
        $rows = DB::table('acc_purchase_orders as o')->join('acc_ledgers as p', 'p.id', '=', 'o.party_ledger_id')->where('o.company_id', $this->cid())->orderByDesc('o.id')->get(['o.*', 'p.name as party'])
            ->map(function ($o) { $o->items = json_decode($o->items, true); return $o; });
        return response()->json(['data' => $rows]);
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate(['party_ledger_id' => 'required|integer', 'date' => 'required|date', 'expected_date' => 'nullable|date', 'items' => 'required|array|min:1|max:100', 'items.*.description' => 'required|string|max:255', 'items.*.qty' => 'required|numeric|min:0.001',
            'items.*.rate' => 'required|numeric|min:0', 'items.*.gst_rate' => 'nullable|numeric|between:0,40', 'items.*.item_id' => 'nullable|integer', 'items.*.hsn' => 'nullable|string|max:10', 'notes' => 'nullable|string|max:1000']);
        $cid = $this->cid();
        abort_unless(DB::table('acc_ledgers')->where('company_id', $cid)->where('id', $d['party_ledger_id'])->where('group', 'creditor')->exists(), 422, 'Pick a supplier.');
        [$taxable, $tax, $total] = $this->totals($d['items']);
        $last = DB::table('acc_purchase_orders')->where('company_id', $cid)->orderByDesc('id')->value('number');
        $number = 'PO-' . str_pad((string) (($last && preg_match('/(\d+)$/', $last, $m) ? (int) $m[1] : 0) + 1), 4, '0', STR_PAD_LEFT);
        $id = DB::table('acc_purchase_orders')->insertGetId(['company_id' => $cid, 'number' => $number, 'date' => $d['date'], 'expected_date' => $d['expected_date'] ?? null, 'party_ledger_id' => $d['party_ledger_id'], 'status' => 'draft',
            'items' => json_encode($d['items']), 'taxable' => $taxable, 'tax' => $tax, 'total' => $total, 'notes' => $d['notes'] ?? null, 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['data' => DB::table('acc_purchase_orders')->find($id), 'message' => "{$number} created."], 201);
    }

    public function status(Request $r, int $id): JsonResponse
    {
        $o = DB::table('acc_purchase_orders')->where('company_id', $this->cid())->where('id', $id)->first(); abort_unless($o, 404);
        $to = $r->validate(['status' => 'required|in:sent,cancelled'])['status'];
        abort_if(in_array($o->status, ['received', 'cancelled'], true), 422, "This order is already {$o->status}.");
        DB::table('acc_purchase_orders')->where('id', $id)->update(['status' => $to, 'updated_at' => now()]);
        return response()->json(['message' => "{$o->number} marked {$to}."]);
    }

    /** POST /purchase-orders/{id}/receive — book the bill: a purchase voucher with the PO's lines, dated today. */
    public function receive(int $id): JsonResponse
    {
        $cid = $this->cid();
        $o = DB::table('acc_purchase_orders')->where('company_id', $cid)->where('id', $id)->first(); abort_unless($o, 404);
        abort_if(in_array($o->status, ['received', 'cancelled'], true), 422, "This order is already {$o->status}.");
        $v = $this->payments->save($cid, auth()->id(), ['type' => 'purchase', 'date' => today()->toDateString(), 'party_ledger_id' => $o->party_ledger_id, 'reference_no' => $o->number, 'narration' => 'Against ' . $o->number,
            'items' => array_map(fn ($i) => ['item_id' => $i['item_id'] ?? null, 'description' => $i['description'], 'hsn' => $i['hsn'] ?? null, 'qty' => $i['qty'], 'rate' => $i['rate'], 'gst_rate' => $i['gst_rate'] ?? 0], json_decode($o->items, true))]);
        DB::table('acc_purchase_orders')->where('id', $id)->update(['status' => 'received', 'converted_voucher_id' => $v->id, 'updated_at' => now()]);
        return response()->json(['voucher_id' => $v->id, 'message' => "Bill {$v->number} booked against {$o->number}."]);
    }
}
