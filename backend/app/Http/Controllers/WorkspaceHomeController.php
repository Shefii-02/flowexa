<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /home/{workspace} — everything one mobile "workspace" Home shows, in one call, so the app never has to stitch ten endpoints together
 * (or show an empty block when one of them is not allowed for the user). Workspaces: sales, hr, administrators, marketing, accounts.
 *
 * Sections the user may not see, or tables a company does not use, come back as empty lists / nulls — never as an error — so a screen always renders.
 * A team head (owner / admin / team lead …) sees the whole company; everyone else sees their own numbers where that makes sense.
 */
class WorkspaceHomeController extends Controller
{
    private const PERMISSIONS = [
        'sales'          => ['leads.view', 'contacts.view', 'wa_agent.leads.view'],
        'hr'             => ['hr.manage', 'hr.attendance.view_all', 'hr.leave.approve', 'staff.view'],
        'administrators' => ['staff.view', 'staff.manage', 'settings.manage'],
        'marketing'      => ['meta_ads.view', 'instagram.view', 'templates.view', 'campaigns.view', 'wa_chat.message_sender.view'],
        'accounts'       => ['accounts.read', 'accounts.manage', 'billing.view'],
    ];

    private function has(string $table): bool
    {
        try { return Schema::hasTable($table); } catch (\Throwable) { return false; }
    }

    private function cid(): int { return (int) auth()->user()->company_id; }

    /** Run one section; a failure (missing table, odd data) leaves that section empty instead of breaking the whole screen. */
    private function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    public function show(string $workspace): JsonResponse
    {
        abort_unless(isset(self::PERMISSIONS[$workspace]), 404);
        $u = auth()->user()->loadMissing('role');
        abort_unless($u->isSuperAdmin() || $u->isOwner() || TeamMembersController::canSeeTeam($u) || $u->hasAnyPermission(self::PERMISSIONS[$workspace]), 403, 'This workspace is not available for your account.');

        return response()->json(['workspace' => $workspace, 'generated_at' => now()->toIso8601String()] + $this->{$workspace}($u, TeamMembersController::canSeeTeam($u)));
    }

    /**
     * GET /home/sales/feed?tab=hot|tasks|followups|installments&offset=0&limit=10 — one page of a Sales dashboard list, the signed-in person's own items.
     * Each item: {id, lead_id, name, phone, title, subtitle, badge, overdue}. Fetches one extra row to tell the app whether "Load more" is needed.
     */
    public function salesFeed(\Illuminate\Http\Request $r): JsonResponse
    {
        $u = auth()->user();
        abort_unless($u->isSuperAdmin() || $u->isOwner() || TeamMembersController::canSeeTeam($u) || $u->hasAnyPermission(self::PERMISSIONS['sales']), 403);
        $cid = $this->cid();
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

        return response()->json(['tab' => $tab, 'items' => array_slice($rows, 0, $limit), 'has_more' => $more, 'counts' => $counts]);
    }

