<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use App\Modules\Lead\Services\LeadFollowUpService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The page behind each Sales Home stat card: GET /app/sales/cards/{card}?range=today|all&offset&limit. One method per card, all the signed-in person's OWN leads.
 *   my-leads · new-leads · follow-ups · missed-follow-ups · missed (missed calls) · contacted · converted · lost · transferred
 * `today` narrows each list to the card's own date (assigned / created / due / call / won / lost / moved today); `all` is the whole list.
 * Response: {card, range, items[], has_more, total}; every item is a lead row {id, lead_id, name, phone, title, subtitle, at, stage, …}.
 */
class CardLists
{
    public const CARDS = ['my-leads', 'new-leads', 'follow-ups', 'missed-follow-ups', 'missed', 'contacted', 'converted', 'lost', 'transferred'];
    private const MAX_LIMIT = 30;

    public function page(User $u, string $card, Request $r): array
    {
        $range = $r->query('range') === 'today' ? 'today' : 'all';
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(self::MAX_LIMIT, max(1, (int) $r->query('limit', 10)));
        $empty = ['items' => [], 'has_more' => false, 'total' => 0];

        try {
            $q = $this->query($u, $card, $range);
            $total = $this->countOf($q);
            $rows = $q->orderByDesc('at')->offset($offset)->limit($limit + 1)->get();
            $page = ['items' => $rows->take($limit)->map(fn ($x) => $this->row($x))->values()->all(), 'has_more' => $rows->count() > $limit, 'total' => $total];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $page = $empty;
        }

        return ['card' => $card, 'range' => $range] + $page;
    }

    /** One card's list for a range; the Home card figures use countOf() on this same query, so a card and its list can't disagree. */
    private function query(User $u, string $card, string $range)
    {
        return match ($card) {
            'my-leads'          => $this->myLeads($u, $range),
            'new-leads'         => $this->myLeads($u, $range, 'new'),
            'follow-ups'        => $this->tasks($u, $range === 'today' ? 'today_pending' : 'all_pending', $range),
            'missed-follow-ups' => $this->tasks($u, 'missed_pending', $range),
            'missed'            => $this->calls($u, $range, true),
            'contacted'         => $this->calls($u, $range, false),
            'converted'         => $this->closed($u, $range, 'enrolled', 'enrolled_at'),
            'lost'              => $this->closed($u, $range, 'lost', 'lost_at'),
            'transferred'       => $this->transferred($u, $range),
            default             => abort(404),
        };
    }

    /** Leads in the list (one row per lead). */
    private function countOf($q): int
    {
        return (int) DB::query()->fromSub(clone $q, 'x')->count();
    }

    /** @return array{today:int, all:int} the two tab totals of a card */
    public function totals(User $u, string $card): array
    {
        return ['today' => $this->countOf($this->query($u, $card, 'today')), 'all' => $this->countOf($this->query($u, $card, 'all'))];
    }

    /** one row per lead: the latest date / note of its calls, follow-ups or moves */
    private function perLead($q)
    {
        return $q->groupBy('l.id', 'l.stage', 'l.priority', 'l.source', 'c.name', 'c.phone');
    }

    private function base(User $u)
    {
        return DB::table('leads as l')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')
            ->where('l.company_id', $u->company_id)->whereNull('l.deleted_at')
            ->select('l.id', 'l.stage', 'l.priority', 'l.source', 'c.name', 'c.phone');
    }

    private function myLeads(User $u, string $range, ?string $stage = null)
    {
        $col = $stage ? 'l.created_at' : 'l.assigned_at';
        return $this->base($u)->where('l.assigned_to', $u->id)->when($stage, fn ($q) => $q->where('l.stage', $stage))
            ->when($range === 'today', fn ($q) => $q->where($col, '>=', Carbon::today()))->selectRaw("$col as at, l.stage as note");
    }

    /** follow-up tasks of my leads; $bucket is a LeadFollowUpService bucket, `all_pending` = every open follow-up. */
    private function tasks(User $u, string $bucket, string $range)
    {
        $q = $this->base($u)->join('crm_tasks as t', 't.lead_id', '=', 'l.id');
        if ($bucket === 'all_pending') {
            $q->where('t.type', 'followup')->where('t.status', 'open')->where('t.assigned_to', $u->id)
                ->whereNotIn('l.stage', LeadFollowUpService::closedStages());
        } else {
            LeadFollowUpService::scopeTasks($q, $bucket, (int) $u->id);
            if ($range === 'today') {
                $q->whereBetween('t.due_at', [now()->startOfDay(), now()->endOfDay()]);
            }
        }

        return $this->perLead($q)->selectRaw('MAX(t.due_at) as at, MAX(t.title) as note');
    }

    private function calls(User $u, string $range, bool $missed)
    {
        return $this->perLead($this->base($u)->join('lead_activities as a', 'a.lead_id', '=', 'l.id')->where('a.company_id', $u->company_id)
            ->where('a.kind', 'call')->where('a.user_id', $u->id)->where('a.direction', $missed ? '=' : '!=', 'missed')
            ->when($range === 'today', fn ($q) => $q->where('a.happened_at', '>=', Carbon::today()))
            )->selectRaw('MAX(a.happened_at) as at, MAX(a.direction) as note');
    }

    private function closed(User $u, string $range, string $stage, string $col)
    {
        return $this->base($u)->where('l.assigned_to', $u->id)->where('l.stage', $stage)
            ->when($range === 'today', fn ($q) => $q->where("l.$col", '>=', Carbon::today()))->selectRaw("l.$col as at, l.stage as note");
    }

    /** leads handed to me or away from me (single transfer or bulk reassign). */
    private function transferred(User $u, string $range)
    {
        $uid = (int) $u->id;
        return $this->perLead($this->base($u)->join('lead_events as e', 'e.lead_id', '=', 'l.id')->where('e.company_id', $u->company_id)
            ->whereIn('e.event', ['assigned', 'reassigned_bulk'])
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.from')) REGEXP '^[0-9]+\$'")
            ->where(fn ($w) => $w->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.to')) AS UNSIGNED) = ?", [$uid])
                ->orWhereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.from')) AS UNSIGNED) = ?", [$uid]))
            ->when($range === 'today', fn ($q) => $q->where('e.created_at', '>=', Carbon::today()))
            )->selectRaw("MAX(e.created_at) as at, MAX(IF(CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.to')) AS UNSIGNED) = ?, 'to me', 'from me')) as note", [$uid]);
    }

    private function row(object $x): array
    {
        $title = $x->name ?: $x->phone;
        return [
            'id' => $x->id, 'lead_id' => $x->id, 'name' => $x->name, 'phone' => $x->phone, 'title' => $title,
            'subtitle' => trim(str_replace('_', ' ', (string) $x->stage) . ($x->note && $x->note !== $x->stage ? ' · ' . $x->note : '')),
            'at' => $x->at, 'stage' => $x->stage, 'priority' => $x->priority, 'source' => $x->source, 'badge' => null, 'overdue' => false,
        ];
    }
}
