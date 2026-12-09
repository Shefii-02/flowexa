<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\AccBankLine;
use App\Modules\Accounts\Models\AccBudget;
use App\Modules\Accounts\Models\AccEntry;
use App\Modules\Accounts\Models\AccLedger;
use App\Modules\Accounts\Support\AccountsService;
use App\Modules\Accounts\Support\BankStatementImport;
use App\Modules\Accounts\Support\GstReturns;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Bank statement import, budgets vs actuals, and the GSTR-1 / GSTR-3B files. */
class AccountsExtrasController extends Controller
{
    public function __construct(private readonly AccountsService $svc) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    private function range(Request $r): array
    {
        [$fs, $fe] = $this->svc->fyRange($this->cid());
        return [$r->query('from') ?: $fs, $r->query('to') ?: $fe];
    }

    // ─── GST return files ─────────────────────────────────────────────────────
    // GET accounts/gst/returns/{gstr1|gstr3b}?from&to[&download=1]
    public function gstReturn(Request $r, GstReturns $gst, string $which)
    {
        $cid = $this->cid();
        $this->svc->seedDefaults($cid);
        [$from, $to] = $this->range($r);
        if (Carbon::parse($from)->format('Y-m') !== Carbon::parse($to)->format('Y-m')) {
            throw ValidationException::withMessages(['from' => 'A GST return covers one month — pick the first and last day of that month.']);
        }
        [$file, $warnings] = $which === 'gstr1' ? $gst->gstr1($cid, $from, $to) : $gst->gstr3b($cid, $from, $to);
        if ($r->boolean('download')) {
            $name = strtoupper($which) . '_' . Carbon::parse($to)->format('mY') . '.json';
            return response()->streamDownload(fn () => print(json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $name, ['Content-Type' => 'application/json']);
        }
        return response()->json(['file' => $file, 'warnings' => $warnings]);
    }

    // ─── Quotation from a lead ────────────────────────────────────────────────
    // POST accounts/customers/from-lead { lead_id } — the lead's customer as an Accounts customer (found by phone, else by name, else created), so a quotation can be raised for them
    public function customerFromLead(Request $r): JsonResponse
    {
        $d = $r->validate(['lead_id' => 'required|integer']);
        $cid = $this->cid();
        $lead = \App\Models\Lead::where('company_id', $cid)->with('contact')->findOrFail($d['lead_id']);
        $c = $lead->contact;
        if (!$c) { throw ValidationException::withMessages(['lead_id' => 'This lead has no contact.']); }
        $digits = preg_replace('/\D+/', '', (string) $c->phone);
        $q = fn () => AccLedger::where('company_id', $cid)->where('group', 'debtor');
        $found = (strlen($digits) >= 8 ? $q()->where('phone', 'like', '%' . substr($digits, -10))->first() : null) ?: ($c->name ? $q()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($c->name))])->first() : null);
        $created = false;
        if (!$found) {
            $this->svc->seedDefaults($cid);
            $found = AccLedger::create(['company_id' => $cid, 'name' => $c->name ?: ('Customer ' . ($c->phone ?: $lead->id)), 'nature' => 'asset', 'group' => 'debtor', 'opening_balance' => 0, 'opening_type' => 'dr',
                'phone' => $c->phone, 'email' => $c->email, 'is_active' => true, 'code' => \App\Modules\Accounts\Support\ChartOfAccounts::nextCode($cid, 'asset', 'debtor')]);
            $created = true;
        }
        // what the lead was about: its item (title, price) or, failing that, its category and sale value — the first line of the quotation
        $lead->loadMissing('listing');
        $price = (float) ($lead->sale_value ?: ($lead->listing?->price ?? 0));
        $desc = $lead->listing?->title ?: ($lead->category ?: null);
        return response()->json(['ledger_id' => $found->id, 'name' => $found->name, 'created' => $created, 'item' => $desc ? ['description' => mb_substr($desc, 0, 200), 'rate' => $price > 0 ? $price : null] : null]);
    }

    // ─── Bank statement import ────────────────────────────────────────────────
    // POST accounts/bank/import  multipart: ledger_id, file (CSV)
    public function bankImport(Request $r, BankStatementImport $imp): JsonResponse
    {
        $d = $r->validate(['ledger_id' => 'required|integer', 'file' => 'required|file|max:10240', 'map' => 'nullable|string']);
        $ledger = AccLedger::where('company_id', $this->cid())->whereIn('group', ['bank'])->find($d['ledger_id']);
        if (! $ledger) { throw ValidationException::withMessages(['ledger_id' => 'Pick a bank account ledger.']); }
        $ext = strtolower($r->file('file')->getClientOriginalExtension());
        if (! in_array($ext, ['csv', 'txt'], true)) { throw ValidationException::withMessages(['file' => 'Upload the statement as a CSV file (in Excel: Save As → CSV).']); }
        $res = DB::transaction(fn () => $imp->import($this->cid(), $ledger, $r->file('file')->getRealPath(), $d['map'] ? json_decode($d['map'], true) : null));
        return response()->json(['message' => "{$res['imported']} line(s) imported" . ($res['duplicates'] ? ", {$res['duplicates']} already there" : '') . ", {$res['suggested']} matched to your books.", ...$res]);
    }

    // GET accounts/bank/lines?ledger_id&status
    public function bankLines(Request $r): JsonResponse
    {
        $cid = $this->cid();
        $d = $r->validate(['ledger_id' => 'required|integer', 'status' => 'nullable|in:unmatched,suggested,matched,ignored']);
        $lines = AccBankLine::where('company_id', $cid)->where('ledger_id', $d['ledger_id'])->when($d['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('line_date')->orderByDesc('id')->limit(1000)->get();
        $entries = AccEntry::whereIn('id', $lines->pluck('entry_id')->filter())->with('voucher:id,type,number,reference_no,narration')->get()->keyBy('id');
        $counts = AccBankLine::where('company_id', $cid)->where('ledger_id', $d['ledger_id'])->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');
        return response()->json([
            'counts' => $counts,
            'lines' => $lines->map(fn ($l) => $l->toArray() + ['entry' => ($e = $entries[$l->entry_id] ?? null) ? [
                'id' => $e->id, 'date' => $e->date->toDateString(), 'number' => $e->voucher?->number, 'type' => $e->voucher?->type, 'reference_no' => $e->voucher?->reference_no,
                'narration' => $e->narration ?: $e->voucher?->narration, 'debit' => $e->debit, 'credit' => $e->credit] : null]),
        ]);
    }

    // GET accounts/bank/candidates?ledger_id — book entries not yet cleared and not linked to a statement line (for matching by hand)
    public function bankCandidates(Request $r): JsonResponse
    {
        $cid = $this->cid();
        $d = $r->validate(['ledger_id' => 'required|integer']);
        $taken = AccBankLine::where('company_id', $cid)->where('ledger_id', $d['ledger_id'])->whereIn('status', ['suggested', 'matched'])->whereNotNull('entry_id')->pluck('entry_id');
        $rows = AccEntry::where('company_id', $cid)->where('ledger_id', $d['ledger_id'])->whereNull('reconciled_on')->whereNotIn('id', $taken)
            ->whereHas('voucher', fn ($q) => $q->where('is_cancelled', false))->with('voucher:id,type,number,reference_no')->orderByDesc('date')->limit(500)->get()
            ->map(fn ($e) => ['id' => $e->id, 'date' => $e->date->toDateString(), 'number' => $e->voucher?->number, 'type' => $e->voucher?->type, 'reference_no' => $e->voucher?->reference_no, 'narration' => $e->narration, 'debit' => $e->debit, 'credit' => $e->credit]);
        return response()->json(['data' => $rows]);
    }

    private function line(int $id): AccBankLine { return AccBankLine::where('company_id', $this->cid())->findOrFail($id); }

    /** Marks the book entry cleared on the statement line's date and the line matched. */
    private function confirm(AccBankLine $l, int $entryId): void
    {
        $e = AccEntry::where('company_id', $this->cid())->where('ledger_id', $l->ledger_id)->findOrFail($entryId);
        if (AccBankLine::where('company_id', $this->cid())->where('entry_id', $e->id)->where('status', 'matched')->where('id', '!=', $l->id)->exists()) {
            throw ValidationException::withMessages(['entry_id' => 'That book entry is already matched to another statement line.']);
        }
        $out = $l->debit > 0;
        if (abs(($out ? $e->credit : $e->debit) - ($out ? $l->debit : $l->credit)) > 0.005) {
            throw ValidationException::withMessages(['entry_id' => 'The amounts differ — a statement line can only clear a book entry of the same amount and direction.']);
        }
        $e->update(['reconciled_on' => $l->line_date->toDateString()]);
        $l->update(['status' => 'matched', 'entry_id' => $e->id]);
    }

    // POST accounts/bank/lines/{id}/match { entry_id }
    public function bankMatch(Request $r, int $id): JsonResponse
    {
        $d = $r->validate(['entry_id' => 'required|integer']);
        $this->confirm($this->line($id), (int) $d['entry_id']);
        return response()->json(['message' => 'Matched and cleared.']);
    }

    // POST accounts/bank/accept { ledger_id, line_ids? } — accept the suggestions (all of them, or the given lines)
    public function bankAccept(Request $r): JsonResponse
    {
        $d = $r->validate(['ledger_id' => 'required|integer', 'line_ids' => 'nullable|array', 'line_ids.*' => 'integer']);
        $n = 0;
        DB::transaction(function () use ($d, &$n) {
            foreach (AccBankLine::where('company_id', $this->cid())->where('ledger_id', $d['ledger_id'])->where('status', 'suggested')->whereNotNull('entry_id')
                ->when(! empty($d['line_ids']), fn ($q) => $q->whereIn('id', $d['line_ids']))->get() as $l) {
                $this->confirm($l, (int) $l->entry_id); $n++;
            }
        });
        return response()->json(['message' => "{$n} line(s) matched and cleared.", 'accepted' => $n]);
    }

    // POST accounts/bank/lines/{id}/unmatch — undo a match or drop a suggestion
    public function bankUnmatch(int $id): JsonResponse
    {
        $l = $this->line($id);
        if ($l->status === 'matched' && $l->entry_id) { AccEntry::where('company_id', $this->cid())->whereKey($l->entry_id)->update(['reconciled_on' => null]); }
        $l->update(['status' => 'unmatched', 'entry_id' => null]);
        return response()->json(['message' => 'Un-matched.']);
    }

    // POST accounts/bank/lines/{id}/ignore { ignore: bool } — a line that has nothing to do with the books (or bring it back)
    public function bankIgnore(Request $r, int $id): JsonResponse
    {
        $l = $this->line($id);
        abort_if($l->status === 'matched', 422, 'Un-match it first.');
        $l->update(['status' => $r->boolean('ignore', true) ? 'ignored' : 'unmatched', 'entry_id' => null]);
        return response()->json(['message' => 'Updated.']);
    }

    // POST accounts/bank/suggest { ledger_id } — look for matches again (after adding vouchers)
    public function bankSuggest(Request $r, BankStatementImport $imp): JsonResponse
    {
        $d = $r->validate(['ledger_id' => 'required|integer']);
        $n = $imp->suggest($this->cid(), (int) $d['ledger_id']);
        return response()->json(['message' => "{$n} new suggestion(s).", 'suggested' => $n]);
    }

    // DELETE accounts/bank/batches/{batch} — remove an import that was not matched yet (matched lines stay as the record of what cleared)
    public function bankDeleteBatch(string $batch): JsonResponse
    {
        $n = AccBankLine::where('company_id', $this->cid())->where('batch', $batch)->where('status', '!=', 'matched')->delete();
        return response()->json(['message' => "{$n} line(s) removed."]);
    }

    // ─── Budgets ──────────────────────────────────────────────────────────────
    /** The 12 first-of-month dates of the financial year that starts on $from. */
    private function fyMonths(string $from): array
    {
        $s = Carbon::parse($from)->startOfMonth();
        return array_map(fn ($i) => $s->copy()->addMonths($i)->toDateString(), range(0, 11));
    }

    // GET accounts/budgets?from=<fy start>  — every income / expense ledger with its 12 monthly budgets
    public function budgets(Request $r): JsonResponse
    {
        $cid = $this->cid(); $this->svc->seedDefaults($cid);
        [$from] = $this->range($r);
        $months = $this->fyMonths($from);
        $saved = AccBudget::where('company_id', $cid)->whereBetween('month', [$months[0], $months[11]])->get()->groupBy('ledger_id');
        $rows = AccLedger::where('company_id', $cid)->whereIn('nature', ['income', 'expense'])->orderBy('nature', 'desc')->orderBy('code')->get(['id', 'name', 'code', 'nature'])
            ->map(function ($l) use ($saved, $months) {
                $by = ($saved[$l->id] ?? collect())->keyBy(fn ($b) => $b->month->toDateString());
                return ['ledger_id' => $l->id, 'name' => $l->name, 'code' => $l->code, 'nature' => $l->nature, 'amounts' => array_map(fn ($m) => (float) ($by[$m]->amount ?? 0), $months)];
            });
        return response()->json(['from' => $months[0], 'months' => $months, 'rows' => $rows]);
    }

    // PUT accounts/budgets { from, rows: [{ ledger_id, amounts: [12] }] } — saves the whole grid (a row of zeros removes the budget)
    public function saveBudgets(Request $r): JsonResponse
    {
        $cid = $this->cid();
        $d = $r->validate(['from' => 'required|date', 'rows' => 'required|array|max:500', 'rows.*.ledger_id' => 'required|integer', 'rows.*.amounts' => 'required|array|size:12', 'rows.*.amounts.*' => 'nullable|numeric|min:0|max:999999999999']);
        $months = $this->fyMonths($d['from']);
        $valid = AccLedger::where('company_id', $cid)->whereIn('nature', ['income', 'expense'])->pluck('id')->all();
        DB::transaction(function () use ($d, $cid, $months, $valid) {
            foreach ($d['rows'] as $row) {
                if (! in_array((int) $row['ledger_id'], $valid, true)) { continue; }
                foreach (array_values($row['amounts']) as $i => $amt) {
                    $amt = round((float) $amt, 2);
                    $q = AccBudget::where(['company_id' => $cid, 'ledger_id' => $row['ledger_id'], 'month' => $months[$i]]);
                    if ($amt > 0) { $q->exists() ? $q->update(['amount' => $amt]) : AccBudget::create(['company_id' => $cid, 'ledger_id' => $row['ledger_id'], 'month' => $months[$i], 'amount' => $amt]); }
                    else { $q->delete(); }
                }
            }
        });
        return response()->json(['message' => 'Budget saved.']);
    }

    // GET accounts/budget-report?from&to — budget vs actual per ledger (budget months that start inside the period)
    public function budgetReport(Request $r): JsonResponse
    {
        $cid = $this->cid(); $this->svc->seedDefaults($cid);
        [$from, $to] = $this->range($r);
        $budget = AccBudget::where('company_id', $cid)->whereBetween('month', [Carbon::parse($from)->startOfMonth()->toDateString(), Carbon::parse($to)->toDateString()])
            ->selectRaw('ledger_id, SUM(amount) amt')->groupBy('ledger_id')->pluck('amt', 'ledger_id');
        $pl = $this->svc->profitLoss($cid, $from, $to);
        $actual = [];
        foreach (['income', 'expense'] as $n) { foreach ($pl[$n] as $x) { $actual[$x['ledger_id']] = $x['amount']; } }
        $ledgers = AccLedger::where('company_id', $cid)->whereIn('id', array_unique(array_merge(array_keys($actual), $budget->keys()->all())))->get(['id', 'name', 'code', 'nature'])->keyBy('id');

        $rows = $ledgers->map(function ($l) use ($budget, $actual) {
            $b = round((float) ($budget[$l->id] ?? 0), 2); $a = round((float) ($actual[$l->id] ?? 0), 2);
            // for income, more than budget is good; for expense, more than budget is bad — "variance" is always actual − budget, "favourable" says which way is good
            $var = round($a - $b, 2);
            return ['ledger_id' => $l->id, 'name' => $l->name, 'code' => $l->code, 'nature' => $l->nature, 'budget' => $b, 'actual' => $a, 'variance' => $var,
                'variance_pct' => $b > 0 ? round($var / $b * 100, 1) : null, 'favourable' => $l->nature === 'income' ? $var >= 0 : $var <= 0, 'unbudgeted' => $b == 0 && $a != 0];
        })->sortBy([['nature', 'desc'], ['code', 'asc']])->values();
        $tot = fn (string $n, string $k) => round((float) $rows->where('nature', $n)->sum($k), 2);
        $net = fn (string $k) => round($tot('income', $k) - $tot('expense', $k), 2);
        return response()->json(['from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => [
            'income' => ['budget' => $tot('income', 'budget'), 'actual' => $tot('income', 'actual')],
            'expense' => ['budget' => $tot('expense', 'budget'), 'actual' => $tot('expense', 'actual')],
            'net' => ['budget' => $net('budget'), 'actual' => $net('actual')]]]);
    }
}
