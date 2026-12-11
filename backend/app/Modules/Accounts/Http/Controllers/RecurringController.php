<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Support\PaymentService;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Recurring invoices and bills (rent, subscriptions, retainers): a voucher template and a frequency; the voucher is created on each due date by the scheduled `accounts:run-recurring`. */
class RecurringController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    public static function advance(string $date, string $frequency): string
    {
        $d = Carbon::parse($date);
        $next = match ($frequency) { 'weekly' => $d->addWeek(), 'quarterly' => $d->addMonthsNoOverflow(3), 'yearly' => $d->addYearNoOverflow(), default => $d->addMonthNoOverflow() };
        return $next->toDateString();
    }

    /** Create the voucher for the template's next_date and move it forward. Used by the scheduler and by "Run now". */
    public function createFrom(object $t): ?int
    {
        $payload = (array) json_decode($t->template, true);
        $payload['type'] = $t->kind; $payload['date'] = $t->next_date; $payload['party_ledger_id'] = $payload['party_ledger_id'] ?? $t->party_ledger_id;
        $payload['narration'] = trim(($payload['narration'] ?? '') . ' (recurring: ' . $t->title . ')');
        unset($payload['due_date']);
        $v = $this->payments->save((int) $t->company_id, $t->created_by, $payload);
        $next = self::advance($t->next_date, $t->frequency);
        DB::table('acc_recurring')->where('id', $t->id)->update(['last_voucher_id' => $v->id, 'next_date' => $next, 'is_active' => !($t->end_date && Carbon::parse($next)->gt($t->end_date)), 'updated_at' => now()]);
        return $v->id;
    }

    public function index(): JsonResponse
    {
        $rows = DB::table('acc_recurring as t')->leftJoin('acc_ledgers as p', 'p.id', '=', 't.party_ledger_id')->where('t.company_id', $this->cid())->orderByDesc('t.is_active')->orderBy('t.next_date')->get(['t.*', 'p.name as party'])
            ->map(function ($t) { $t->template = json_decode($t->template, true); return $t; });
        return response()->json(['data' => $rows]);
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate(['kind' => 'required|in:sales,purchase,expense', 'title' => 'required|string|max:120', 'party_ledger_id' => 'nullable|integer', 'frequency' => 'required|in:weekly,monthly,quarterly,yearly',
            'next_date' => 'required|date', 'end_date' => 'nullable|date|after_or_equal:next_date', 'template' => 'required|array', 'template.items' => 'nullable|array', 'template.amount' => 'nullable|numeric', 'template.ledger_id' => 'nullable|integer', 'template.account_ledger_id' => 'nullable|integer',
            'template.gst_rate' => 'nullable|numeric', 'template.description' => 'nullable|string|max:255', 'template.narration' => 'nullable|string|max:1000']);
        $id = DB::table('acc_recurring')->insertGetId(['company_id' => $this->cid(), 'kind' => $d['kind'], 'title' => $d['title'], 'party_ledger_id' => $d['party_ledger_id'] ?? null, 'template' => json_encode($d['template']),
            'frequency' => $d['frequency'], 'next_date' => $d['next_date'], 'end_date' => $d['end_date'] ?? null, 'is_active' => true, 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        AuditLog::record('accounts', 'created', "Recurring {$d['kind']} “{$d['title']}” set up ({$d['frequency']})");
        return response()->json(['data' => DB::table('acc_recurring')->find($id)], 201);
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $t = DB::table('acc_recurring')->where('company_id', $this->cid())->where('id', $id)->first(); abort_unless($t, 404);
        $d = $r->validate(['is_active' => 'nullable|boolean', 'next_date' => 'nullable|date', 'end_date' => 'nullable|date', 'frequency' => 'nullable|in:weekly,monthly,quarterly,yearly', 'title' => 'nullable|string|max:120']);
        DB::table('acc_recurring')->where('id', $id)->update(array_filter($d, fn ($v) => $v !== null) + ['updated_at' => now()]);
        return response()->json(['data' => DB::table('acc_recurring')->find($id)]);
    }

    public function runNow(int $id): JsonResponse
    {
        $t = DB::table('acc_recurring')->where('company_id', $this->cid())->where('id', $id)->first(); abort_unless($t, 404);
        abort_unless($t->is_active, 422, 'This recurring entry is paused.');
        $vid = $this->createFrom($t);
        return response()->json(['voucher_id' => $vid, 'message' => 'Created — the next one is on ' . date('d M Y', strtotime(DB::table('acc_recurring')->where('id', $id)->value('next_date'))) . '.']);
    }

    public function destroy(int $id): JsonResponse
    {
        DB::table('acc_recurring')->where('company_id', $this->cid())->where('id', $id)->delete();
        return response()->json(['message' => 'Deleted. Vouchers already created stay.']);
    }
}