    // ───────────────────────────── Sales ─────────────────────────────
    private function sales($u, bool $team): array
    {
        $cid = $this->cid();
        $today = Carbon::today();
        $leads = fn () => DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->when(!$team, fn ($q) => $q->where('assigned_to', $u->id));
        $tasks = fn () => DB::table('crm_tasks')->where('company_id', $cid)->when(!$team, fn ($q) => $q->where('assigned_to', $u->id));
        $now = now()->toDateTimeString();
        $calls = fn () => DB::table('lead_activities')->where('company_id', $cid)->where('kind', 'call')->when(!$team, fn ($q) => $q->where('user_id', $u->id));

        // "today" is counted the same way as "missed" below and the Leads page's Today's follow-ups card: leads whose follow-up is due today and still pending
        $dueToday = $this->safe(fn () => \App\Modules\Lead\Services\LeadFollowUpService::scopeTasks(
            DB::table('crm_tasks as t')->where('t.company_id', $cid), 'today_pending', $team ? null : (int) $u->id)->distinct()->count('t.lead_id'), 0);
        // "missed" means the same thing here as on the Leads page: a lead follow-up whose day passed and the lead was not called on it or within the
        // grace days after (not every open task of any kind that is merely past its date)
        $overdue = $this->safe(fn () => \App\Modules\Lead\Services\LeadFollowUpService::scopeTasks(
            DB::table('crm_tasks as t')->where('t.company_id', $cid), 'missed_pending', $team ? null : (int) $u->id)->distinct()->count('t.lead_id'), 0);
        $doneToday = $this->safe(fn () => $tasks()->where('status', 'done')->whereDate('completed_at', $today)->count(), 0);

        $stageCounts = $this->safe(fn () => $leads()->selectRaw('stage, COUNT(*) n')->groupBy('stage')->pluck('n', 'stage')->all(), []);
        $stages = [];
        foreach (['new' => 'New', 'contacted' => 'Contacted', 'follow_up' => 'Follow-up', 'enrolled' => 'Won', 'lost' => 'Lost'] as $k => $label) {
            $stages[] = ['key' => $k, 'label' => $label, 'count' => (int) ($stageCounts[$k] ?? 0)];
        }

        // same rule as the Contacts list: a salesperson counts the contacts of THEIR leads and the ones they added — not the company's whole book
        $contacts = fn () => DB::table('contacts')->where('company_id', $cid)->whereNull('deleted_at')
            ->when(!$team, fn ($q) => $q->where(fn ($w) => $w->whereIn('id', DB::table('leads')->whereNull('deleted_at')->whereIn('assigned_to', $u->leadOwnerIds())->select('contact_id'))->orWhere('created_by', $u->id)));

        return [
            // the stat cards on a sales member's home: active/total leads, new today vs yesterday, lost, and leads handed over this month
            'cards' => [
                'my_leads'  => ['active' => $this->safe(fn () => $leads()->whereNotIn('stage', ['enrolled', 'lost'])->count(), 0), 'total' => $this->safe(fn () => $leads()->count(), 0)],
                'new_leads' => ['today' => $this->safe(fn () => $leads()->where('created_at', '>=', $today->toDateTimeString())->count(), 0),
                    'prev' => $this->safe(fn () => $leads()->where('created_at', '>=', $today->copy()->subDay()->toDateTimeString())->where('created_at', '<', $today->toDateTimeString())->count(), 0)],
                // pending = still in the New stage and nobody has logged a call / note on it yet
                'untouched' => $this->safe(fn () => $leads()->where('stage', 'new')->whereNotExists(fn ($e) => $e->selectRaw('1')->from('lead_activities as la')->whereColumn('la.lead_id', 'leads.id'))->count(), 0),
                // missed calls: the last 2 days (today + yesterday) vs anything older
                'missed_calls' => [
                    'recent' => $this->safe(fn () => $calls()->where('direction', 'missed')->where('happened_at', '>=', $today->copy()->subDay()->toDateTimeString())->count(), 0),
                    'old'    => $this->safe(fn () => $calls()->where('direction', 'missed')->where('happened_at', '<', $today->copy()->subDay()->toDateTimeString())->count(), 0),
                ],
                // called: calls made today vs open (not won / lost) leads that have been called
                'called_open_leads' => $this->safe(fn () => $calls()->where('direction', '!=', 'missed')->whereIn('lead_id', $leads()->whereNotIn('stage', ['enrolled', 'lost'])->select('id'))->distinct()->count('lead_id'), 0),
                'lost'      => ['today' => $this->safe(fn () => $leads()->where('stage', 'lost')->where('lost_at', '>=', $today->toDateTimeString())->count(), 0),
                    'total' => $this->safe(fn () => $leads()->where('stage', 'lost')->count(), 0)],
                'transferred' => [
                    'from_me' => $this->safe(fn () => DB::table('lead_events')->where('company_id', $cid)->where('event', 'assigned')->where('created_at', '>=', now()->startOfMonth()->toDateTimeString())
                        ->whereRaw("JSON_EXTRACT(payload, '$.from') IS NOT NULL AND JSON_EXTRACT(payload, '$.from') != CAST('null' AS JSON)")
                        ->when(!$team, fn ($q) => $q->whereRaw("JSON_EXTRACT(payload, '$.from') = ?", [(int) $u->id]))->count(), 0),
                    'to_me' => $this->safe(fn () => DB::table('lead_events')->where('company_id', $cid)->where('event', 'assigned')->where('created_at', '>=', now()->startOfMonth()->toDateTimeString())
                        ->whereRaw("JSON_EXTRACT(payload, '$.from') IS NOT NULL AND JSON_EXTRACT(payload, '$.from') != CAST('null' AS JSON)")
                        ->when(!$team, fn ($q) => $q->whereRaw("JSON_EXTRACT(payload, '$.to') = ?", [(int) $u->id]))->count(), 0),
                ],
            ],
            // today's counts for the round icons on a sales member's home: new leads, follow-ups to do, missed / made calls, leads won
            'today' => [
                'new_leads' => $this->safe(fn () => $leads()->where('created_at', '>=', $today->toDateTimeString())->count(), 0),
                'followups' => $dueToday + $overdue,
                'missed'    => $this->safe(fn () => (fn () => DB::table('lead_activities')->where('company_id', $cid)->where('kind', 'call')->where('happened_at', '>=', $today->toDateTimeString())->when(!$team, fn ($q) => $q->where('user_id', $u->id)))()->where('direction', 'missed')->count(), 0),
                'called'    => $this->safe(fn () => (fn () => DB::table('lead_activities')->where('company_id', $cid)->where('kind', 'call')->where('happened_at', '>=', $today->toDateTimeString())->when(!$team, fn ($q) => $q->where('user_id', $u->id)))()->where('direction', '!=', 'missed')->count(), 0),
                'closed'    => $this->safe(fn () => $leads()->where('stage', 'enrolled')->where('enrolled_at', '>=', $today->toDateTimeString())->count(), 0),
            ],
            'followups' => ['done' => $doneToday, 'due_today' => $dueToday, 'overdue' => $overdue, 'total_today' => $doneToday + $dueToday],
            // "all over" figures shown inside the Home cards next to today's
            'totals' => [
                'leads'        => $this->safe(fn () => $leads()->count(), 0),
                'followups_open' => $this->safe(fn () => $tasks()->where('status', 'open')->count(), 0),
                'missed'       => $this->safe(fn () => DB::table('lead_activities')->where('company_id', $cid)->where('kind', 'call')->where('direction', 'missed')->when(!$team, fn ($q) => $q->where('user_id', $u->id))->count(), 0),
                'called'       => $this->safe(fn () => DB::table('lead_activities')->where('company_id', $cid)->where('kind', 'call')->where('direction', '!=', 'missed')->when(!$team, fn ($q) => $q->where('user_id', $u->id))->count(), 0),
                'closed'       => $this->safe(fn () => $leads()->where('stage', 'enrolled')->count(), 0),
                'transferred'  => [
                    'from_me' => $this->safe(fn () => DB::table('lead_events')->where('company_id', $cid)->where('event', 'assigned')
                        ->whereRaw("JSON_EXTRACT(payload, '$.from') IS NOT NULL AND JSON_EXTRACT(payload, '$.from') != CAST('null' AS JSON)")
                        ->when(!$team, fn ($q) => $q->whereRaw("JSON_EXTRACT(payload, '$.from') = ?", [(int) $u->id]))->count(), 0),
                    'to_me' => $this->safe(fn () => DB::table('lead_events')->where('company_id', $cid)->where('event', 'assigned')
                        ->whereRaw("JSON_EXTRACT(payload, '$.from') IS NOT NULL AND JSON_EXTRACT(payload, '$.from') != CAST('null' AS JSON)")
                        ->when(!$team, fn ($q) => $q->whereRaw("JSON_EXTRACT(payload, '$.to') = ?", [(int) $u->id]))->count(), 0),
                ],
            ],
            'kpis' => [
                'leads'    => ['total' => $this->safe(fn () => $leads()->count(), 0), 'new_today' => $this->safe(fn () => $leads()->where('created_at', '>=', $today->toDateTimeString())->count(), 0)],
                'contacts' => ['total' => $this->safe(fn () => $contacts()->count(), 0), 'new_week' => $this->safe(fn () => $contacts()->where('created_at', '>=', now()->subDays(7)->toDateTimeString())->count(), 0)],
                'chats'    => ['unread' => $this->safe(fn () => $this->unreadChats($cid), 0)],
                'deals'    => $this->safe(fn () => ['open' => DB::table('crm_deals')->where('company_id', $cid)->where('status', 'open')->count(),
                    'value' => (float) DB::table('crm_deals')->where('company_id', $cid)->where('status', 'open')->sum('value')], ['open' => 0, 'value' => 0]),
            ],
            'recent_chats' => $this->safe(fn () => $this->recentChats($cid), []),
            'followups_due' => $this->safe(fn () => $tasks()->where('status', 'open')->orderBy('due_at')->limit(4)->get(['id', 'title', 'type', 'due_at', 'contact_id'])
                ->map(fn ($t) => ['id' => $t->id, 'title' => $t->title, 'type' => $t->type, 'due_at' => $t->due_at, 'overdue' => $t->due_at && $t->due_at < $now,
                    'contact' => $t->contact_id ? DB::table('contacts')->where('id', $t->contact_id)->value('name') : null])->all(), []),
            'leads_by_stage' => $stages,
            // the leads people reached out about most recently — the "Hot leads" list on a sales member's own home
            'hot_leads' => $this->safe(fn () => DB::table('leads')->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->where('leads.company_id', $cid)->whereNull('leads.deleted_at')
                ->when(!$team, fn ($q) => $q->where('leads.assigned_to', $u->id))->whereNotIn('leads.stage', ['enrolled', 'lost'])
                ->orderByDesc('leads.updated_at')->limit(3)->get(['leads.id', 'leads.stage', 'leads.updated_at', 'c.name', 'c.phone'])
                ->map(fn ($l) => ['id' => $l->id, 'name' => $l->name ?: $l->phone, 'phone' => $l->phone, 'stage' => $l->stage, 'updated_at' => $l->updated_at])->all(), []),
        ];
    }

