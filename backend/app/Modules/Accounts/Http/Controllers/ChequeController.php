<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Support\PaymentService;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cheque / post-dated cheque register. A cheque is received (from a customer) or issued (to a supplier), has a date (after today = post-dated) and moves
 * pending → deposited → cleared, or bounced / cancelled. Clearing books the receipt or payment against the party and the bank account; nothing is booked before that.
 */
class ChequeController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    public function index(Request $r): JsonResponse
    {
        $cid = $this->cid(); $today = Carbon::today();
        $q = DB::table('acc_cheques as c')->leftJoin('acc_ledgers as p', 'p.id', '=', 'c.party_ledger_id')->leftJoin('acc_ledgers as b', 'b.id', '=', 'c.bank_ledger_id')->where('c.company_id', $cid)
            ->when($r->filled('direction'), fn ($x) => $x->where('c.direction', $r->query('direction')))->when($r->filled('status'), fn ($x) => $x->where('c.status', $r->query('status')))
            ->orderByRaw("c.status IN ('cleared','cancelled') ASC")->orderBy('c.cheque_date');
        $rows = $q->get(['c.*', 'p.name as party', 'b.name as bank'])->map(fn ($c) => (array) $c + ['post_dated' => $c->status === 'pending' && Carbon::parse($c->cheque_date)->gt($today), 'days_to_date' => (int) $today->diffInDays(Carbon::parse($c->cheque_date), false)]);
        $open = $rows->whereIn('status', ['pending', 'deposited']);
        return response()->json(['data' => $rows->values(), 'summary' => ['received_pending' => round($open->where('direction', 'received')->sum('amount'), 2), 'issued_pending' => round($open->where('direction', 'issued')->sum('amount'), 2),
            'post_dated' => $rows->where('post_dated', true)->count(), 'due_this_week' => $open->filter(fn ($c) => $c['days_to_date'] <= 7)->count(), 'bounced' => $rows->where('status', 'bounced')->count()]]);
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate(['direction' => 'required|in:received,issued', 'number' => 'required|string|max:30', 'bank_name' => 'nullable|string|max:80', 'party_ledger_id' => 'required|integer', 'bank_ledger_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.01', 'cheque_date' => 'required|date', 'notes' => 'nullable|string|max:255']);
        $cid = $this->cid();
        abort_unless(DB::table('acc_ledgers')->where('company_id', $cid)->where('id', $d['party_ledger_id'])->exists() && DB::table('acc_ledgers')->where('company_id', $cid)->where('id', $d['bank_ledger_id'])->exists(), 422, 'Pick a party and a bank account from your ledgers.');
        $id = DB::table('acc_cheques')->insertGetId($d + ['company_id' => $cid, 'status' => 'pending', 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['data' => DB::table('acc_cheques')->find($id)], 201);
    }

    /** POST /cheques/{id}/{action} — deposit | clear | bounce | cancel. Clearing books the receipt / payment (and settles the party's open invoices). */
    public function act(Request $r, int $id, string $action): JsonResponse
    {
        $cid = $this->cid();
        $c = DB::table('acc_cheques')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($c, 404);
        abort_unless(in_array($action, ['deposit', 'clear', 'bounce', 'cancel'], true), 404);
        abort_if(in_array($c->status, ['cleared', 'cancelled'], true), 422, "This cheque is already {$c->status}.");
        $upd = ['updated_at' => now()];
        if ($action === 'deposit') { abort_unless($c->status === 'pending', 422, 'Only a pending cheque can be deposited.'); $upd['status'] = 'deposited'; }
        elseif ($action === 'bounce') { $upd['status'] = 'bounced'; }
        elseif ($action === 'cancel') { $upd['status'] = 'cancelled'; }
        else {
            $date = $r->validate(['date' => 'nullable|date'])['date'] ?? Carbon::today()->toDateString();
            $v = $this->payments->save($cid, auth()->id(), ['type' => $c->direction === 'received' ? 'receipt' : 'payment', 'date' => $date, 'party_ledger_id' => $c->party_ledger_id, 'account_ledger_id' => $c->bank_ledger_id,
                'amount' => (float) $c->amount, 'reference_no' => 'Cheque ' . $c->number, 'narration' => 'Cheque ' . $c->number . ($c->bank_name ? ' · ' . $c->bank_name : ''), 'auto_allocate' => true]);
            $upd += ['status' => 'cleared', 'voucher_id' => $v->id];
        }
        DB::table('acc_cheques')->where('id', $id)->update($upd);
        AuditLog::record('accounts', $action, "Cheque {$c->number} ({$c->direction}) — " . $upd['status'], ['cheque_id' => $id]);
        return response()->json(['data' => DB::table('acc_cheques')->find($id), 'message' => 'Cheque ' . $upd['status'] . '.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $c = DB::table('acc_cheques')->where('company_id', $this->cid())->where('id', $id)->first();
        abort_unless($c, 404); abort_if($c->status === 'cleared', 422, 'A cleared cheque has a voucher behind it — cancel the voucher instead.');
        DB::table('acc_cheques')->where('id', $id)->delete();
        return response()->json(['message' => 'Deleted.']);
    }
}
