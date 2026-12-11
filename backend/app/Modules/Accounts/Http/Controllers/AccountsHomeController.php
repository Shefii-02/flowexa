<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\AccPayrollRun;
use App\Modules\Accounts\Support\AccountsService;
use App\Modules\Accounts\Support\PaymentService;
use App\Modules\Accounts\Support\PettyCashService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /accounts/home?period=month|last_month|quarter|fy|custom[&from=&to=] — Finance Home in one call: income, expense and profit (with the change on the previous period),
 * cash & bank, receivables and payables (the same open-invoice / open-bill totals as the Receivable and Payable pages, overdue in red), GST payable, what needs action, and the
 * charts and tables behind it (income vs expense, cash flow, both ageings, expense breakdown, top customers and suppliers, latest vouchers, bank & cash accounts, payroll, petty cash).
 * Every block runs on its own — one failing leaves that block empty, not the page.
 */
class AccountsHomeController extends Controller
{
    public function __construct(private readonly AccountsService $svc, private readonly PaymentService $payments, private readonly PettyCashService $petty, private readonly \App\Modules\Accounts\Support\GstCalendar $calendar) {}

    private function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    private function ageing(array $docs): array
    {
        $b = array_fill_keys(array_keys(PaymentService::BUCKETS), 0.0);
        foreach ($docs as $row) { if ($row['bucket']) { $b[$row['bucket']] = round($b[$row['bucket']] + $row['outstanding'], 2); } }
        return collect(PaymentService::BUCKETS)->map(fn ($label, $k) => ['key' => $k, 'label' => $label, 'amount' => $b[$k]])->values()->all();
    }

    private function top(array $docs, int $n = 5): array
    {
        return collect($docs)->filter(fn ($r) => $r['outstanding'] > 0.004)->groupBy('party')->map(fn ($g, $name) => ['name' => $name, 'due' => round($g->sum('outstanding'), 2), 'overdue' => round($g->where('days_overdue', '>', 0)->sum('outstanding'), 2), 'invoices' => $g->count()])
            ->sortByDesc('due')->take($n)->values()->all();
    }