    private function unreadChats(int $cid): int
    {
        // People who messaged on WhatsApp in the last day.
        return (int) DB::table('message_logs')->where('company_id', $cid)->where('direction', 'inbound')->where('created_at', '>=', now()->subDay()->toDateTimeString())->distinct()->count('phone');
    }

    private function recentChats(int $cid): array
    {
        $rows = DB::table('message_logs')->where('company_id', $cid)->where('direction', 'inbound')->orderByDesc('id')->limit(60)->get(['phone', 'channel', 'content', 'type', 'created_at']);
        $seen = []; $out = [];
        foreach ($rows as $r) {
            if (isset($seen[$r->phone])) { continue; }
            $seen[$r->phone] = true;
            $c = json_decode((string) $r->content, true);
            $text = is_array($c) ? ($c['body'] ?? $c['text'] ?? $c['caption'] ?? ($c['text']['body'] ?? null)) : (is_string($c) ? $c : null);
            $out[] = ['phone' => $r->phone, 'name' => DB::table('contacts')->where('company_id', $cid)->where('phone', $r->phone)->value('name') ?: $r->phone,
                'channel' => in_array($r->channel, ['wa_chat', 'wa_cloud'], true) ? 'WhatsApp' : ucfirst((string) $r->channel),
                'preview' => is_string($text) ? mb_strimwidth($text, 0, 70, '…') : ucfirst((string) $r->type), 'at' => $r->created_at];
            if (count($out) >= 4) { break; }
        }

        return $out;
    }

