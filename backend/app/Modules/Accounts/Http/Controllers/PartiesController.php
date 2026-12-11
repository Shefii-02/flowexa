<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\AccLedger;
use App\Modules\Accounts\Support\AccountsService;
use App\Modules\Accounts\Support\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** GET /accounts/parties?kind=customer|supplier&search= — customers (debtors) or suppliers (creditors) with what they owe / you owe, overdue, credit terms and last activity. */
class PartiesController extends Controller
{
    public function __construct(private readonly AccountsService $svc, private readonly PaymentService $payments) {}

    public function __invoke(Request $r): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $kind = $r->query('kind') === 'supplier' ? 'supplier' : 'customer';
        $group = $kind === 'supplier' ? 'creditor' : 'debtor';
        $docs = collect($this->payments->documents($cid, $kind === 'supplier' ? 'payable' : 'receivable', ['status' => 'open'])['rows'])->groupBy('party_id');
        $last = DB::table('acc_vouchers')->where('company_id', $cid)->where('is_cancelled', false)->whereNotNull('party_ledger_id')->groupBy('party_ledger_id')->selectRaw('party_ledger_id p, MAX(date) d, COUNT(*) n')->get()->keyBy('p');
        $term = trim((string) $r->query('search', ''));
        $rows = AccLedger::where('company_id', $cid)->where('group', $group)->where('is_active', true)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")->orWhere('gstin', 'like', "%{$term}%")))->orderBy('name')->get()
            ->map(function ($l) use ($docs, $last) {
                $d = $docs[$l->id] ?? collect();
                return ['id' => $l->id, 'name' => $l->name, 'phone' => $l->phone, 'email' => $l->email, 'gstin' => $l->gstin, 'city' => $l->city, 'credit_limit' => (float) $l->credit_limit, 'credit_days' => (int) $l->credit_days, 'credit_hold' => (bool) $l->credit_hold,
                    'due' => round($d->sum('outstanding'), 2), 'overdue' => round($d->where('days_overdue', '>', 0)->sum('outstanding'), 2), 'open_documents' => $d->count(),
                    'last_activity' => $last[$l->id]->d ?? null, 'transactions' => (int) ($last[$l->id]->n ?? 0)];
            })->values();
        return response()->json(['kind' => $kind, 'data' => $rows, 'totals' => ['due' => round($rows->sum('due'), 2), 'overdue' => round($rows->sum('overdue'), 2), 'count' => $rows->count()]]);
    }
}
