<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\LeadActivity;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Calls / messages / meetings staff log on a lead — the raw data behind the daily sales-activity monitor. */
class LeadActivityController extends Controller
{
    public function __construct(private readonly LeadService $leads, private readonly LeadRepositoryInterface $repo) {}

    private function lead(int $id)
    {
        $u = auth()->user();
        return $this->leads->show($id, $u->company_id, $u->id, $u->hasPermission('leads.view_all'));   // 404 / 403 exactly like viewing the lead
    }

    /** GET /leads/{lead}/activities */
    public function index(int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        $rows = LeadActivity::where('lead_id', $l->id)->with('user:id,name')->orderByDesc('happened_at')->orderByDesc('id')->limit(100)->get();
        return response()->json(['data' => $rows->map(fn ($a) => [
            'id' => $a->id, 'kind' => $a->kind, 'direction' => $a->direction, 'outcome' => $a->outcome, 'first' => $a->is_first_contact, 'duration_seconds' => $a->duration_seconds,
            'notes' => $a->notes, 'next_follow_up_at' => $a->next_follow_up_at?->toIso8601String(), 'happened_at' => $a->happened_at->toIso8601String(), 'by' => $a->user?->name,
        ])]);
    }

    /** GET /leads/call-logs?scope=mine|all&kind=call&q= — recent calls (or other logged activity) across leads: mine by default; everyone's for those who see all leads. */
    public function callLogs(Request $request): JsonResponse
    {
        $u = auth()->user();
        $all = $request->query('scope') === 'all' && $u->hasPermission('leads.view_all');
        $kind = $request->query('kind', 'call');
        // everything except the direction / status picks, so the chips can show how many calls each would give
        $base = fn () => DB::table('lead_activities as a')
            ->join('leads as l', 'l.id', '=', 'a.lead_id')
            ->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.company_id', $u->company_id)->whereNull('l.deleted_at')
            ->when($kind !== 'all', fn ($x) => $x->where('a.kind', $kind))
            ->when(!$all, fn ($x) => $x->where('a.user_id', $u->id))
            ->when($request->filled('user_id') && $all, fn ($x) => $x->where('a.user_id', $request->integer('user_id')))
            ->when($request->filled('from'), fn ($x) => $x->where('a.happened_at', '>=', Carbon::parse($request->string('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($x) => $x->where('a.happened_at', '<=', Carbon::parse($request->string('to'))->endOfDay()))
            ->when($request->filled('q'), function ($x) use ($request) {
                $t = '%' . $request->string('q') . '%';
                $x->where(fn ($w) => $w->where('c.name', 'like', $t)->orWhere('c.phone', 'like', $t));
            });

        // ?page=1&per_page=30 pages the list (per_page 5–50); without `page` it is the whole list, up to 300, as before
        $paged = $request->filled('page');
        $page = max(1, $request->integer('page', 1));
        $per = min(50, max(5, $request->integer('per_page', 30)));

        $rows = $base()
            ->when($request->filled('direction'), fn ($x) => $x->where('a.direction', $request->string('direction')))
            // "received" = a call that was answered: incoming and connected
            ->when($request->query('status') === 'received', fn ($x) => $x->where('a.direction', 'incoming')->where('a.outcome', 'connected'))
            ->when($request->query('status') === 'not_reached', fn ($x) => $x->where('a.outcome', 'not_reachable'))
            ->when($request->filled('outcome'), fn ($x) => $x->where('a.outcome', $request->string('outcome')))
            ->orderByDesc('a.happened_at')->orderByDesc('a.id')
            ->when($paged, fn ($x) => $x->offset(($page - 1) * $per)->limit($per + 1), fn ($x) => $x->limit(300))   // the extra row only tells whether there is a next page
            ->get(['a.id', 'a.lead_id', 'a.kind', 'a.direction', 'a.outcome', 'a.duration_seconds', 'a.notes', 'a.next_follow_up_at', 'a.happened_at', 'c.name as contact_name', 'c.phone as contact_phone', 'u.name as by']);

        $more = $paged && $rows->count() > $per;
        if ($paged) { $rows = $rows->take($per)->values(); }

        $byDir = $base()->selectRaw('a.direction, count(*) as n')->groupBy('a.direction')->pluck('n', 'direction');
        $received = $base()->where('a.direction', 'incoming')->where('a.outcome', 'connected')->count();

        return response()->json(['data' => $rows, 'scope' => $all ? 'all' : 'mine', 'page' => $paged ? $page : null, 'has_more' => $more, 'counts' => [
            'all' => (int) $byDir->sum(), 'incoming' => (int) ($byDir['incoming'] ?? 0), 'outgoing' => (int) ($byDir['outgoing'] ?? 0),
            'missed' => (int) ($byDir['missed'] ?? 0), 'received' => $received,
        ]]);
    }

    /** POST /leads/{lead}/activities — log a call (or message / meeting). */
    public function store(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate([
            'kind'              => ['nullable', 'in:' . implode(',', LeadActivity::KINDS)],
            'direction'         => ['nullable', 'in:' . implode(',', LeadActivity::DIRECTIONS)],
            'outcome'           => ['nullable', 'in:' . implode(',', LeadActivity::OUTCOMES)],
            'duration_seconds'  => ['nullable', 'integer', 'min:0', 'max:86400'],
            'notes'             => ['nullable', 'string', 'max:2000'],
            'next_follow_up_at' => ['nullable', 'date', 'after:now'],
            'stage'             => ['nullable', \Illuminate\Validation\Rule::in(\App\Modules\Lead\Services\LeadStageService::keys((int) auth()->user()->company_id))],
            'happened_at'       => ['nullable', 'date', 'before_or_equal:now'],
            'close_followups'   => ['nullable', 'boolean'],   // going back a stage: the person chose to close the lead's pending follow-ups
            'priority'          => ['nullable', 'string', 'max:10'],   // of the follow-up booked with next_follow_up_at
        ]);
        $l = $this->lead($lead);
        $user = auth()->user();
        $kind = $d['kind'] ?? 'call';
        if (!empty($d['stage'])) {
            // closing or reopening from the call form needs the same note — the call's notes are it
            try { \App\Modules\Lead\Services\LeadService::assertStageNote($l->stage, $d['stage'], $d['notes'] ?? null); }
            catch (\App\Modules\Lead\Exceptions\LeadException $e) { throw \Illuminate\Validation\ValidationException::withMessages(['notes' => $e->getMessage()]); }
        }

        \App\Modules\Lead\Services\LeadService::assertNotAlreadyEnrolled($l, $d['stage'] ?? null);   // a customer is enrolled once per product
        $cancelled = [];
        $activity = DB::transaction(function () use ($l, $user, $d, $kind, &$cancelled) {
            \App\Models\Lead::whereKey($l->id)->lockForUpdate()->first();   // two calls logged at once must not both count as the first
            $first = $kind !== 'note' && !LeadActivity::where('lead_id', $l->id)->where('kind', '!=', 'note')->exists();   // a note is not a contact, so it is never the "first contact"
            $a = LeadActivity::create([
                'company_id' => $l->company_id, 'lead_id' => $l->id, 'user_id' => $user->id, 'kind' => $kind, 'direction' => $d['direction'] ?? 'outgoing',
                'outcome' => $d['outcome'] ?? null, 'is_first_contact' => $first, 'duration_seconds' => $d['duration_seconds'] ?? null,
                'notes' => $d['notes'] ?? null, 'next_follow_up_at' => $d['next_follow_up_at'] ?? null,
                'happened_at' => isset($d['happened_at']) ? Carbon::parse($d['happened_at']) : now(),
            ]);

            // keep the pipeline in step: an explicit stage wins; otherwise reaching a new lead → Contacted. A booked next follow-up then carries a
            // New / Contacted lead on to Follow-up — as a SECOND step, so the history shows both moves (New → Contacted → Follow up). No follow-up date: it stays Contacted.
            $stage = $d['stage'] ?? null;
            if (!$stage && $l->stage === 'new' && in_array($d['outcome'] ?? null, LeadActivity::REACHED, true)) { $stage = 'contacted'; }
            $hasFollowUp = !empty($d['next_follow_up_at']);
            $fromStage = $l->stage;
            $afterFirst = $stage ?: $l->stage;
            $toFollowUp = $hasFollowUp && in_array($afterFirst, ['new', 'contacted'], true);
            if ($stage && $stage !== $l->stage && !($toFollowUp && $stage === 'new')) {
                $this->repo->update($l, new UpdateLeadDTO(stage: $stage, followedUpAt: $kind === 'note' ? null : $a->happened_at, reason: $d['notes'] ?? null));
            } else {
                $this->repo->update($l, new UpdateLeadDTO(followedUpAt: $kind === 'note' ? null : $a->happened_at));
            }
            if (!empty($d['close_followups'])) {
                $ids = \App\Models\CrmTask::where('lead_id', $l->id)->where('type', 'followup')->where('status', 'open')->get(['id', 'synced_task_id']);
                \App\Models\CrmTask::whereIn('id', $ids->pluck('id')->merge($ids->pluck('synced_task_id')->filter()))->where('status', 'open')
                    ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Lead moved back to ' . ($stage ?: $l->stage)]);
                if ($ids->isNotEmpty()) { $this->repo->logEvent($l, 'followups_closed', ['count' => $ids->count(), 'reason' => 'moved back']); }
            }
            if ($toFollowUp && $l->stage !== 'follow_up') {
                $this->repo->update($l, new UpdateLeadDTO(stage: 'follow_up', reason: 'Next follow-up booked for ' . Carbon::parse($d['next_follow_up_at'])->format('j M Y, g:i A')));
            }
            $this->repo->logEvent($l, $kind . '_logged', ['activity_id' => $a->id, 'outcome' => $a->outcome, 'first' => $first, 'notes' => $a->notes]);
            // a booked "next follow-up" is the lead's one live follow-up task: it replaces (cancels) the earlier open one
            if (!empty($d['next_follow_up_at'])) {
                $cancelled = \App\Modules\Lead\Services\LeadFollowUpService::replace($l, Carbon::parse($d['next_follow_up_at']), $d['priority'] ?? null, $d['notes'] ?? null, (int) $user->id)['cancelled'];
                // moving on to Follow up leaves TWO lines in the activity log (notes — never counted as a contact): the Contacted step, then the follow-up
                if ($toFollowUp) {
                    $when = Carbon::parse($d['next_follow_up_at'])->format('j M Y, g:i A');
                    $lbl = \App\Modules\Lead\Services\LeadStageService::all((int) $l->company_id)->pluck('label', 'key');
                    $log = fn (string $text) => LeadActivity::create(['company_id' => $l->company_id, 'lead_id' => $l->id, 'user_id' => $user->id, 'kind' => 'note', 'direction' => 'outgoing',
                        'is_first_contact' => false, 'notes' => $text . ' (logged automatically)', 'happened_at' => now()]);
                    if ($afterFirst === 'contacted' && $fromStage !== 'contacted') { $log('Status changed ' . ($lbl[$fromStage] ?? $fromStage) . ' → ' . ($lbl['contacted'] ?? 'Contacted') . '.'); }
                    $log('Next follow-up set for ' . $when . ' — status changed ' . ($lbl[$afterFirst] ?? $afterFirst) . ' → ' . ($lbl['follow_up'] ?? 'Follow up') . '.');
                }
            }
            return $a;
        });

        return response()->json(['message' => ucfirst($kind) . ' logged.', 'cancelled' => $cancelled, 'data' => ['id' => $activity->id, 'first' => $activity->is_first_contact, 'stage' => $l->fresh()->stage]], 201);
    }

    /** PUT /leads/{lead}/cost — what this lead cost to get (ad spend etc.); feeds cost per converted lead. */
    public function cost(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate(['cost' => ['nullable', 'numeric', 'min:0', 'max:99999999']]);
        $l = $this->lead($lead);
        if ($l->stage === 'enrolled' && $l->verified_at && (float) ($d['cost'] ?? 0) !== (float) $l->cost && !\App\Modules\Lead\Services\LeadService::mayEditConfirmed(auth()->user())) { throw \App\Modules\Lead\Exceptions\LeadException::confirmedLocked(); }
        $l->update(['cost' => $d['cost'] ?? null]);
        return response()->json(['message' => 'Lead cost saved.', 'cost' => $l->fresh()->cost]);
    }

    /**
     * GET /leads/{lead}/campaigns — this contact's WhatsApp campaign history: how many campaigns were sent to this number, how many of those
     * got a reply, plus one row per campaign. "Responded" = the contact sent us a message within 7 days after that campaign message.
     */
    public function campaigns(int $lead): JsonResponse
    {
        $l = $this->lead($lead);
        $cid = (int) auth()->user()->company_id;
        $digits = preg_replace('/\D+/', '', (string) ($l->contact?->phone ?? ''));
        $tail = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
        if ($l->contact && !$l->contact->phoneLooksReal()) { $tail = ''; }   // a WhatsApp privacy id is not a phone number — match by contact only

        $rows = DB::table('campaign_contacts as cc')->join('campaigns as c', 'c.id', '=', 'cc.campaign_id')
            ->where('c.company_id', $cid)
            ->where(fn ($q) => $q->when($l->contact_id, fn ($w) => $w->where('cc.contact_id', $l->contact_id))
                ->when($tail !== '', fn ($w) => $w->orWhere('cc.phone', 'like', '%' . $tail)))
            ->orderByDesc(DB::raw('COALESCE(cc.sent_at, cc.created_at)'))->limit(200)
            ->get(['cc.id', 'cc.campaign_id', 'c.name', 'cc.status', 'cc.sent_at', 'cc.delivered_at', 'cc.read_at', 'cc.failed_reason', 'cc.pricing_category']);

        // everything this contact sent us (newest 1000), compared against each campaign send time
        $inbound = DB::table('message_logs')->where('company_id', $cid)->where('direction', 'inbound')
            ->where(fn ($q) => $q->when($l->contact_id, fn ($w) => $w->where('contact_id', $l->contact_id))
                ->when($tail !== '', fn ($w) => $w->orWhere('phone', 'like', '%' . $tail)))
            ->orderByDesc('created_at')->limit(1000)->pluck('created_at')->map(fn ($t) => Carbon::parse($t))->all();

        $items = $rows->map(function ($r) use ($inbound) {
            $sent = $r->sent_at ? Carbon::parse($r->sent_at) : null;
            $replies = $sent ? array_values(array_filter($inbound, fn ($t) => $t->gte($sent) && $t->lte($sent->copy()->addDays(7)))) : [];
            usort($replies, fn ($a, $b) => $a <=> $b);

            return ['id' => $r->id, 'campaign_id' => $r->campaign_id, 'name' => $r->name, 'status' => $r->status, 'category' => $r->pricing_category,
                'sent_at' => $sent?->toIso8601String(), 'delivered_at' => $r->delivered_at ? Carbon::parse($r->delivered_at)->toIso8601String() : null,
                'read_at' => $r->read_at ? Carbon::parse($r->read_at)->toIso8601String() : null, 'failed_reason' => $r->failed_reason,
                'responded' => count($replies) > 0, 'replies' => count($replies), 'first_reply_at' => $replies ? $replies[0]->toIso8601String() : null];
        })->values();

        $sentRows = $items->filter(fn ($i) => $i['sent_at'] !== null);

        return response()->json([
            'summary' => [
                'campaigns_sent' => $sentRows->pluck('campaign_id')->unique()->count(),
                'messages_sent' => $sentRows->count(),
                'delivered' => $items->filter(fn ($i) => $i['delivered_at'] !== null)->count(),
                'read' => $items->filter(fn ($i) => $i['read_at'] !== null)->count(),
                'failed' => $items->where('status', 'failed')->count(),
                'responded' => $sentRows->where('responded', true)->pluck('campaign_id')->unique()->count(),
                'response_rate' => $sentRows->count() ? round($sentRows->where('responded', true)->count() / $sentRows->count() * 100, 1) : 0,
                'last_sent_at' => $sentRows->first()['sent_at'] ?? null,
            ],
            'items' => $items,
            'note' => 'Responded = this contact messaged us within 7 days after the campaign message. WA Cloud campaigns only.',
        ]);
    }
}
