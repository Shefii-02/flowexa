<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /marketing/overview?days=7|30|90&channel=all|wa_chat|wa_cloud|instagram|messenger|widget|ads
 * The Marketing home in one call. Every block runs on its own: a missing table or column leaves that block empty (null / []) instead of breaking
 * the page, and a figure that can't be measured yet (e.g. clicks per campaign) is null rather than a made-up zero.
 */
class MarketingOverviewController extends Controller
{
    private const STAGES = ['new' => 'New', 'contacted' => 'Contacted', 'follow_up' => 'Follow-up', 'demo' => 'Demo', 'proposal' => 'Proposal', 'negotiation' => 'Negotiation', 'enrolled' => 'Enrolled'];
    private const SOURCES = ['wa_chat' => 'WA Chat', 'wa_cloud' => 'WhatsApp Cloud', 'whatsapp_cloud' => 'WhatsApp Cloud', 'meta_ads' => 'Meta Ads', 'instagram' => 'Instagram', 'messenger' => 'Messenger',
        'facebook' => 'Messenger', 'website_widget' => 'Website', 'widget' => 'Website', 'survey_form' => 'Survey form', 'manual' => 'Manual', 'import' => 'Import', 'referral' => 'Referral'];

    private function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }

    private function has(string $table, ?string $col = null): bool
    {
        try { return Schema::hasTable($table) && (!$col || Schema::hasColumn($table, $col)); } catch (\Throwable) { return false; }
    }

    /** ['value' => n, 'prev' => n, 'change' => % or null] */
    private function delta(float|int|null $now, float|int|null $prev): array
    {
        return ['value' => $now, 'prev' => $prev, 'change' => ($now !== null && $prev) ? round(($now - $prev) / $prev * 100, 1) : null];
    }

    public function show(Request $request): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        $cid = (int) $u->company_id;
        // Company-wide figures are for admins / team heads. Everyone else — and anyone ticking "My work" — sees only their own leads and campaigns:
        // message logs and ad spend aren't tied to a person, so those blocks are left out of a personal view instead of showing company totals.
        $wide = TeamMembersController::canSeeTeam($u);
        $mine = !$wide || $request->boolean('mine');
        $owners = $mine ? ($wide ? [(int) $u->id] : $u->leadOwnerIds()) : null;
        $days = in_array((int) $request->query('days', 7), [7, 30, 90], true) ? (int) $request->query('days', 7) : 7;
        $channel = (string) $request->query('channel', 'all');
        $to = Carbon::now();
        $from = Carbon::today()->subDays($days - 1);
        $prevFrom = (clone $from)->subDays($days);

        // channel chip → message_logs.channel values / lead sources
        $msgChannels = ['wa_chat' => ['wa_chat'], 'wa_cloud' => ['wa_cloud'], 'instagram' => ['instagram'], 'messenger' => ['messenger', 'facebook'], 'widget' => ['widget', 'website_widget']][$channel] ?? null;
        $leadSources = ['wa_chat' => ['wa_chat'], 'wa_cloud' => ['wa_cloud', 'whatsapp_cloud'], 'instagram' => ['instagram'], 'messenger' => ['messenger', 'facebook'], 'widget' => ['website_widget', 'widget'], 'ads' => ['meta_ads']][$channel] ?? null;
        $showMessages = $channel !== 'ads';

        $msgs = fn (Carbon $a, Carbon $b) => DB::table('message_logs')->where('company_id', $cid)->whereBetween('created_at', [$a, $b])
            ->when($msgChannels && $this->has('message_logs', 'channel'), fn ($q) => $q->whereIn('channel', $msgChannels));
        $leads = fn (Carbon $a, Carbon $b) => DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->whereBetween('created_at', [$a, $b])
            ->when($leadSources, fn ($q) => $q->whereIn('source', $leadSources))
            ->when($owners, fn ($q) => $q->whereIn('assigned_to', $owners));

        $jobs = fn (Carbon $a, Carbon $b) => DB::table('openwa_message_sender_jobs')->where('company_id', $cid)->whereIn('created_by', $owners ?? [])->whereBetween('created_at', [$a, $b]);
        $sent = fn ($a, $b) => $mine ? (int) $jobs($a, $b)->sum('sent') : ($showMessages ? (int) $msgs($a, $b)->where('direction', 'outbound')->count() : 0);
        $deliv = fn ($a, $b) => $mine ? 0 : ($showMessages ? (int) $msgs($a, $b)->where('direction', 'outbound')->whereNotNull('delivered_at')->count() : 0);
        $read = fn ($a, $b) => $mine ? 0 : ($showMessages ? (int) $msgs($a, $b)->where('direction', 'outbound')->whereNotNull('read_at')->count() : 0);
        // reply rate = outbound recipients who wrote back in the period
        $replied = fn ($a, $b) => $mine ? 0 : ($showMessages ? (int) $msgs($a, $b)->where('direction', 'inbound')->distinct()->count('phone') : 0);
        $spend = fn ($a, $b) => $mine ? 0.0 : (float) $this->safe(fn () => ($channel === 'all' || $channel === 'ads')
            ? DB::table('meta_insights')->where('company_id', $cid)->where('object_type', 'campaign')->whereBetween('date', [$a->toDateString(), $b->toDateString()])->sum('spend') : 0, 0);
        $rate = fn (int $n, int $d) => $d > 0 ? round($n / $d * 100, 1) : null;

        $now = ['sent' => $this->safe(fn () => $sent($from, $to), 0), 'deliv' => $this->safe(fn () => $deliv($from, $to), 0), 'read' => $this->safe(fn () => $read($from, $to), 0),
            'replied' => $this->safe(fn () => $replied($from, $to), 0), 'leads' => $this->safe(fn () => (int) $leads($from, $to)->count(), 0), 'spend' => $spend($from, $to)];
        $prev = ['sent' => $this->safe(fn () => $sent($prevFrom, $from), 0), 'deliv' => $this->safe(fn () => $deliv($prevFrom, $from), 0), 'read' => $this->safe(fn () => $read($prevFrom, $from), 0),
            'replied' => $this->safe(fn () => $replied($prevFrom, $from), 0), 'leads' => $this->safe(fn () => (int) $leads($prevFrom, $from)->count(), 0), 'spend' => $spend($prevFrom, $from)];

        $won = fn ($a, $b) => $this->safe(fn () => $leads($a, $b)->where('stage', 'enrolled')->selectRaw('COUNT(*) n, COALESCE(SUM(sale_value),0) v')->first(), null);
        $wNow = $won($from, $to); $wPrev = $won($prevFrom, $from);

        // ── daily series ──
        $byDay = $mine ? $this->safe(fn () => $jobs($from, $to)->selectRaw('DATE(created_at) d, SUM(sent) sent, 0 delivered, 0 rd, 0 replies')->groupBy('d')->get()->keyBy('d'), collect())
            : $this->safe(fn () => $msgs($from, $to)->selectRaw("DATE(created_at) d, SUM(direction='outbound') sent, SUM(direction='outbound' AND delivered_at IS NOT NULL) delivered, SUM(direction='outbound' AND read_at IS NOT NULL) rd, COUNT(DISTINCT CASE WHEN direction='inbound' THEN phone END) replies")
            ->groupBy('d')->get()->keyBy('d'), collect());
        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $d = (clone $from)->addDays($i)->toDateString(); $r = $byDay[$d] ?? null;
            $series[] = ['date' => $d, 'sent' => (int) ($r->sent ?? 0), 'delivered' => (int) ($r->delivered ?? 0), 'read' => (int) ($r->rd ?? 0), 'replies' => (int) ($r->replies ?? 0)];
        }
        $spark = fn (string $k) => array_column($series, $k);
        $leadByDay = $this->safe(fn () => $leads($from, $to)->selectRaw('DATE(created_at) d, COUNT(*) n')->groupBy('d')->pluck('n', 'd')->all(), []);
        $leadSpark = array_map(fn ($p) => (int) ($leadByDay[$p['date']] ?? 0), $series);

        // ── funnel (all leads created in the period, by the furthest stage reached = current stage; later stages include earlier ones) ──
        $stageCounts = $this->safe(fn () => $leads($from, $to)->selectRaw('stage, COUNT(*) n')->groupBy('stage')->pluck('n', 'stage')->all(), []);
        $order = array_keys(self::STAGES); $funnel = []; $reached = 0;
        foreach (array_reverse($order) as $k) { $reached += (int) ($stageCounts[$k] ?? 0); $funnel[$k] = $reached; }   // reached[k] = leads at k or beyond
        $funnelOut = []; $prevCount = null;
        foreach ($order as $k) {
            $c = $funnel[$k]; $funnelOut[] = ['key' => $k, 'label' => self::STAGES[$k], 'count' => $c, 'carry' => $prevCount ? round($c / $prevCount * 100) : null]; $prevCount = $c ?: null;
        }

        // ── leads by source with cost per lead + conversion ──
        $srcRows = $this->safe(fn () => $leads($from, $to)->selectRaw("COALESCE(NULLIF(source,''),'unknown') s, COUNT(*) n, SUM(stage='enrolled') w")->groupBy('s')->get(), collect());
        $sources = []; foreach ($srcRows as $r) {
            $label = self::SOURCES[$r->s] ?? ucwords(str_replace('_', ' ', (string) $r->s));
            $key = $label; $sources[$key] ??= ['name' => $label, 'leads' => 0, 'won' => 0, 'cost_per_lead' => null];
            $sources[$key]['leads'] += (int) $r->n; $sources[$key]['won'] += (int) $r->w;
        }
        if (isset($sources['Meta Ads']) && $sources['Meta Ads']['leads'] > 0 && $now['spend'] > 0) { $sources['Meta Ads']['cost_per_lead'] = round($now['spend'] / $sources['Meta Ads']['leads'], 2); }
        $sources = collect($sources)->map(fn ($s) => $s + ['conversion' => $s['leads'] ? round($s['won'] / $s['leads'] * 100, 1) : 0])->sortByDesc('leads')->values()->all();

        // ── campaign performance (WA Chat campaigns; the other channels' campaigns join as they report) ──
        $campaigns = $this->safe(fn () => DB::table('openwa_message_sender_jobs')->where('company_id', $cid)->where('created_at', '>=', $from)->when($owners, fn ($q) => $q->whereIn('created_by', $owners))->orderByDesc('id')->limit(20)
            ->get(['id', 'campaign_name', 'status', 'total', 'sent', 'failed', 'created_at'])->map(function ($j) use ($cid) {
                // delivery / read times are written by the message.ack webhook onto message_logs; each campaign recipient row points at its message by waha_message_id
                $x = $this->safe(fn () => DB::table('openwa_message_logs as o')->join('message_logs as m', fn ($join) => $join->on('m.company_id', '=', 'o.company_id')->on('m.wa_message_id', '=', 'o.waha_message_id'))
                    ->where('o.company_id', $cid)->where('o.job_id', $j->id)->selectRaw('SUM(m.delivered_at IS NOT NULL) d, SUM(m.read_at IS NOT NULL) r')->first(), null);
                return ['id' => $j->id, 'name' => $j->campaign_name ?: "Campaign #{$j->id}", 'channel' => 'WA Chat', 'status' => $j->status, 'sent' => (int) $j->sent, 'total' => (int) $j->total, 'failed' => (int) $j->failed,
                    'delivered' => $x ? (int) $x->d : null, 'read' => $x ? (int) $x->r : null, 'replied' => null, 'clicks' => null, 'leads' => null, 'revenue' => null, 'at' => $j->created_at];
            })->all(), []);

        // ── best time to send: replies by weekday × hour (0 = Mon) ──
        $heat = $mine ? [] : $this->safe(fn () => $msgs($from, $to)->where('direction', 'inbound')->selectRaw('WEEKDAY(created_at) dow, HOUR(created_at) h, COUNT(*) n')->groupBy('dow', 'h')->get()
            ->map(fn ($r) => [(int) $r->dow, (int) $r->h, (int) $r->n])->all(), []);

        // ── top templates (only when messages record which template they used) ──
        $col = $this->has('message_logs', 'template_name') ? 'template_name' : null;
        $templates = ($col && !$mine) ? $this->safe(fn () => $msgs($from, $to)->where('direction', 'outbound')->whereNotNull($col)->selectRaw("$col name, COUNT(*) sent, SUM(read_at IS NOT NULL) rd")->groupBy('name')->orderByDesc('sent')->limit(5)->get()
            ->map(fn ($t) => ['name' => $t->name, 'sent' => (int) $t->sent, 'read_pct' => $t->sent ? round($t->rd / $t->sent * 100) : null, 'reply_pct' => null])->all(), []) : [];

        // ── health & alerts ──
        $wallet = $this->safe(fn () => Wallet::where('company_id', $cid)->first(), null);
        $health = [
            'wallet_balance' => $mine ? null : (float) ($wallet->balance ?? 0),
            'templates_pending' => $this->has('wa_templates') ? (int) $this->safe(fn () => DB::table('wa_templates')->where('company_id', $cid)->whereRaw("LOWER(status) = 'pending'")->count(), 0) : 0,
            'templates_rejected' => $this->has('wa_templates') ? (int) $this->safe(fn () => DB::table('wa_templates')->where('company_id', $cid)->whereRaw("LOWER(status) = 'rejected'")->count(), 0) : 0,
            'sessions_disconnected' => $this->has('openwa_sessions') ? (int) $this->safe(fn () => DB::table('openwa_sessions')->where('company_id', $cid)->whereNotIn('status', ['ready', 'READY'])->count(), 0) : 0,
            'sessions_total' => $this->has('openwa_sessions') ? (int) $this->safe(fn () => DB::table('openwa_sessions')->where('company_id', $cid)->count(), 0) : 0,
            'opt_outs_week' => $this->has('message_blacklist') ? (int) $this->safe(fn () => DB::table('message_blacklist')->where('company_id', $cid)->where('created_at', '>=', now()->subDays(7))->count(), 0) : null,
        ];

        $cost = fn ($s, $l) => $l > 0 && $s > 0 ? round($s / $l, 2) : null;
        if ($mine) {   // company-level health (wallet, templates, channels, opt-outs) isn't one person's work
            $health = ['wallet_balance' => null, 'templates_pending' => null, 'templates_rejected' => null, 'sessions_disconnected' => null, 'sessions_total' => null, 'opt_outs_week' => null];
        }

        return response()->json([
            'days' => $days, 'channel' => $channel, 'scope' => $mine ? 'mine' : 'company', 'can_see_company' => $wide,
            'kpis' => [
                'sent' => $this->delta($now['sent'], $prev['sent']) + ['spark' => $spark('sent')],
                'delivered_rate' => $this->delta($rate($now['deliv'], $now['sent']), $rate($prev['deliv'], $prev['sent'])) + ['read_rate' => $rate($now['read'], $now['sent'])],
                'reply_rate' => $this->delta($rate($now['replied'], $now['sent']), $rate($prev['replied'], $prev['sent'])) + ['spark' => $spark('replies')],
                'leads' => $this->delta($now['leads'], $prev['leads']) + ['spark' => $leadSpark],
                'cost_per_lead' => $this->delta($cost($now['spend'], $now['leads']), $cost($prev['spend'], $prev['leads'])) + ['spend' => $now['spend']],
                'sales' => ['converted' => (int) ($wNow->n ?? 0), 'revenue' => (float) ($wNow->v ?? 0), 'prev_converted' => (int) ($wPrev->n ?? 0)],
            ],
            'series' => $series, 'funnel' => $funnelOut, 'campaigns' => $campaigns, 'sources' => $sources, 'heatmap' => $heat, 'templates' => $templates, 'health' => $health,
        ]);
    }
}