    // ───────────────────────────── HR ─────────────────────────────
    private function hr($u, bool $team): array
    {
        $cid = $this->cid();
        $today = Carbon::today()->toDateString();
        $att = fn () => DB::table('hr_attendance')->where('company_id', $cid)->when(!$team, fn ($q) => $q->where('user_id', $u->id));
        $staff = $team ? DB::table('users')->where('company_id', $cid)->where('is_active', true)->count() : 1;
        $in = $this->safe(fn () => $att()->whereDate('work_date', $today)->whereNotNull('clock_in_at')->count(), 0);
        $late = $this->safe(fn () => $att()->whereDate('work_date', $today)->whereNotNull('clock_in_at')->where('late_minutes', '>', 0)->count(), 0);
        $onLeave = $this->safe(fn () => $att()->whereDate('work_date', $today)->where('status', 'on_leave')->count(), 0);
        $month = now()->startOfMonth()->toDateString();
        $daysSoFar = max(1, Carbon::parse($month)->diffInDays(Carbon::today()) + 1);
        $monthPresent = $this->safe(fn () => $att()->where('work_date', '>=', $month)->whereNotNull('clock_in_at')->count(), 0);

        $leave = fn () => DB::table('hr_leave_requests as l')->join('users as u', 'u.id', '=', 'l.user_id')->leftJoin('hr_leave_types as t', 't.id', '=', 'l.leave_type_id')
            ->where('l.company_id', $cid)->when(!$team, fn ($q) => $q->where('l.user_id', $u->id));

        $run = $this->safe(fn () => DB::table('hr_payroll_runs')->where('company_id', $cid)->orderByDesc('id')->first(), null);
        $payroll = null;
        if ($run) {
            $sum = $this->safe(fn () => DB::table('hr_payroll_items')->where('payroll_run_id', $run->id)->selectRaw('COALESCE(SUM(gross_pay),0) g, COALESCE(SUM(deductions),0) d, COALESCE(SUM(net_pay),0) n, COUNT(*) c')->first(), null);
            $payroll = ['period' => $run->period, 'status' => $run->status, 'gross' => (float) ($sum->g ?? 0), 'deductions' => (float) ($sum->d ?? 0), 'net' => (float) ($sum->n ?? 0), 'staff' => (int) ($sum->c ?? 0)];
        }

        return [
            'attendance' => ['staff' => $staff, 'present' => $in, 'on_time' => max(0, $in - $late), 'late' => $late, 'on_leave' => $onLeave, 'absent' => max(0, $staff - $in - $onLeave),
                'month_pct' => $team ? ($staff > 0 ? round($monthPresent / max(1, $staff * $daysSoFar) * 100, 1) : null) : round($monthPresent / $daysSoFar * 100, 1)],
            'leave' => [
                'pending' => $this->safe(fn () => $leave()->where('l.status', 'pending')->count(), 0),
                'requests' => $this->safe(fn () => $leave()->where('l.status', 'pending')->orderBy('l.start_date')->limit(3)
                    ->get(['l.id', 'u.name', 't.name as type', 'l.start_date', 'l.end_date', 'l.days'])
                    ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'type' => $r->type ?: 'Leave', 'from' => $r->start_date, 'to' => $r->end_date, 'days' => (float) $r->days])->all(), []),
            ],
            'payroll' => $payroll,
            'directory' => ['staff' => $staff, 'joining_soon' => $this->safe(fn () => DB::table('users')->where('company_id', $cid)->where('created_at', '>=', now()->startOfMonth()->toDateTimeString())->count(), 0)],
            'out_today' => $this->safe(fn () => DB::table('hr_attendance as a')->join('users as u', 'u.id', '=', 'a.user_id')->where('a.company_id', $cid)->whereDate('a.work_date', $today)
                ->where(fn ($w) => $w->where('a.status', 'on_leave')->orWhere('a.late_minutes', '>', 0))->limit(6)
                ->get(['u.name', 'a.status', 'a.late_minutes', 'a.clock_in_at'])
                ->map(fn ($r) => ['name' => $r->name, 'status' => $r->status === 'on_leave' ? 'on_leave' : 'late', 'late_minutes' => (int) $r->late_minutes, 'clock_in_at' => $r->clock_in_at])->all(), []),
        ];
    }

    // ───────────────────────── Administrators ─────────────────────────
    private function administrators($u, bool $team): array
    {
        $cid = $this->cid();
        $company = $u->company()->with('plan')->first();
        $users = fn () => DB::table('users')->where('company_id', $cid);
        $used = $users()->where('is_active', true)->count();
        $limit = $company?->plan?->max_users;

        $devices = $this->safe(fn () => DB::table('user_devices as d')->join('users as x', 'x.id', '=', 'd.user_id')->where('d.company_id', $cid)->whereNull('d.revoked_at')
            ->orderByDesc('d.last_active_at')->limit(5)->get(['d.device_name', 'd.platform', 'd.last_active_at', 'x.name as user'])
            ->map(fn ($d) => ['name' => $d->device_name ?: ucfirst((string) $d->platform), 'user' => $d->user, 'last_active_at' => $d->last_active_at])->all(), []);

        $integrations = [];
        if ($this->has('openwa_sessions')) {
            $n = DB::table('openwa_sessions')->where('company_id', $cid)->count();
            $ready = DB::table('openwa_sessions')->where('company_id', $cid)->whereIn('status', ['ready', 'READY'])->count();
            if ($n) { $integrations[] = ['name' => 'WhatsApp (WA Chat)', 'detail' => "$ready of $n sessions connected", 'ok' => $ready === $n]; }
        }
        if ($this->has('instagram_accounts')) {
            $n = DB::table('instagram_accounts')->where('company_id', $cid)->whereNull('deleted_at')->count();
            $ok = DB::table('instagram_accounts')->where('company_id', $cid)->whereNull('deleted_at')->where('is_active', true)->count();
            if ($n) { $integrations[] = ['name' => 'Instagram & Messenger', 'detail' => "$ok of $n accounts linked", 'ok' => $ok === $n]; }
        }
        if ($this->has('google_integrations')) {
            $g = DB::table('google_integrations')->where('company_id', $cid)->first();
            if ($g) { $integrations[] = ['name' => 'Google', 'detail' => $g->google_email ?: 'Connected', 'ok' => (bool) $g->is_active && !$g->last_error]; }
        }
        if ($this->has('meta_ad_accounts')) {
            $n = DB::table('meta_ad_accounts')->where('company_id', $cid)->whereNull('deleted_at')->count();
            if ($n) { $integrations[] = ['name' => 'Meta Ads', 'detail' => "$n ad account" . ($n === 1 ? '' : 's'), 'ok' => true]; }
        }

        $activity = collect();
        $this->safe(function () use ($cid, $activity) {
            DB::table('users')->where('company_id', $cid)->orderByDesc('id')->limit(3)->get(['name', 'created_at'])->each(fn ($x) => $activity->push(['text' => "{$x->name} joined the team", 'at' => $x->created_at]));
            DB::table('hr_leave_requests as l')->join('users as x', 'x.id', '=', 'l.user_id')->where('l.company_id', $cid)->whereNotNull('l.reviewed_at')->orderByDesc('l.reviewed_at')->limit(3)
                ->get(['x.name', 'l.status', 'l.reviewed_at'])->each(fn ($x) => $activity->push(['text' => "{$x->name}'s leave was {$x->status}", 'at' => $x->reviewed_at]));
            DB::table('user_devices as d')->join('users as x', 'x.id', '=', 'd.user_id')->where('d.company_id', $cid)->orderByDesc('d.created_at')->limit(3)
                ->get(['x.name', 'd.device_name', 'd.created_at'])->each(fn ($x) => $activity->push(['text' => "{$x->name} signed in on " . ($x->device_name ?: 'a new device'), 'at' => $x->created_at]));
        });

        return [
            'plan' => ['name' => $company?->plan?->name, 'seats_used' => $used, 'seats_limit' => $limit, 'renews_at' => $company?->plan_expires_at?->toDateString()],
            'staff' => ['total' => $users()->count(), 'active' => $used, 'inactive' => $users()->where('is_active', false)->count()],
            'roles' => $this->safe(fn () => DB::table('roles')->where('company_id', $cid)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'label'])
                ->map(fn ($r) => ['id' => $r->id, 'name' => $r->label ?: $r->name, 'users' => DB::table('users')->where('company_id', $cid)->where('role_id', $r->id)->count()])->all(), []),
            'devices' => ['active' => $this->safe(fn () => DB::table('user_devices')->where('company_id', $cid)->whereNull('revoked_at')->count(), 0), 'list' => $devices],
            'integrations' => $integrations,
            'recent_activity' => $activity->sortByDesc('at')->take(5)->values()->all(),
        ];
    }

    // ───────────────────────────── Marketing ─────────────────────────────
    private function marketing($u, bool $team): array
    {
        $cid = $this->cid();
        $since = Carbon::today()->subDays(29)->toDateString();
        $ins = fn () => DB::table('meta_insights')->where('company_id', $cid)->where('object_type', 'campaign')->where('date', '>=', $since);
        $t = $this->safe(fn () => $ins()->selectRaw('COALESCE(SUM(spend),0) spend, COALESCE(SUM(impressions),0) imp, COALESCE(SUM(clicks),0) clk, COALESCE(SUM(leads),0) leads')->first(), null);
        $daily = $this->safe(fn () => $ins()->where('date', '>=', Carbon::today()->subDays(6)->toDateString())->selectRaw('date d, SUM(leads) v')->groupBy('date')->pluck('v', 'd')->all(), []);
        $series = [];
        for ($i = 6; $i >= 0; $i--) { $d = Carbon::today()->subDays($i); $series[] = ['date' => $d->toDateString(), 'day' => $d->format('D')[0], 'leads' => (int) ($daily[$d->toDateString()] ?? 0)]; }

        $live = [];
        $this->safe(function () use ($cid, &$live) {
            $names = DB::table('meta_campaigns')->where('company_id', $cid)->whereNull('deleted_at')->where('status', 'ACTIVE')->limit(3)->get(['id', 'name', 'objective']);
            foreach ($names as $c) {
                $s = DB::table('meta_insights')->where('company_id', $cid)->where('object_type', 'campaign')->where('object_id', $c->id)->where('date', '>=', Carbon::today()->subDays(29)->toDateString())
                    ->selectRaw('COALESCE(SUM(spend),0) spend, COALESCE(SUM(clicks),0) clk, COALESCE(SUM(leads),0) leads, COALESCE(SUM(impressions),0) imp')->first();
                $live[] = ['type' => 'Meta ads', 'name' => $c->name, 'a' => ['label' => 'Spend', 'value' => (float) $s->spend, 'money' => true], 'b' => ['label' => 'Clicks', 'value' => (int) $s->clk], 'leads' => (int) $s->leads];
            }
            foreach (DB::table('openwa_message_sender_jobs')->where('company_id', $cid)->whereIn('status', ['running', 'scheduled', 'paused'])->orderByDesc('id')->limit(3)->get() as $j) {
                $live[] = ['type' => 'WhatsApp', 'name' => $j->campaign_name ?: "Campaign #{$j->id}", 'a' => ['label' => 'Sent', 'value' => (int) $j->sent], 'b' => ['label' => 'Total', 'value' => (int) $j->total],
                    'progress' => $j->total > 0 ? round($j->sent / $j->total, 3) : 0, 'status' => $j->status];
            }
        });

        $templates = $this->has('wa_templates') ? DB::table('wa_templates')->where('company_id', $cid) : null;

        return [
            'leads_30d' => (int) ($t->leads ?? 0), 'spend_30d' => (float) ($t->spend ?? 0),
            'cost_per_lead' => ($t->leads ?? 0) > 0 ? round($t->spend / $t->leads, 2) : null,
            'ctr' => ($t->imp ?? 0) > 0 ? round($t->clk / $t->imp * 100, 2) : null,
            'daily_leads' => $series,
            'tiles' => [
                'campaigns' => ['live' => $this->safe(fn () => DB::table('meta_campaigns')->where('company_id', $cid)->whereNull('deleted_at')->where('status', 'ACTIVE')->count(), 0)
                    + $this->safe(fn () => DB::table('openwa_message_sender_jobs')->where('company_id', $cid)->where('status', 'running')->count(), 0)],
                'templates' => ['total' => $this->safe(fn () => $templates?->count() ?? 0, 0), 'approved' => $this->safe(fn () => $templates ? (clone $templates)->whereRaw("LOWER(status) = 'approved'")->count() : 0, 0)],
                'flows' => ['total' => $this->safe(fn () => DB::table('instagram_flows')->where('company_id', $cid)->whereNull('deleted_at')->count(), 0), 'running' => $this->safe(fn () => DB::table('instagram_flows')->where('company_id', $cid)->whereNull('deleted_at')->where('is_active', true)->count(), 0)],
                'social' => ['accounts' => $this->safe(fn () => DB::table('instagram_accounts')->where('company_id', $cid)->whereNull('deleted_at')->count(), 0)],
            ],
            'live_campaigns' => $live,
            'flows' => $this->safe(fn () => DB::table('instagram_flows')->where('company_id', $cid)->whereNull('deleted_at')->orderByDesc('triggered_count')->limit(4)->get(['id', 'name', 'is_active', 'triggered_count'])
                ->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'active' => (bool) $f->is_active, 'runs' => (int) $f->triggered_count])->all(), []),
        ];
    }

    // ───────────────────────────── Accounts ─────────────────────────────
    private function accounts($u, bool $team): array
    {
        $cid = $this->cid();
        $wallet = Wallet::where('company_id', $cid)->first();
        $month = now()->startOfMonth()->toDateTimeString();
        $spent = $this->safe(fn () => DB::table('wallet_transactions')->where('company_id', $cid)->where('type', 'debit')->where('created_at', '>=', $month)->sum('amount'), 0);

        $recent = $this->safe(fn () => DB::table('acc_vouchers')->where('company_id', $cid)->where('is_cancelled', false)->orderByDesc('date')->orderByDesc('id')->limit(4)
            ->get(['id', 'type', 'number', 'date', 'total', 'narration'])
            ->map(fn ($v) => ['id' => $v->id, 'type' => $v->type, 'number' => $v->number, 'date' => $v->date, 'amount' => (float) $v->total,
                'direction' => in_array($v->type, ['receipt', 'sales', 'invoice', 'sale'], true) ? 'in' : 'out', 'title' => $v->narration ?: ucfirst((string) $v->type) . ' ' . $v->number])->all(), []);

        return [
            'wallet' => ['balance' => (float) ($wallet->balance ?? 0), 'spent_month' => (float) $spent,
                'by_source' => $this->safe(fn () => DB::table('wa_chat_charges')->where('company_id', $cid)->where('status', 'charged')->where('updated_at', '>=', $month)->selectRaw('source, SUM(credits) c')->groupBy('source')->pluck('c', 'source')->all(), [])],
            'recent_entries' => $recent,
            'books' => ['entries_month' => $this->safe(fn () => DB::table('acc_vouchers')->where('company_id', $cid)->where('is_cancelled', false)->where('date', '>=', now()->startOfMonth()->toDateString())->count(), 0),
                'ledgers' => $this->safe(fn () => DB::table('acc_ledgers')->where('company_id', $cid)->count(), 0)],
        ];
    }
}
