<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts' view of what the sales team converted: every enrolled lead with its deal, what has been collected, what is still owed and when, who is following it up, and
 * whether the admission is confirmed — per staff member and per customer. Read-only; confirming an admission is done with the lead verification actions.
 */
class LeadSalesController extends Controller
{
    private function cid(): int { return (int) auth()->user()->company_id; }
    private function status(Lead $l): string { return $l->verified_at ? 'approved' : ($l->verification_rejected_at ? 'rejected' : 'pending'); }

    /** @return array{plans: \Illuminate\Support\Collection, insts: \Illuminate\Support\Collection, paid: \Illuminate\Support\Collection} */
    private function installmentData(array $leadIds): array
    {
        if (! $leadIds || ! Schema::hasTable('lead_installment_plans')) { return ['plans' => collect(), 'insts' => collect(), 'paid' => collect()]; }
        $plans = DB::table('lead_installment_plans')->where('company_id', $this->cid())->whereIn('lead_id', $leadIds)->where('status', '!=', 'cancelled')->orderByDesc('id')->get()->unique('lead_id')->keyBy('lead_id');
        $insts = DB::table('lead_installments')->whereIn('plan_id', $plans->pluck('id'))->orderBy('seq')->get()->groupBy('lead_id');
        $paid = DB::table('lead_installment_payments')->whereIn('installment_id', $insts->flatten()->pluck('id'))->whereNull('reversed_at')->selectRaw('installment_id, SUM(amount) paid')->groupBy('installment_id')->pluck('paid', 'installment_id');
        return ['plans' => $plans, 'insts' => $insts, 'paid' => $paid];
    }

    /** GET /accounts/lead-sales?from=&to=&staff_id=&status=pending|approved|rejected — enrolled leads in the period, with collections, dues and confirmation */
    public function index(Request $r): JsonResponse
    {
        $from = $r->filled('from') ? Carbon::parse($r->query('from'))->startOfDay() : now()->startOfMonth();
        $to = $r->filled('to') ? Carbon::parse($r->query('to'))->endOfDay() : now()->endOfMonth();
        $leads = Lead::where('company_id', $this->cid())->where('stage', 'enrolled')->whereBetween('enrolled_at', [$from, $to])
            ->when($r->filled('staff_id'), fn ($q) => $q->where('assigned_to', (int) $r->query('staff_id')))
            ->when($r->query('status') === 'approved', fn ($q) => $q->whereNotNull('verified_at'))
            ->when($r->query('status') === 'pending', fn ($q) => $q->whereNull('verified_at')->whereNull('verification_rejected_at'))
            ->when($r->query('status') === 'rejected', fn ($q) => $q->whereNull('verified_at')->whereNotNull('verification_rejected_at'))
            ->with(['contact:id,name,phone', 'assignedTo:id,name', 'listing:id,title'])->orderByDesc('enrolled_at')->limit(500)->get();
        $ids = $leads->pluck('id')->all();
        ['plans' => $plans, 'insts' => $insts, 'paid' => $paid] = $this->installmentData($ids);
        $oneOff = $ids && Schema::hasTable('listing_sales') ? DB::table('listing_sales')->whereIn('lead_id', $ids)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('note')->orWhere('note', 'not like', 'Installment payment%'))->selectRaw('lead_id, SUM(amount) a')->groupBy('lead_id')->pluck('a', 'lead_id') : collect();
        $nextFu = $ids ? DB::table('crm_tasks')->where('type', 'followup')->where('status', 'open')->whereIn('lead_id', $ids)->selectRaw('lead_id, MIN(due_at) d')->groupBy('lead_id')->pluck('d', 'lead_id') : collect();
        $lastFu = $ids ? DB::table('lead_activities')->whereIn('lead_id', $ids)->selectRaw('lead_id, MAX(happened_at) d')->groupBy('lead_id')->pluck('d', 'lead_id') : collect();
        $today = today()->toDateString();