    public function __invoke(Request $r): JsonResponse
    {
        $user = auth()->user()->loadMissing('role'); $cid = (int) $user->company_id;
        // payroll posting is its own permission (accounts.payroll): without it there is no payroll card or payroll action — they would lead to a 403
        $canPayroll = $user->isOwner() || $user->isSuperAdmin() || $user->hasPermission('accounts.payroll');
        $this->svc->seedDefaults($cid);
        $today = Carbon::today();
        $period = in_array($r->query('period'), ['month', 'last_month', 'quarter', 'fy', 'custom'], true) ? $r->query('period') : 'month';
        [$fyFrom, $fyTo] = $this->svc->fyRange($cid);
        [$from, $to] = match ($period) {
            'month' => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            'quarter' => [$today->copy()->startOfQuarter(), $today->copy()->endOfQuarter()],
            'custom' => [Carbon::parse($r->query('from') ?: $fyFrom), Carbon::parse($r->query('to') ?: $today)],
            default => [Carbon::parse($fyFrom), Carbon::parse($fyTo)],
        };
        if ($to->lt($from)) { [$from, $to] = [$to, $from]; }
        $days = (int) $from->diffInDays($to) + 1;
        $pFrom = $from->copy()->subDays($days); $pTo = $from->copy()->subDay();   // the period just before, same length
        $f = $from->toDateString(); $t = $to->toDateString();

        $dash = $this->safe(fn () => $this->svc->dashboard($cid, $f, $t), []);
        $prev = $this->safe(fn () => $this->svc->dashboard($cid, $pFrom->toDateString(), $pTo->toDateString()), []);
        $rcv = $this->safe(fn () => $this->payments->documents($cid, 'receivable', ['status' => 'open']), ['rows' => [], 'total_outstanding' => 0, 'total_overdue' => 0, 'count_open' => 0]);
        $pay = $this->safe(fn () => $this->payments->documents($cid, 'payable', ['status' => 'open']), ['rows' => [], 'total_outstanding' => 0, 'total_overdue' => 0, 'count_open' => 0]);
        $pct = fn ($now, $before) => abs((float) $before) > 0.004 ? round(((float) $now - (float) $before) / abs((float) $before) * 100, 1) : null;

        $overdueInv = collect($rcv['rows'])->where('days_overdue', '>', 0); $overdueBills = collect($pay['rows'])->where('days_overdue', '>', 0);

        // ── needs action ──
        $needs = [];
        $opening = $this->safe(fn () => $this->svc->openingCheck($cid), ['difference' => 0]);
        if (abs((float) $opening['difference']) >= 0.01) { $needs[] = ['key' => 'opening_difference', 'text' => 'The Balance Sheet is out of balance by ₹' . number_format(abs($opening['difference']), 2) . ' — the opening balances don\'t tally', 'to' => '/accounts/opening-balances', 'tone' => 'red']; }
        if ($overdueInv->count() > 0) { $needs[] = ['key' => 'overdue_invoices', 'text' => "{$rcv['count_open']} open invoices, ₹" . number_format((float) $rcv['total_overdue']) . ' overdue (' . $overdueInv->count() . ')', 'to' => '/accounts/payments/receivable', 'tone' => 'red']; }
        if ($overdueBills->count() > 0) { $needs[] = ['key' => 'overdue_bills', 'text' => $overdueBills->count() . ' ' . ($overdueBills->count() === 1 ? 'bill' : 'bills') . ' with ₹' . number_format((float) $pay['total_overdue']) . ' overdue', 'to' => '/accounts/payments/payable', 'tone' => 'amber']; }
        $pendingApprovals = (int) $this->safe(fn () => DB::table('acc_vouchers')->where('company_id', $cid)->where('approval_status', 'pending')->where('is_cancelled', false)->count(), 0);
        if ($pendingApprovals > 0) { $needs[] = ['key' => 'approvals', 'text' => "{$pendingApprovals} " . ($pendingApprovals === 1 ? 'voucher is' : 'vouchers are') . ' waiting for approval', 'to' => '/accounts/approvals', 'tone' => 'amber']; }
        $chequesDue = (int) $this->safe(fn () => DB::table('acc_cheques')->where('company_id', $cid)->whereIn('status', ['pending', 'deposited'])->whereDate('cheque_date', '<=', $today->copy()->addDays(3))->count(), 0);
        $bounced = (int) $this->safe(fn () => DB::table('acc_cheques')->where('company_id', $cid)->where('status', 'bounced')->count(), 0);
        if ($chequesDue > 0) { $needs[] = ['key' => 'cheques_due', 'text' => "{$chequesDue} " . ($chequesDue === 1 ? 'cheque falls' : 'cheques fall') . ' due within 3 days', 'to' => '/accounts/cheques', 'tone' => 'amber']; }
        if ($bounced > 0) { $needs[] = ['key' => 'cheques_bounced', 'text' => "{$bounced} bounced " . ($bounced === 1 ? 'cheque' : 'cheques'), 'to' => '/accounts/cheques', 'tone' => 'red']; }
        $remindersPending = (int) $this->safe(fn () => DB::table('acc_reminders')->where('company_id', $cid)->where('status', 'pending')->count(), 0);
        if ($remindersPending > 0) { $needs[] = ['key' => 'reminders', 'text' => "{$remindersPending} payment " . ($remindersPending === 1 ? 'reminder is' : 'reminders are') . ' waiting for your approval', 'to' => '/accounts/reminders', 'tone' => 'amber']; }
        $unmatched = (int) $this->safe(fn () => DB::table('acc_bank_lines')->where('company_id', $cid)->where('status', '!=', 'matched')->count(), 0);
        if ($unmatched > 0) { $needs[] = ['key' => 'bank_lines', 'text' => "{$unmatched} bank " . ($unmatched === 1 ? 'line' : 'lines') . ' not reconciled', 'to' => '/accounts/bank-import', 'tone' => 'amber']; }
        foreach ($canPayroll ? $this->safe(fn () => AccPayrollRun::where('company_id', $cid)->whereNotIn('status', ['posted', 'paid'])->orderByDesc('period')->get(['id', 'period', 'status', 'total_net']), collect()) : [] as $run) {
            $needs[] = ['key' => 'payroll_' . $run->id, 'text' => 'Payroll for ' . Carbon::createFromFormat('Y-m', $run->period)->format('M Y') . ' is ' . $run->status . ' — post it to the books (₹' . number_format((float) $run->total_net) . ')', 'to' => '/accounts/payroll/runs', 'tone' => 'amber'];
        }
        $expiring = (int) $this->safe(fn () => DB::table('acc_quotations')->where('company_id', $cid)->whereIn('status', ['draft', 'sent'])->whereBetween('valid_until', [$today->toDateString(), $today->copy()->addDays(7)->toDateString()])->count(), 0);
        if ($expiring > 0) { $needs[] = ['key' => 'quotes_expiring', 'text' => "{$expiring} " . ($expiring === 1 ? 'quotation expires' : 'quotations expire') . ' within a week', 'to' => '/accounts/sales/quotations', 'tone' => 'amber']; }
        // GST: the company's own filing schedule (monthly or quarterly, its due days, any extension, what is already filed)
        $gstOn = (bool) $this->safe(fn () => $this->svc->settings($cid)->gst_registered, false);
        $gstDue = null;
        if ($gstOn) {
            $items = $this->safe(fn () => $this->calendar->items($cid), []);
            $next = $this->calendar->next($items);
            $pending = collect($items)->where('status', '!=', 'filed')->where('days_left', '<=', 7)->values();
            foreach ($pending as $i) {
                $needs[] = ['key' => 'gst_' . $i['return'] . '_' . $i['period'], 'text' => "{$i['return']} for {$i['label']} " . ($i['days_left'] < 0 ? 'is overdue by ' . abs($i['days_left']) . ' days' : ($i['days_left'] === 0 ? 'is due today' : "is due in {$i['days_left']} days")) . ' (' . Carbon::parse($i['due_date'])->format('d M') . ')', 'to' => '/accounts/returns-calendar', 'tone' => $i['days_left'] <= 2 ? 'red' : 'amber'];
            }
            $gstDue = $next ? ['return' => $next['return'], 'date' => $next['due_date'], 'days' => $next['days_left'], 'label' => $next['label']] : null;
        }

        // ── charts ──
        $cashIds = $this->safe(fn () => DB::table('acc_ledgers')->where('company_id', $cid)->whereIn('group', ['cash', 'bank'])->pluck('id')->all(), []);
        $cashFlow = [];
        if ($cashIds) {
            $rows = $this->safe(fn () => DB::table('acc_entries as e')->join('acc_vouchers as v', 'v.id', '=', 'e.voucher_id')->where('e.company_id', $cid)->whereIn('e.ledger_id', $cashIds)->whereBetween('e.date', [$f, $t])
                ->where('v.type', '!=', 'contra')->where(fn ($q) => $q->whereNull('v.sub_type')->orWhere('v.sub_type', '!=', 'closing'))->selectRaw("DATE_FORMAT(e.date, '%Y-%m') m, SUM(e.debit) money_in, SUM(e.credit) money_out")->groupBy('m')->orderBy('m')->get(), collect());
            $cashFlow = collect($rows)->map(fn ($x) => ['month' => $x->m, 'in' => round((float) $x->money_in, 2), 'out' => round((float) $x->money_out, 2)])->values()->all();
        }
        $accounts = $this->safe(fn () => collect($this->svc->balances($cid))->filter(fn ($b) => in_array($b['ledger']->group, ['cash', 'bank'], true))->map(fn ($b) => [
            'id' => $b['ledger']->id, 'name' => $b['ledger']->name, 'kind' => $b['ledger']->group, 'balance' => round($b['balance'], 2),
            'last_reconciled' => $b['ledger']->group === 'bank' ? DB::table('acc_bank_lines')->where('company_id', $cid)->where('ledger_id', $b['ledger']->id)->where('status', 'matched')->max('line_date') : null,
        ])->values()->all(), []);

        $latest = $this->safe(fn () => DB::table('acc_vouchers as v')->leftJoin('acc_ledgers as p', 'p.id', '=', 'v.party_ledger_id')->where('v.company_id', $cid)->where('v.is_cancelled', false)
            ->orderByDesc('v.date')->orderByDesc('v.id')->limit(10)->get(['v.id', 'v.type', 'v.number', 'v.date', 'v.total', 'p.name as party', 'v.narration'])->all(), []);
        $lastRun = $canPayroll ? $this->safe(fn () => AccPayrollRun::where('company_id', $cid)->orderByDesc('period')->first(['period', 'status', 'total_net', 'paid_on']), null) : null;
        $pettySum = $this->safe(fn () => $this->petty->summary($cid, $f, $t), null);

        return response()->json([
            'period' => $period, 'from' => $f, 'to' => $t, 'previous' => ['from' => $pFrom->toDateString(), 'to' => $pTo->toDateString()],
            'kpis' => [
                'cash' => $dash['cash'] ?? 0, 'bank' => $dash['bank'] ?? 0,
                'receivable' => (float) $rcv['total_outstanding'], 'receivable_overdue' => (float) $rcv['total_overdue'], 'open_invoices' => (int) $rcv['count_open'], 'receivable_advances' => round((float) $rcv['total_outstanding'] - (float) ($dash['receivable'] ?? 0), 2),
                'payable' => (float) $pay['total_outstanding'], 'payable_overdue' => (float) $pay['total_overdue'], 'open_bills' => (int) $pay['count_open'],
                'income' => $dash['income'] ?? 0, 'expense' => $dash['expense'] ?? 0, 'profit' => $dash['profit'] ?? 0, 'gst_payable' => $dash['gst']['total_payable'] ?? 0,
                'change' => ['income' => $pct($dash['income'] ?? 0, $prev['income'] ?? 0), 'expense' => $pct($dash['expense'] ?? 0, $prev['expense'] ?? 0), 'profit' => $pct($dash['profit'] ?? 0, $prev['profit'] ?? 0)],
            ],
            'needs' => $needs, 'gst_due' => $gstDue, 'opening_difference' => (float) $opening['difference'],
            'chart' => $dash['chart'] ?? [], 'cash_flow' => $cashFlow,
            'ageing' => $this->ageing($rcv['rows']), 'ageing_payable' => $this->ageing($pay['rows']), 'expenses_by_category' => $dash['top_expenses'] ?? [],
            'top_customers' => $this->top($rcv['rows']), 'top_suppliers' => $this->top($pay['rows']), 'latest_vouchers' => $latest, 'accounts' => $accounts,
            'can_payroll' => $canPayroll,
            'payroll' => $lastRun ? ['period' => $lastRun->period, 'status' => $lastRun->status, 'net' => (float) $lastRun->total_net, 'paid_on' => $lastRun->paid_on] : null,
            'petty_cash' => $pettySum ? ['balance' => $pettySum['balance'], 'float_limit' => $pettySum['float_limit'], 'low' => $pettySum['low'], 'replenish_needed' => $pettySum['replenish_needed']] : null,
        ]);
    }
}
