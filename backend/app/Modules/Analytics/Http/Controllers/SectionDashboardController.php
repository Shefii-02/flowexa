<?php

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Lead\Services\LeadStageService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One dashboard per section — Tasks, Meta Ads, Instagram, Messenger, AI Agent — each living under its own URL prefix
 * (tasks/dashboard, meta-ads/dashboard, instagram/dashboard?channel=…, wa-agent/dashboard) so the same plan-module gate and permission
 * that guard the rest of that section guard its dashboard too.
 *
 * Every dashboard answers the same shape so the web page is one component:
 *   { title, range_days, kpis:[{label,value,hint?,tone?}], series:{title, lines:[{label,color,points:[{date,value}]}]}, lists:[{title,columns,rows}] }
 */
class SectionDashboardController extends Controller
{
    private const DAYS = 30;

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    /** Daily counts for the last DAYS days, zero-filled: ['2026-11-01' => 3, …]. */
    private function daily($rows): array
    {
        $by = collect($rows)->mapWithKeys(fn ($r) => [(string) $r->d => (float) $r->v]);
        $out = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $d = Carbon::today()->subDays($i)->toDateString();
            $out[] = ['date' => $d, 'value' => $by[$d] ?? 0];
        }

        return $out;
    }

    private function since(): string
    {
        return Carbon::today()->subDays(self::DAYS - 1)->startOfDay()->toDateTimeString();
    }

    /**
     * Tiles and lists may carry a `perm` (one permission, or a list of any-of): they are dropped for a user who holds none of them, so each
     * dashboard shows only the tiles that person's role / sections / extras allow. `perm` itself is never sent to the client.
     */
    private function visible(array $items): array
    {
        $u = auth()->user();

        return array_values(array_map(function ($i) use ($u) {
            // a card's secondary figure ("sub") may carry its own perm too
            if (isset($i['sub']['perm'])) {
                if ($u->hasAnyPermission((array) $i['sub']['perm'])) { unset($i['sub']['perm']); } else { unset($i['sub']); }
            }

            return array_diff_key($i, ['perm' => 1]);
        }, array_filter($items, fn ($i) => empty($i['perm']) || $u->hasAnyPermission((array) $i['perm']))));
    }

    private function respond(string $title, array $kpis, string $seriesTitle, array $lines, array $lists): JsonResponse
    {
        $kpis = $this->visible($kpis);
        $lists = $this->visible($lists);

        return response()->json([
            'title' => $title, 'range_days' => self::DAYS, 'kpis' => $kpis,
            'series' => ['title' => $seriesTitle, 'lines' => $lines], 'lists' => $lists,
        ]);
    }

    // ─────────────────────────── Tasks ───────────────────────────

    /** GET /tasks/dashboard — the company's tasks for a team head / admin, only your own for everyone else. */
    /** "whatsapp_cloud" → "WhatsApp Cloud API" (the label the rest of the app uses); an unknown key is spaced and capitalised, never shown raw. */
    private static function sourceLabel(string $key): string
    {
        $cfg = config('lead_sources')[$key]['label'] ?? null;
        return $cfg ?: ($key === '' ? '—' : ucwords(str_replace('_', ' ', $key)));
    }

    public function tasks(): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        $cid = $this->companyId();
        $team = TeamMembersController::canSeeTeam($u);
        $base = fn () => DB::table('crm_tasks')->where('company_id', $cid)->when(!$team, fn ($q) => $q->where('assigned_to', $u->id));
        $now = now()->toDateTimeString();

        $open = $base()->where('status', 'open');
        $kpis = [
            ['label' => 'Open', 'value' => (clone $open)->count()],
            ['label' => 'Due today', 'value' => (clone $open)->whereDate('due_at', today())->count(), 'tone' => 'amber'],
            ['label' => 'Overdue', 'value' => (clone $open)->where('due_at', '<', $now)->count(), 'tone' => 'red'],
            ['label' => 'Done today', 'value' => $base()->where('status', 'done')->whereDate('completed_at', today())->count(), 'tone' => 'green'],
            ['label' => 'Done this week', 'value' => $base()->where('status', 'done')->where('completed_at', '>=', now()->startOfWeek()->toDateTimeString())->count(), 'tone' => 'green'],
            ['label' => 'Follow-ups open', 'value' => (clone $open)->where('type', 'followup')->count()],
        ];

        $done = $this->daily($base()->where('status', 'done')->where('completed_at', '>=', $this->since())
            ->selectRaw('DATE(completed_at) d, COUNT(*) v')->groupBy('d')->get());
        $created = $this->daily($base()->where('created_at', '>=', $this->since())
            ->selectRaw('DATE(created_at) d, COUNT(*) v')->groupBy('d')->get());

        $lists = [[
            'title' => 'By type', 'columns' => ['Type', 'Open', 'Overdue', 'Done'],
            'rows' => $base()->selectRaw("type, SUM(status='open') o, SUM(status='open' AND due_at < ?) ov, SUM(status='done') dn", [$now])
                ->groupBy('type')->orderByDesc('o')->get()->map(fn ($r) => [ucfirst((string) $r->type), (int) $r->o, (int) $r->ov, (int) $r->dn])->all(),
        ]];
        if ($team) {
            $lists[] = [
                'title' => 'By person', 'columns' => ['Person', 'Open', 'Overdue', 'Done this week'],
                'rows' => DB::table('crm_tasks as t')->join('users as u', 'u.id', '=', 't.assigned_to')->where('t.company_id', $cid)
                    ->selectRaw("u.name, SUM(t.status='open') o, SUM(t.status='open' AND t.due_at < ?) ov, SUM(t.status='done' AND t.completed_at >= ?) w", [$now, now()->startOfWeek()->toDateTimeString()])
                    ->groupBy('u.id', 'u.name')->orderByDesc('o')->limit(20)->get()
                    ->map(fn ($r) => [$r->name, (int) $r->o, (int) $r->ov, (int) $r->w])->all(),
            ];
        }

        return $this->respond($team ? 'Tasks · whole team' : 'Tasks · mine', $kpis, 'Tasks created vs completed',
            [['label' => 'Created', 'color' => '#6366f1', 'points' => $created], ['label' => 'Completed', 'color' => '#16a34a', 'points' => $done]], $lists);
    }

    // ─────────────────────────── Meta Ads ───────────────────────────

    /** GET /meta-ads/dashboard — spend, reach and leads over the last 30 days. */
    public function metaAds(): JsonResponse
    {
        $cid = $this->companyId();
        $ins = fn () => DB::table('meta_insights')->where('company_id', $cid)->where('object_type', 'campaign')->where('date', '>=', Carbon::today()->subDays(self::DAYS - 1)->toDateString());
        $t = $ins()->selectRaw('COALESCE(SUM(spend),0) spend, COALESCE(SUM(impressions),0) imp, COALESCE(SUM(clicks),0) clk, COALESCE(SUM(leads),0) leads')->first();
        $ctr = $t->imp > 0 ? round($t->clk / $t->imp * 100, 2) : 0;
        $cpl = $t->leads > 0 ? round($t->spend / $t->leads, 2) : 0;
        $camps = fn () => DB::table('meta_campaigns')->where('company_id', $cid)->whereNull('deleted_at');
        $leadRows = fn () => DB::table('meta_leads')->where('company_id', $cid)->where('created_at', '>=', $this->since());

        $kpis = [
            ['label' => 'Spend (30 d)', 'perm' => 'meta_ads.view', 'value' => round((float) $t->spend, 2), 'format' => 'money'],
            ['label' => 'Impressions', 'value' => (int) $t->imp],
            ['label' => 'Clicks', 'value' => (int) $t->clk],
            ['label' => 'CTR', 'perm' => 'meta_ads.view', 'value' => $ctr, 'format' => 'percent'],
            ['label' => 'Leads', 'value' => (int) $t->leads, 'tone' => 'green'],
            ['label' => 'Cost per lead', 'perm' => 'meta_ads.view', 'value' => $cpl, 'format' => 'money'],
            ['label' => 'Active campaigns', 'value' => (clone $camps())->where('status', 'ACTIVE')->count()],
            ['label' => 'Ad accounts', 'value' => DB::table('meta_ad_accounts')->where('company_id', $cid)->whereNull('deleted_at')->where('is_active', true)->count()],
            ['label' => 'Leads not processed', 'perm' => 'meta_ads.manage', 'value' => $leadRows()->whereIn('process_status', ['failed', 'error'])->count(), 'tone' => 'red'],
        ];

        $spend = $this->daily($ins()->selectRaw('date d, SUM(spend) v')->groupBy('date')->get());
        $leads = $this->daily($ins()->selectRaw('date d, SUM(leads) v')->groupBy('date')->get());

        $top = $ins()->selectRaw('object_id, SUM(spend) s, SUM(leads) l, SUM(clicks) c')->groupBy('object_id')->orderByDesc('s')->limit(8)->get();
        $names = DB::table('meta_campaigns')->whereIn('id', $top->pluck('object_id'))->pluck('name', 'id');

        return $this->respond('Meta Ads · last 30 days', $kpis, 'Daily spend and leads',
            [['label' => 'Spend', 'color' => '#6366f1', 'points' => $spend], ['label' => 'Leads', 'color' => '#16a34a', 'points' => $leads]],
            [[
                'title' => 'Top campaigns by spend', 'perm' => 'meta_ads.view', 'columns' => ['Campaign', 'Spend', 'Clicks', 'Leads', 'Cost / lead'],
                'rows' => $top->map(fn ($r) => [$names[$r->object_id] ?? "Campaign #{$r->object_id}", round((float) $r->s, 2), (int) $r->c, (int) $r->l, $r->l > 0 ? round($r->s / $r->l, 2) : '—'])->all(),
            ]]);
    }

    // ─────────────────────────── Instagram / Messenger ───────────────────────────

    /** GET /instagram/dashboard?channel=instagram|facebook — Messenger is the same engine on channel = facebook. */
    public function social(Request $request): JsonResponse
    {
        $channel = $request->query('channel') === 'facebook' ? 'facebook' : 'instagram';
        $cid = $this->companyId();
        $accounts = fn () => DB::table('instagram_accounts')->where('company_id', $cid)->where('channel', $channel)->whereNull('deleted_at');
        $accIds = $accounts()->pluck('id');
        $convs = fn () => DB::table('instagram_conversations')->where('company_id', $cid)->whereIn('instagram_account_id', $accIds);
        $msgs = fn () => DB::table('instagram_messages as m')->join('instagram_conversations as c', 'c.id', '=', 'm.instagram_conversation_id')
            ->where('c.company_id', $cid)->whereIn('c.instagram_account_id', $accIds)->where('m.created_at', '>=', $this->since());
        $runs = fn () => DB::table('instagram_flow_runs')->where('company_id', $cid)->whereIn('instagram_account_id', $accIds)->where('created_at', '>=', $this->since());

        $kpis = [
            ['label' => $channel === 'facebook' ? 'Pages connected' : 'Accounts connected', 'value' => $accounts()->where('is_active', true)->count()],
            ['label' => 'Conversations', 'value' => $convs()->count()],
            ['label' => 'Unread', 'value' => (int) $convs()->sum('unread_count'), 'tone' => 'amber'],
            ['label' => 'Needs a person', 'value' => $convs()->where('needs_agent', true)->count(), 'tone' => 'red'],
            ['label' => 'Messages received (30 d)', 'value' => $msgs()->where('m.direction', 'in')->count()],
            ['label' => 'Messages sent (30 d)', 'value' => $msgs()->where('m.direction', 'out')->count()],
            ['label' => 'Leads captured', 'perm' => ['leads.view', 'instagram.view'], 'value' => $convs()->whereNotNull('lead_id')->count(), 'tone' => 'green'],
            ['label' => 'Flow runs (30 d)', 'perm' => 'instagram.manage', 'value' => $runs()->count()],
            ['label' => 'Flow runs failed', 'perm' => 'instagram.manage', 'value' => $runs()->where('status', 'failed')->count(), 'tone' => 'red'],
        ];
        if ($channel === 'instagram') {
            $kpis[] = ['label' => 'Comment triggers (30 d)', 'value' => DB::table('instagram_comment_events')->where('company_id', $cid)->whereIn('instagram_account_id', $accIds)->where('created_at', '>=', $this->since())->count()];
        }

        $in = $this->daily($msgs()->where('m.direction', 'in')->selectRaw('DATE(m.created_at) d, COUNT(*) v')->groupBy('d')->get());
        $out = $this->daily($msgs()->where('m.direction', 'out')->selectRaw('DATE(m.created_at) d, COUNT(*) v')->groupBy('d')->get());

        $convCount = DB::table('instagram_conversations')->where('company_id', $cid)->whereIn('instagram_account_id', $accIds)
            ->selectRaw('instagram_account_id a, COUNT(*) n')->groupBy('a')->pluck('n', 'a');

        return $this->respond(($channel === 'facebook' ? 'Messenger' : 'Instagram') . ' · last 30 days', $kpis, 'Messages per day',
            [['label' => 'Received', 'color' => '#6366f1', 'points' => $in], ['label' => 'Sent', 'color' => '#16a34a', 'points' => $out]],
            [
                [
                    'title' => $channel === 'facebook' ? 'Pages' : 'Accounts', 'columns' => ['Name', 'Status', 'Conversations'] + ($channel === 'instagram' ? [3 => 'Followers'] : []),
                    'rows' => $accounts()->orderBy('name')->get()->map(fn ($a) => array_values(array_filter([
                        $a->username ? '@' . $a->username : ($a->page_name ?: $a->name), $a->is_active ? ucfirst((string) $a->status) : 'Disconnected', (int) ($convCount[$a->id] ?? 0),
                        $channel === 'instagram' ? (int) $a->followers_count : null,
                    ], fn ($v) => $v !== null)))->all(),
                ],
                [
                    'title' => 'Top flows', 'perm' => 'instagram.manage', 'columns' => ['Flow', 'Triggered', 'DMs sent', 'Leads'],
                    'rows' => DB::table('instagram_flows')->where('company_id', $cid)->whereIn('instagram_account_id', $accIds)->whereNull('deleted_at')
                        ->orderByDesc('triggered_count')->limit(8)->get()->map(fn ($f) => [$f->name, (int) $f->triggered_count, (int) $f->dms_sent, (int) $f->leads])->all(),
                ],
            ]);
    }

    // ─────────────────────────── CRM ───────────────────────────

    /** GET /crm/dashboard — contacts, the deals pipeline and what was won, whole company for a team head, own deals for everyone else. */
    public function crm(): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        $cid = $this->companyId();
        $team = TeamMembersController::canSeeTeam($u);
        $deals = fn () => DB::table('crm_deals')->where('company_id', $cid)->when(!$team, fn ($q) => $q->where('owner_id', $u->id));
        $month = now()->startOfMonth()->toDateTimeString();

        $open = $deals()->where('status', 'open');
        $won = $deals()->where('status', 'won')->where('closed_at', '>=', $month);
        $kpis = [
            ['label' => 'Contacts', 'value' => DB::table('contacts')->where('company_id', $cid)->whereNull('deleted_at')->count()],
            ['label' => 'New contacts (30 d)', 'value' => DB::table('contacts')->where('company_id', $cid)->whereNull('deleted_at')->where('created_at', '>=', $this->since())->count()],
            ['label' => 'Open deals', 'value' => (clone $open)->count()],
            ['label' => 'Pipeline value', 'perm' => ['contacts.manage', 'reports.view'], 'value' => round((float) (clone $open)->sum('value'), 2), 'format' => 'money'],
            ['label' => 'Won this month', 'value' => (clone $won)->count(), 'tone' => 'green'],
            ['label' => 'Won value', 'perm' => ['contacts.manage', 'reports.view'], 'value' => round((float) (clone $won)->sum('value'), 2), 'format' => 'money', 'tone' => 'green'],
            ['label' => 'Lost this month', 'value' => $deals()->where('status', 'lost')->where('closed_at', '>=', $month)->count(), 'tone' => 'red'],
            ['label' => 'Closing this week', 'value' => (clone $open)->whereBetween('expected_close_date', [today()->toDateString(), today()->addDays(7)->toDateString()])->count(), 'tone' => 'amber'],
        ];

        $created = $this->daily($deals()->where('created_at', '>=', $this->since())->selectRaw('DATE(created_at) d, COUNT(*) v')->groupBy('d')->get());
        $wonDaily = $this->daily($deals()->where('status', 'won')->where('closed_at', '>=', $this->since())->selectRaw('DATE(closed_at) d, COUNT(*) v')->groupBy('d')->get());

        $lists = [[
            'title' => 'Pipeline by stage', 'columns' => ['Stage', 'Deals', 'Value'],
            'rows' => $deals()->where('status', 'open')->selectRaw('stage, COUNT(*) n, COALESCE(SUM(value),0) v')->groupBy('stage')->orderByDesc('n')->get()
                ->map(fn ($r) => [ucfirst((string) $r->stage), (int) $r->n, round((float) $r->v, 2)])->all(),
        ]];
        if ($team) {
            $lists[] = [
                'title' => 'Deals by owner', 'columns' => ['Owner', 'Open', 'Open value', 'Won this month'],
                'rows' => DB::table('crm_deals as d')->join('users as u', 'u.id', '=', 'd.owner_id')->where('d.company_id', $cid)
                    ->selectRaw("u.name, SUM(d.status='open') o, COALESCE(SUM(CASE WHEN d.status='open' THEN d.value END),0) ov, SUM(d.status='won' AND d.closed_at >= ?) w", [$month])
                    ->groupBy('u.id', 'u.name')->orderByDesc('o')->limit(20)->get()
                    ->map(fn ($r) => [$r->name, (int) $r->o, round((float) $r->ov, 2), (int) $r->w])->all(),
            ];
        }

        return $this->respond($team ? 'CRM · whole team' : 'CRM · mine', $kpis, 'Deals created vs won',
            [['label' => 'Created', 'color' => '#6366f1', 'points' => $created], ['label' => 'Won', 'color' => '#16a34a', 'points' => $wonDaily]], $lists);
    }

    // ─────────────────────────── Leads ───────────────────────────

    /**
     * GET /leads/dashboard?from=&to=&staff_id= — funnel, sources and conversion for a date range (default: today).
     * Whole company for a team head (optionally one staff member), only your own leads otherwise.
     * "Stock" cards (total, active, follow-ups, unassigned) are the lead pile as it stands now; every other card is for the chosen dates.
     */
    public function leads(Request $request): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        $cid = $this->companyId();
        $team = TeamMembersController::canSeeTeam($u);

        // ── filters ──
        $from = rescue(fn () => Carbon::parse((string) $request->query('from'))->startOfDay(), Carbon::today(), false);
        $to = rescue(fn () => Carbon::parse((string) $request->query('to'))->endOfDay(), Carbon::today()->endOfDay(), false);
        if ($to->lt($from)) { [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()]; }
        if ($from->diffInDays($to) > 365) { $from = $to->copy()->subDays(365)->startOfDay(); }
        $staffId = $team && $request->filled('staff_id')
            ? (DB::table('users')->where('company_id', $cid)->where('id', $request->integer('staff_id'))->value('id') ?: null) : null;
        $owner = $team ? $staffId : $u->id;   // null = whole company
        $F = $from->toDateTimeString(); $T = $to->toDateTimeString();
        $days = (int) $from->diffInDays($to) + 1;
        $label = $from->isSameDay($to) ? ($from->isToday() ? 'today' : $from->format('j M')) : $from->format('j M') . ' – ' . $to->format('j M');
        // the same length of time just before, for the "previous period" comparison
        $pF = $from->copy()->subDays($days)->toDateTimeString(); $pT = $from->copy()->subSecond()->toDateTimeString();

        $leads = fn () => DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->when($owner, fn ($q) => $q->where('assigned_to', $owner));
        $won = LeadStageService::keysOfType($cid, 'won');
        $lostKeys = LeadStageService::keysOfType($cid, 'lost');
        $closed = array_merge($won, $lostKeys);
        $defaultCost = (float) DB::table('sales_activity_targets')->where('company_id', $cid)->whereNull('user_id')->value('default_lead_cost');
        // activity: by the chosen staff member, or (for a non-team user) on their own leads, or the whole company
        $acts = fn () => DB::table('lead_activities as a')->join('leads as l', 'l.id', '=', 'a.lead_id')->where('a.company_id', $cid)->whereNull('l.deleted_at')
            ->when($staffId, fn ($q) => $q->where('a.user_id', $staffId))
            ->when(!$team, fn ($q) => $q->where('l.assigned_to', $u->id));
        $costOf = fn ($q) => round((float) $q->selectRaw('COALESCE(SUM(COALESCE(cost, ?)), 0) c', [$defaultCost])->value('c'), 2);

        // ── numbers ──
        $total = $leads()->count();
        $created = fn ($a, $b) => $leads()->whereBetween('created_at', [$a, $b])->count();
        $newN = $created($F, $T);
        $conv = fn () => \App\Modules\Lead\Services\LeadRules::onlyCountedAdmissions($leads(), $cid)->whereIn('stage', $won)->whereBetween('enrolled_at', [$F, $T]);
        $convN = $conv()->count();
        $convCost = $costOf($conv());
        $deleted = DB::table('leads')->where('company_id', $cid)->whereBetween('deleted_at', [$F, $T])->when($owner, fn ($q) => $q->where('assigned_to', $owner))->count();
        // follow-ups due in the period: leads with an open follow-up TASK due then, or a call that booked a call-back then — one lead counted once
        // (this used to count call-backs only, so "Follow-ups due today 0" sat next to "Due today 4" from the tasks)
        $dueTaskLeads = DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at')
            ->where('t.type', 'followup')->where('t.status', 'open')->whereBetween('t.due_at', [$F, $T])->whereNotIn('l.stage', $closed)
            ->when($owner, fn ($q) => $q->where('t.assigned_to', $owner))->pluck('t.lead_id')->all();
        $dueCallLeads = (clone $acts())->whereBetween('a.next_follow_up_at', [$F, $T])->whereNotIn('l.stage', $closed)->pluck('a.lead_id')->all();
        $dueN = count(array_unique(array_merge($dueTaskLeads, $dueCallLeads)));
        // missed follow-ups: open follow-up tasks whose day has passed on a lead that is still open (same rule as the list the card links to)
        $missedN = DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at')
            ->where('t.type', 'followup')->where('t.status', 'open')->where('t.due_at', '<', Carbon::today()->toDateTimeString())->whereNotIn('l.stage', $closed)
            ->when($owner, fn ($q) => $q->where('t.assigned_to', $owner))->distinct()->count('t.lead_id');
        $untouched = $leads()->where('stage', 'new')->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id'))->count();
        $received = $leads()->whereBetween('created_at', [$F, $T]);

        // where each card leads: the Leads list, already filtered to exactly what the card counts (for the chosen staff member too)
        $link = fn (array $p, string $path = '/crm/leads') => $path . '?' . http_build_query(array_filter($p + ($staffId && $path === '/crm/leads' ? ['assigned_to' => $staffId] : []), fn ($v) => $v !== null && $v !== ''));
        $Fd = $from->toDateString(); $Td = $to->toDateString();
        $newL = $link(['created_from' => $Fd, 'created_to' => $Td]);
        $enrL = $link(['stage' => $won[0] ?? 'enrolled', 'closed_from' => $Fd, 'closed_to' => $Td]);
        $kpis = [
            ['label' => 'Total leads', 'value' => $total, 'link' => $link([]), 'sub' => ['label' => 'Unassigned', 'link' => $link(['unassigned' => 1]), 'perm' => 'leads.manage', 'value' => $team ? DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->whereNull('assigned_to')->count() : 0]],
            ['label' => "New leads · $label", 'value' => $newN, 'link' => $newL, 'sub' => ['label' => 'Previous period', 'link' => $link(['created_from' => substr($pF, 0, 10), 'created_to' => substr($pT, 0, 10)]), 'value' => $created($pF, $pT)]],
            ['label' => 'Active', 'value' => $leads()->whereNotIn('stage', $closed)->count(), 'link' => $link(['open' => 1]), 'sub' => ['label' => 'Follow-ups', 'link' => $link(['stage' => 'follow_up']), 'value' => $leads()->where('stage', 'follow_up')->count()]],
            ['label' => "Contacted · $label", 'value' => (clone $acts())->whereBetween('a.happened_at', [$F, $T])->distinct()->count('a.lead_id'), 'link' => $link(['contact_from' => $Fd, 'contact_to' => $Td]), 'sub' => ['label' => 'Calls / activities', 'link' => $link(['contact_from' => $Fd, 'contact_to' => $Td]), 'value' => (clone $acts())->whereBetween('a.happened_at', [$F, $T])->count()]],
            ['label' => "Enrolled · $label", 'value' => $convN, 'tone' => 'green', 'link' => $enrL, 'sub' => ['label' => 'Conversion', 'link' => $newL, 'value' => $newN > 0 ? round($convN / $newN * 100, 1) : 0, 'format' => 'percent']],
            ['label' => "Lost · $label", 'value' => $leads()->whereIn('stage', $lostKeys)->whereBetween('lost_at', [$F, $T])->count(), 'tone' => 'red', 'link' => $link(['stage' => $lostKeys[0] ?? 'lost', 'closed_from' => $Fd, 'closed_to' => $Td]), 'sub' => ['label' => 'Deleted', 'link' => $link(['from' => $Fd, 'to' => $Td], '/crm/leads/deleted'), 'value' => $deleted]],
            ['label' => "Conversion cost · $label", 'perm' => 'leads.manage', 'value' => $convCost, 'format' => 'money', 'link' => $enrL, 'sub' => ['label' => 'Per conversion', 'link' => $enrL, 'value' => $convN > 0 ? round($convCost / $convN, 2) : 0, 'format' => 'money']],
            ['label' => "Lead spend · $label", 'perm' => 'leads.manage', 'value' => $costOf($received), 'format' => 'money', 'link' => $newL, 'sub' => ['label' => 'Per lead', 'link' => $newL, 'value' => $newN > 0 ? round($costOf($leads()->whereBetween('created_at', [$F, $T])) / $newN, 2) : 0, 'format' => 'money']],
            ['label' => "Follow-ups due · $label", 'value' => $dueN, 'tone' => 'amber', 'link' => $link(['due_from' => $Fd, 'due_to' => $Td]), 'sub' => ['label' => 'Never contacted', 'link' => $link(['stage' => 'new', 'contacted' => 0]), 'value' => $untouched]],
            ['label' => 'Missed follow-ups', 'value' => $missedN, 'tone' => 'red', 'link' => $link(['due_to' => Carbon::yesterday()->toDateString(), 'open' => 1]), 'sub' => ['label' => 'Due today', 'link' => $link(['due_from' => Carbon::today()->toDateString(), 'due_to' => Carbon::today()->toDateString()]), 'value' => DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at')->where('t.type', 'followup')->where('t.status', 'open')->whereBetween('t.due_at', [Carbon::today()->toDateTimeString(), Carbon::today()->endOfDay()->toDateTimeString()])->whereNotIn('l.stage', $closed)->when($owner, fn ($q) => $q->where('t.assigned_to', $owner))->distinct()->count('t.lead_id')]],
            ['label' => "Sale value · $label", 'perm' => 'leads.manage', 'value' => round((float) $conv()->sum('sale_value'), 2), 'format' => 'money', 'tone' => 'green', 'link' => $enrL, 'sub' => ['label' => 'Per conversion', 'link' => $enrL, 'value' => $convN > 0 ? round((float) $conv()->sum('sale_value') / $convN, 2) : 0, 'format' => 'money']],
        ];

        // ── chart: at least a week, ending on the last chosen day ──
        $chartFrom = $days >= 7 ? $from->copy() : $to->copy()->subDays(6)->startOfDay();
        $series = function ($q, $col) use ($chartFrom, $to) {
            $rows = $q->whereBetween($col, [$chartFrom->toDateTimeString(), $to->toDateTimeString()])->selectRaw("DATE($col) d, COUNT(*) v")->groupBy('d')->get()->pluck('v', 'd');
            $out = [];
            for ($d = $chartFrom->copy(); $d->lte($to); $d->addDay()) { $out[] = ['date' => $d->toDateString(), 'value' => (float) ($rows[$d->toDateString()] ?? 0)]; }

            return $out;
        };

        $stageLabels = LeadStageService::all($cid)->pluck('label', 'key');
        $lists = [
            ['title' => "Enrolled · $label", 'columns' => ['Lead', 'Source', 'Staff', 'Cost', 'Sale value'],
                'rows' => DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as us', 'us.id', '=', 'l.assigned_to')
                    ->where('l.company_id', $cid)->whereNull('l.deleted_at')->whereIn('l.stage', $won)->whereBetween('l.enrolled_at', [$F, $T])
                    ->when($owner, fn ($q) => $q->where('l.assigned_to', $owner))->orderByDesc('l.enrolled_at')->limit(20)
                    ->get(['c.name as n', 'l.source', 'us.name as staff', 'l.cost', 'l.sale_value'])
                    ->map(fn ($r) => [$r->n ?: '—', self::sourceLabel((string) $r->source), $r->staff ?: '—', '₹' . number_format((float) ($r->cost ?? $defaultCost), 2), $r->sale_value ? '₹' . number_format((float) $r->sale_value, 2) : '—'])->all()],
            ['title' => 'By stage (now)', 'columns' => ['Stage', 'Leads'],
                'rows' => (function () use ($leads, $stageLabels) {   // in the company's own stage order
                    $n = $leads()->selectRaw('stage, COUNT(*) n')->groupBy('stage')->pluck('n', 'stage');

                    return $stageLabels->map(fn ($label, $key) => [$label, (int) ($n[$key] ?? 0)])->values()->all();
                })()],
            ['title' => "By source · $label", 'columns' => ['Source', 'New leads', 'Enrolled'],
                'rows' => $leads()->whereBetween('created_at', [$F, $T])->selectRaw('source, COUNT(*) n, SUM(stage IN (' . implode(',', array_map(fn ($k) => DB::getPdo()->quote($k), $won ?: ['_'])) . ')) e')
                    ->groupBy('source')->orderByDesc('n')->limit(10)->get()->map(fn ($r) => [self::sourceLabel((string) $r->source), (int) $r->n, (int) $r->e])->all()],
        ];
        if ($team && !$staffId) {
            $approvedSql = \App\Modules\Lead\Services\LeadRules::countedAdmissionsSql($cid, 'l');   // approved admissions only, when the company counts them that way
            $lists[] = [
                'title' => "By staff · $label", 'columns' => ['Staff', 'Calls', 'Contacted', 'New leads', 'Enrolled', 'Missed follow-ups'],
                'rows' => DB::table('users as us')->where('us.company_id', $cid)->where('us.is_active', true)
                    ->selectRaw("us.name,
                        (SELECT COUNT(*) FROM lead_activities a WHERE a.user_id = us.id AND a.happened_at BETWEEN ? AND ?) calls,
                        (SELECT COUNT(DISTINCT a.lead_id) FROM lead_activities a WHERE a.user_id = us.id AND a.happened_at BETWEEN ? AND ?) contacted,
                        (SELECT COUNT(*) FROM leads l WHERE l.assigned_to = us.id AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?) received,
                        (SELECT COUNT(*) FROM leads l WHERE l.assigned_to = us.id AND l.deleted_at IS NULL AND l.enrolled_at BETWEEN ? AND ?{$approvedSql}) converted,
                        (SELECT COUNT(DISTINCT t.lead_id) FROM crm_tasks t WHERE t.assigned_to = us.id AND t.type = 'followup' AND t.status = 'open' AND t.due_at < ? AND NOT EXISTS (SELECT 1 FROM lead_activities la WHERE la.lead_id = t.lead_id AND la.happened_at >= DATE(t.due_at) AND la.happened_at < DATE_ADD(DATE(t.due_at), INTERVAL 3 DAY))) missed", [$F, $T, $F, $T, $F, $T, $F, $T, today()->toDateTimeString()])
                    ->havingRaw('calls > 0 OR received > 0 OR converted > 0 OR missed > 0')->orderByDesc('calls')->limit(30)->get()
                    ->map(fn ($r) => [$r->name, (int) $r->calls, (int) $r->contacted, (int) $r->received, (int) $r->converted, (int) $r->missed])->all(),
            ];
        }

        $title = ($staffId ? 'Leads · ' . DB::table('users')->where('id', $staffId)->value('name') : ($team ? 'Leads · whole team' : 'Leads · mine')) . ' · ' . $label;
        $res = $this->respond($title, $kpis, 'New leads vs enrolled',
            [['label' => 'New leads', 'color' => '#6366f1', 'points' => $series($leads(), 'created_at')], ['label' => 'Enrolled', 'color' => '#16a34a', 'points' => $series($leads()->whereIn('stage', $won), 'enrolled_at')]], $lists);
        $payload = $res->getData(true);
        $payload['range_days'] = max($days, 7);
        $payload['filters'] = [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'staff_id' => $staffId,
            'staff' => $team ? DB::table('users')->where('company_id', $cid)->where('is_active', true)->orderBy('name')->get(['id', 'name'])->all() : [],
        ];

        return response()->json($payload);
    }

    // ─────────────────────────── HR ───────────────────────────

    /** GET /hr/dashboard — today's attendance, lateness and leave; the whole company for a team head, only yourself otherwise. */
    public function hr(): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        $cid = $this->companyId();
        $team = TeamMembersController::canSeeTeam($u);
        $att = fn () => DB::table('hr_attendance')->where('company_id', $cid)->when(!$team, fn ($q) => $q->where('user_id', $u->id));
        $leave = fn () => DB::table('hr_leave_requests')->where('company_id', $cid)->when(!$team, fn ($q) => $q->where('user_id', $u->id));
        $today = today()->toDateString();
        $month = now()->startOfMonth()->toDateString();

        $people = $team ? DB::table('users')->where('company_id', $cid)->where('is_active', true)->count() : 1;
        $in = $att()->whereDate('work_date', $today)->whereNotNull('clock_in_at');
        $present = (clone $in)->count();
        $kpis = [
            ['label' => $team ? 'Staff' : 'Me', 'value' => $people],
            ['label' => 'Clocked in today', 'value' => $present, 'tone' => 'green'],
            ['label' => 'Still working', 'value' => (clone $in)->whereNull('clock_out_at')->count()],
            ['label' => 'Not in yet', 'value' => max(0, $people - $present - $att()->whereDate('work_date', $today)->where('status', 'on_leave')->count()), 'tone' => 'amber'],
            ['label' => 'On leave today', 'value' => $att()->whereDate('work_date', $today)->where('status', 'on_leave')->count()],
            ['label' => 'Late today', 'value' => (clone $in)->where('late_minutes', '>', 0)->count(), 'tone' => 'red'],
            ['label' => 'Late (this month)', 'value' => $att()->where('work_date', '>=', $month)->where('late_minutes', '>', 0)->count(), 'tone' => 'red'],
            ['label' => 'Leave pending', 'perm' => ['hr.leave.approve', 'hr.manage'], 'value' => $leave()->where('status', 'pending')->count(), 'tone' => 'amber'],
        ];

        $daily = $this->daily($att()->where('work_date', '>=', Carbon::today()->subDays(self::DAYS - 1)->toDateString())->whereNotNull('clock_in_at')
            ->selectRaw('work_date d, COUNT(*) v')->groupBy('d')->get());
        $late = $this->daily($att()->where('work_date', '>=', Carbon::today()->subDays(self::DAYS - 1)->toDateString())->where('late_minutes', '>', 0)
            ->selectRaw('work_date d, COUNT(*) v')->groupBy('d')->get());

        $lists = [[
            'title' => 'Leave requests', 'columns' => ['Status', 'Requests', 'Days'],
            'rows' => $leave()->where('created_at', '>=', $this->since())->selectRaw('status, COUNT(*) n, COALESCE(SUM(days),0) d')->groupBy('status')->get()
                ->map(fn ($r) => [ucfirst((string) $r->status), (int) $r->n, (float) $r->d])->all(),
        ]];
        if ($team) {
            $lists[] = [
                'title' => 'Most late this month', 'columns' => ['Person', 'Late days', 'Minutes late'],
                'rows' => DB::table('hr_attendance as a')->join('users as u', 'u.id', '=', 'a.user_id')->where('a.company_id', $cid)
                    ->where('a.work_date', '>=', $month)->where('a.late_minutes', '>', 0)
                    ->selectRaw('u.name, COUNT(*) n, SUM(a.late_minutes) m')->groupBy('u.id', 'u.name')->orderByDesc('n')->limit(10)->get()
                    ->map(fn ($r) => [$r->name, (int) $r->n, (int) $r->m])->all(),
            ];
        }

        return $this->respond($team ? 'HR · whole team' : 'HR · mine', $kpis, 'Clock-ins vs late arrivals',
            [['label' => 'Clocked in', 'color' => '#16a34a', 'points' => $daily], ['label' => 'Late', 'color' => '#ef4444', 'points' => $late]], $lists);
    }

    // ─────────────────────────── AI Agent ───────────────────────────

    /** GET /wa-agent/dashboard — agents, conversations they handle and what they produce. */
    public function aiAgent(): JsonResponse
    {
        $cid = $this->companyId();
        $sess = fn () => DB::table('ai_agent_sessions')->where('company_id', $cid);
        $kpis = [
            ['label' => 'Active agents', 'perm' => 'wa_agent.ai.view', 'value' => DB::table('agent_playbooks')->where('company_id', $cid)->where('is_active', true)->count()],
            ['label' => 'Conversations', 'value' => $sess()->count()],
            ['label' => 'Active (7 d)', 'value' => $sess()->where('last_message_at', '>=', now()->subDays(7)->toDateTimeString())->count()],
            ['label' => 'New (30 d)', 'value' => $sess()->where('created_at', '>=', $this->since())->count()],
            ['label' => 'Qualified', 'perm' => 'wa_agent.leads.view', 'value' => $sess()->where('qualification_status', 'complete')->count(), 'tone' => 'green'],
            ['label' => 'Handed to a person', 'perm' => 'wa_agent.leads.view', 'value' => $sess()->where('qualification_status', 'escalated')->count(), 'tone' => 'amber'],
            ['label' => 'Knowledge documents', 'perm' => 'wa_agent.knowledge.view', 'value' => DB::table('ai_knowledge_base')->where('company_id', $cid)->count()],
            ['label' => 'Pipeline runs (30 d)', 'perm' => 'wa_agent.pipelines.view', 'value' => DB::table('ai_pipeline_runs')->where('company_id', $cid)->where('created_at', '>=', $this->since())->count()],
            ['label' => 'Pipeline runs failed', 'perm' => 'wa_agent.pipelines.view', 'value' => DB::table('ai_pipeline_runs')->where('company_id', $cid)->where('created_at', '>=', $this->since())->where('status', 'failed')->count(), 'tone' => 'red'],
        ];

        $started = $this->daily($sess()->where('created_at', '>=', $this->since())->selectRaw('DATE(created_at) d, COUNT(*) v')->groupBy('d')->get());
        $done = $this->daily($sess()->where('qualification_status', 'complete')->where('updated_at', '>=', $this->since())->selectRaw('DATE(updated_at) d, COUNT(*) v')->groupBy('d')->get());

        $byStatus = $sess()->selectRaw('qualification_status s, COUNT(*) n')->groupBy('s')->orderByDesc('n')->get();

        return $this->respond('AI Agent · last 30 days', $kpis, 'New conversations vs qualified',
            [['label' => 'New', 'color' => '#6366f1', 'points' => $started], ['label' => 'Qualified', 'color' => '#16a34a', 'points' => $done]],
            [
                ['title' => 'Conversations by outcome', 'perm' => 'wa_agent.leads.view', 'columns' => ['Outcome', 'Conversations'],
                    'rows' => $byStatus->map(fn ($r) => [ucfirst(str_replace('_', ' ', (string) $r->s)), (int) $r->n])->all()],
                ['title' => 'Agents', 'perm' => 'wa_agent.ai.view', 'columns' => ['Agent', 'Function', 'Status'],
                    'rows' => DB::table('agent_playbooks')->where('company_id', $cid)->orderByDesc('is_active')->limit(12)->get()
                        ->map(fn ($p) => [$p->agent_name ?: 'Agent', ucfirst(str_replace('_', ' ', (string) $p->function_key)), $p->is_active ? 'Active' : 'Off'])->all()],
            ]);
    }
}