        $rows = $leads->map(function (Lead $l) use ($plans, $insts, $paid, $oneOff, $nextFu, $lastFu, $today) {
            $plan = $plans->get($l->id); $list = $insts->get($l->id, collect());
            $deal = (float) $l->sale_value;
            $collected = $plan ? (float) $list->sum(fn ($i) => (float) ($paid[$i->id] ?? 0)) : (float) ($oneOff[$l->id] ?? 0);
            $open = $list->filter(fn ($i) => in_array($i->status, ['pending', 'partial'], true));
            $overdue = (float) $open->filter(fn ($i) => $i->due_date < $today)->sum(fn ($i) => max(0, (float) $i->amount - (float) ($paid[$i->id] ?? 0)));
            $next = $open->sortBy('due_date')->first();
            return ['lead_id' => $l->id, 'customer' => $l->contact?->name ?: $l->contact?->phone, 'phone' => $l->contact?->phone, 'product' => $l->listing?->title,
                'staff_id' => $l->assigned_to, 'staff' => $l->assignedTo?->name, 'enrolled_at' => $l->enrolled_at?->toIso8601String(),
                'deal_value' => $deal, 'lead_cost' => $l->cost !== null ? (float) $l->cost : null, 'mode' => $plan ? 'installment' : 'full', 'collected' => round($collected, 2),
                'balance' => round(max(0, ($plan ? (float) $plan->total_amount : $deal) - $collected), 2), 'overdue' => round($overdue, 2),
                'next_due' => $next ? ['date' => $next->due_date, 'amount' => round(max(0, (float) $next->amount - (float) ($paid[$next->id] ?? 0)), 2), 'seq' => (int) $next->seq] : null,
                'next_followup_at' => $nextFu[$l->id] ?? null, 'last_followup_at' => $lastFu[$l->id] ?? null, 'confirmation' => $this->status($l)];
        })->values();

