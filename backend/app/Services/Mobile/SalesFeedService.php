<?php

namespace App\Services\Mobile;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One page of a Sales Home list (hot leads · tasks · follow-ups · installments) — the signed-in person's own items.
 * Each item: {id, lead_id, name, phone, title, subtitle, badge, overdue, ...}. One extra row is fetched to tell the app whether "Load more" is needed.
 */
class SalesFeedService
{
    public const TABS = ['hot', 'tasks', 'followups', 'installments'];

    /** Run one section; a failure (missing table, odd data) leaves it empty instead of breaking the screen. */
    private function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    public function page(User $u, Request $r): array
    {
        $cid = (int) $u->company_id;
        $tab = (string) $r->query('tab', 'hot');
        abort_unless(in_array($tab, ['hot', 'tasks', 'followups', 'installments'], true), 422, 'Unknown list.');
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(30, max(1, (int) $r->query('limit', 10)));
        $endOfToday = Carbon::today()->endOfDay()->toDateTimeString();
        $today = Carbon::today()->toDateString();

        // the Tasks list is split Overdue / Today / Completed today — counts for all three ride along so the app can hide an empty one
        $scope = $tab === 'tasks' && in_array($r->query('scope'), ['overdue', 'today', 'done'], true) ? (string) $r->query('scope') : null;
        $startOfToday = Carbon::today()->toDateTimeString();
        $taskBase = fn () => DB::table('crm_tasks as t')->where('t.company_id', $cid)->where('t.assigned_to', $u->id)->where('t.type', '!=', 'followup');
        $counts = $tab === 'tasks' ? $this->safe(fn () => [
            'overdue' => $taskBase()->where('t.status', 'open')->where('t.due_at', '<', $startOfToday)->count(),
            'today'   => $taskBase()->where('t.status', 'open')->whereBetween('t.due_at', [$startOfToday, $endOfToday])->count(),
            'done'    => $taskBase()->where('t.status', 'done')->where('t.completed_at', '>=', $startOfToday)->count(),
        ], ['overdue' => 0, 'today' => 0, 'done' => 0]) : null;

        $isHr = $u->isOwner() || $u->hasPermission('hr.manage');   // HR may edit / waive installments, anyone following one up may record a payment or a follow-up
        $rows = $this->safe(function () use ($tab, $u, $cid, $offset, $limit, $endOfToday, $today, $scope, $startOfToday, $isHr) {
            if ($tab === 'hot') {
                return DB::table('leads')->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->where('leads.company_id', $cid)->whereNull('leads.deleted_at')
                    ->where('leads.assigned_to', $u->id)->whereNotIn('leads.stage', ['enrolled', 'lost'])
                    ->orderByRaw("FIELD(leads.priority, 'urgent', 'high', 'medium', 'low') = 0")->orderByRaw("FIELD(leads.priority, 'urgent', 'high', 'medium', 'low')")->orderByDesc('leads.updated_at')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)
                    ->get(['leads.id', 'leads.stage', 'leads.updated_at', 'leads.source', 'leads.priority', 'leads.origin_label', 'c.name', 'c.phone', 'c.email'])
                    ->map(fn ($l) => ['id' => $l->id, 'lead_id' => $l->id, 'name' => $l->name ?: $l->phone, 'phone' => $l->phone, 'title' => $l->name ?: $l->phone,
                        'subtitle' => str_replace('_', ' ', (string) $l->stage), 'at' => $l->updated_at, 'badge' => null, 'overdue' => false,
                        'stage' => $l->stage, 'priority' => $l->priority, 'source' => $l->source, 'origin' => $l->origin_label, 'email' => $l->email])->all();
            }
            if ($tab === 'tasks' || $tab === 'followups') {
                // open items due today or already late; the person's own
                return DB::table('crm_tasks as t')->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')->leftJoin('leads as l', 'l.id', '=', 't.lead_id')->leftJoin('contacts as lc', 'lc.id', '=', 'l.contact_id')
                    ->where('t.company_id', $cid)->where('t.assigned_to', $u->id)
                    ->when($scope === 'done', fn ($q) => $q->where('t.status', 'done')->where('t.completed_at', '>=', $startOfToday),
                        fn ($q) => $q->where('t.status', 'open')->where('t.due_at', '<=', $endOfToday))
                    ->when($scope === 'overdue', fn ($q) => $q->where('t.due_at', '<', $startOfToday))
                    ->when($scope === 'today', fn ($q) => $q->where('t.due_at', '>=', $startOfToday))
                    ->when($tab === 'followups', fn ($q) => $q->where('t.type', 'followup'), fn ($q) => $q->where('t.type', '!=', 'followup'))
                    ->when($scope === 'done', fn ($q) => $q->orderByDesc('t.completed_at'), fn ($q) => $q->orderBy('t.due_at'))->orderBy('t.id')->offset($offset)->limit($limit + 1)
                    ->get(['t.id', 't.title', 't.type', 't.due_at', 't.lead_id', 't.description', 't.priority as tpriority', 'l.source', 'l.priority', 'l.stage', 'l.origin_label', 'c.name as cname', 'c.phone as cphone', 'lc.name as lname', 'lc.phone as lphone', 'lc.email as lemail'])
                    ->map(fn ($t) => ['id' => $t->id, 'lead_id' => $t->lead_id, 'name' => $t->lname ?: $t->cname, 'phone' => $t->lphone ?: $t->cphone, 'title' => $t->title,
                        'subtitle' => trim(($t->lname ?: $t->cname ?: '') . ' · ' . $t->type, ' ·'), 'at' => $t->due_at, 'badge' => null, 'overdue' => $scope !== 'done' && $t->due_at < now()->startOfDay()->toDateTimeString(), 'done' => $scope === 'done',
                        'type' => $t->type, 'description' => $t->description, 'task_priority' => $t->tpriority, 'priority' => $t->priority, 'source' => $t->source,
                        'origin' => $t->origin_label, 'stage' => $t->stage, 'email' => $t->lemail])->all();
            }
            // installments to follow up today (or late) — same "who follows up" rule as the Installments page
            return DB::table('lead_installments as i')->join('lead_installment_plans as p', 'p.id', '=', 'i.plan_id')->join('leads as l', 'l.id', '=', 'i.lead_id')
                ->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as au', 'au.id', '=', 'i.assigned_to')
                ->where('i.company_id', $cid)->where('p.status', '!=', 'cancelled')->whereNull('l.deleted_at')->where('i.no_followup', false)
                ->whereIn('i.status', ['pending', 'partial'])->where('i.due_date', '<=', $today)
                ->where(fn ($w) => $w->where('i.assigned_to', $u->id)->orWhere(fn ($x) => $x->whereNull('i.assigned_to')->where('l.assigned_to', $u->id)))
                ->orderBy('i.due_date')->orderBy('i.id')->offset($offset)->limit($limit + 1)
                ->get(['i.*', 'au.name as assigned_name', 'l.source', 'l.priority', 'l.stage', 'l.origin_label', 'c.name as cname', 'c.phone as cphone', 'c.email as cemail'])
                ->map(fn ($i) => ['id' => $i->id, 'lead_id' => $i->lead_id, 'name' => $i->cname ?: $i->cphone, 'phone' => $i->cphone, 'title' => $i->cname ?: $i->cphone,
                    'subtitle' => 'Installment #' . $i->seq . ' · ₹' . number_format((float) $i->amount), 'at' => $i->due_date, 'badge' => null, 'overdue' => $i->due_date < $today,
                    'amount' => (float) $i->amount, 'seq' => $i->seq, 'inst' => app(\App\Modules\Lead\Services\InstallmentService::class)->decorate($i), 'is_hr' => $isHr, 'assigned_name' => $i->assigned_name, 'last_followup_at' => $i->last_followup_at, 'priority' => $i->priority, 'source' => $i->source, 'origin' => $i->origin_label, 'stage' => $i->stage, 'email' => $i->cemail])->all();
        }, []);

        $more = count($rows) > $limit;

        return ['tab' => $tab, 'items' => array_slice($rows, 0, $limit), 'has_more' => $more, 'counts' => $counts];
    }
}