        $byStaff = $rows->groupBy('staff_id')->map(fn ($g) => ['staff_id' => $g->first()['staff_id'], 'staff' => $g->first()['staff'] ?? 'Unassigned', 'admissions' => $g->count(),
            'deal_value' => round($g->sum('deal_value'), 2), 'collected' => round($g->sum('collected'), 2), 'balance' => round($g->sum('balance'), 2), 'overdue' => round($g->sum('overdue'), 2),
            'pending' => $g->where('confirmation', 'pending')->count(), 'approved' => $g->where('confirmation', 'approved')->count()])->sortByDesc('deal_value')->values();
        return response()->json(['from' => $from->toDateString(), 'to' => $to->toDateString(),
            'totals' => ['admissions' => $rows->count(), 'deal_value' => round($rows->sum('deal_value'), 2), 'collected' => round($rows->sum('collected'), 2), 'balance' => round($rows->sum('balance'), 2), 'overdue' => round($rows->sum('overdue'), 2),
                'pending' => $rows->where('confirmation', 'pending')->count(), 'approved' => $rows->where('confirmation', 'approved')->count(), 'rejected' => $rows->where('confirmation', 'rejected')->count()],
            'by_staff' => $byStaff, 'data' => $rows]);
    }

    /** GET /accounts/customer-dues?view=overdue|today|upcoming|all — customers paying in installments: what they owe, what is overdue, the next dues, and who follows them up */
    public function dues(Request $r): JsonResponse
    {
        if (! Schema::hasTable('lead_installment_plans')) { return response()->json(['summary' => ['customers' => 0, 'overdue_amount' => 0, 'overdue_customers' => 0, 'today_amount' => 0, 'upcoming_amount' => 0], 'data' => []]); }
        $today = today()->toDateString(); $horizon = today()->addDays(30)->toDateString();
        $plans = DB::table('lead_installment_plans as p')->join('leads as l', 'l.id', '=', 'p.lead_id')->where('p.company_id', $this->cid())->where('p.status', '!=', 'cancelled')->whereNull('l.deleted_at')
            ->when($r->filled('staff_id'), fn ($q) => $q->where('l.assigned_to', (int) $r->query('staff_id')))->orderByDesc('p.id')->get(['p.id', 'p.lead_id', 'p.total_amount'])->unique('lead_id');
        $insts = DB::table('lead_installments')->whereIn('plan_id', $plans->pluck('id'))->orderBy('seq')->get()->groupBy('lead_id');
        $paid = DB::table('lead_installment_payments')->whereIn('installment_id', $insts->flatten()->pluck('id'))->whereNull('reversed_at')->selectRaw('installment_id, SUM(amount) paid')->groupBy('installment_id')->pluck('paid', 'installment_id');
        $leads = Lead::whereIn('id', $plans->pluck('lead_id'))->with(['contact:id,name,phone', 'assignedTo:id,name', 'listing:id,title'])->get()->keyBy('id');
        $nextFu = DB::table('crm_tasks')->where('type', 'followup')->where('status', 'open')->whereIn('lead_id', $plans->pluck('lead_id'))->selectRaw('lead_id, MIN(due_at) d')->groupBy('lead_id')->pluck('d', 'lead_id');

        $rows = $plans->map(function ($p) use ($insts, $paid, $leads, $nextFu, $today) {
            $l = $leads->get($p->lead_id); if (! $l) { return null; }
            $list = $insts->get($p->lead_id, collect())->map(function ($i) use ($paid, $today) {
                $bal = max(0, round((float) $i->amount - (float) ($paid[$i->id] ?? 0), 2)); $open = in_array($i->status, ['pending', 'partial'], true);
                return ['seq' => (int) $i->seq, 'due_date' => $i->due_date, 'amount' => (float) $i->amount, 'balance' => $bal, 'status' => $i->status, 'overdue' => $open && $i->due_date < $today, 'promised_on' => $i->promised_on, 'last_followup_at' => $i->last_followup_at];
            })->values();
            $open = $list->filter(fn ($i) => in_array($i['status'], ['pending', 'partial'], true));
            $overdue = $open->where('overdue', true);
            $next = $open->sortBy('due_date')->first();
            return ['lead_id' => (int) $p->lead_id, 'customer' => $l->contact?->name ?: $l->contact?->phone, 'phone' => $l->contact?->phone, 'product' => $l->listing?->title, 'staff' => $l->assignedTo?->name,
                'enrolled_at' => $l->enrolled_at?->toIso8601String(), 'deal_value' => (float) $l->sale_value, 'plan_total' => (float) $p->total_amount, 'paid' => round($list->sum('amount') - $list->sum('balance'), 2), 'balance' => round($open->sum('balance'), 2),
                'overdue_amount' => round($overdue->sum('balance'), 2), 'days_overdue' => $overdue->isEmpty() ? 0 : (int) Carbon::parse($overdue->min('due_date'))->diffInDays(today()),
                'next_due' => $next ? ['date' => $next['due_date'], 'amount' => $next['balance'], 'seq' => $next['seq']] : null, 'installments' => $list->all(),
                'promised_on' => $open->pluck('promised_on')->filter()->sort()->first(), 'last_followup_at' => $list->pluck('last_followup_at')->filter()->sort()->last(), 'next_followup_at' => $nextFu[$p->lead_id] ?? null,
                'confirmation' => $this->status($l)];
        })->filter(fn ($x) => $x && $x['balance'] > 0)->values();

        $summary = ['customers' => $rows->count(), 'overdue_amount' => round($rows->sum('overdue_amount'), 2), 'overdue_customers' => $rows->where('overdue_amount', '>', 0)->count(),
            'today_amount' => round($rows->sum(fn ($x) => collect($x['installments'])->where('due_date', $today)->whereIn('status', ['pending', 'partial'])->sum('balance')), 2),
            'upcoming_amount' => round($rows->sum(fn ($x) => collect($x['installments'])->whereIn('status', ['pending', 'partial'])->filter(fn ($i) => $i['due_date'] > $today && $i['due_date'] <= $horizon)->sum('balance')), 2)];
        $view = (string) $r->query('view', 'all');
        $rows = match ($view) {
            'overdue' => $rows->where('overdue_amount', '>', 0)->sortByDesc('days_overdue'),
            'today' => $rows->filter(fn ($x) => collect($x['installments'])->contains(fn ($i) => $i['due_date'] === $today && in_array($i['status'], ['pending', 'partial'], true))),
            'upcoming' => $rows->filter(fn ($x) => collect($x['installments'])->contains(fn ($i) => $i['due_date'] > $today && in_array($i['status'], ['pending', 'partial'], true)))->sortBy(fn ($x) => $x['next_due']['date'] ?? '9999'),
            default => $rows->sortBy(fn ($x) => $x['next_due']['date'] ?? '9999'),
        };
        return response()->json(['summary' => $summary, 'view' => $view, 'data' => $rows->take(300)->values()]);
    }
}
