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
    public const CARDS = ['my-leads', 'new-leads', 'follow-ups', 'missed-follow-ups', 'missed', 'contacted', 'converted', 'lost', 'transferred', 'transferred-to-me', 'transferred-from-me', 'switched'];
    private const MAX_LIMIT = 30;

    public function page(User $u, string $card, Request $r): array
    {
        $range = $r->query('range') === 'today' ? 'today' : 'all';
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(self::MAX_LIMIT, max(1, (int) $r->query('limit', 10)));
        $empty = ['items' => [], 'has_more' => false, 'total' => 0];

        try {
            $q = $this->filtered($this->query($u, $card, $range), $r);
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
            'transferred-to-me'   => $this->handovers($u, $range, true),
            'transferred-from-me' => $this->handovers($u, $range, false),
            'switched'          => $this->switched($u, $range),
            default             => abort(404),
        };
    }

    /**
     * The list's own search + filters, applied around the card query so every card gets them: ?q= (name / phone), ?stage=, ?priority=, ?source=,
     * ?type= (transfers: temporary|permanent), ?status= (transfers / switch requests).
     */
    private function filtered($q, Request $r)
    {
        $term = trim((string) $r->query('q', ''));
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
        return DB::query()->fromSub($q, 'x')
            ->when($term !== '', fn ($w) => $w->where(fn ($s) => $s->where('x.name', 'like', $like)->orWhere('x.phone', 'like', $like)
                ->orWhere('x.from_name', 'like', $like)->orWhere('x.to_name', 'like', $like)))
            ->when($r->query('stage'), fn ($w, $v) => $w->where('x.stage', (string) $v))
            ->when($r->query('priority'), fn ($w, $v) => $w->where('x.priority', (string) $v))
            ->when($r->query('source'), fn ($w, $v) => $w->where('x.source', (string) $v))
            ->when($r->query('type'), fn ($w, $v) => $w->where('x.handover_type', (string) $v))
            ->when($r->query('status'), fn ($w, $v) => $w->where('x.handover_status', (string) $v));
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
            ->select('l.id', 'l.stage', 'l.priority', 'l.source', 'c.name', 'c.phone')
            ->selectRaw('NULL as from_name, NULL as to_name, NULL as handover_type, NULL as handover_status');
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
        $q = $this->base($u)->where('l.assigned_to', $u->id)->where('l.stage', $stage)
            ->when($range === 'today', fn ($q) => $q->where("l.$col", '>=', Carbon::today()))->selectRaw("l.$col as at, l.stage as note");
        // a lost lead says why: the reason category + the free-text reason, and when it was last worked
        return $stage === 'lost'
            ? $q->selectRaw('l.lost_reason_category as lost_category, l.close_reason as lost_reason, l.created_at as lead_created_at, l.assigned_at as lead_assigned_at')
            : $q;
    }

    /**
     * Leads handed to me ($toMe) or away from me, from the handover log: who gave it (from), who has it now, the first owner, temporary or permanent,
     * the reason, when it started, the deadline (`ends_at` — when a temporary cover ends) and the lead's next follow-up. One row per lead (its latest handover).
     */
    private function handovers(User $u, string $range, bool $toMe)
    {
        $uid = (int) $u->id;
        $mine = $toMe ? 'h.to_user_id' : 'h.from_user_id';
        $q = DB::table('lead_handovers as h')->join('leads as l', 'l.id', '=', 'h.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')
            ->where('h.company_id', $u->company_id)->whereNull('l.deleted_at')->where($mine, $uid)
            ->whereRaw("h.id = (select max(h2.id) from lead_handovers as h2 where h2.lead_id = h.lead_id and h2." . ($toMe ? 'to_user_id' : 'from_user_id') . ' = ?)', [$uid])
            ->when($range === 'today', fn ($w) => $w->where('h.starts_at', '>=', Carbon::today()))
            ->select('l.id', 'l.stage', 'l.priority', 'l.source', 'c.name', 'c.phone')
            ->selectRaw('h.starts_at as at, h.type as handover_type, h.status as handover_status, h.id as handover_id, h.reason as handover_reason, h.notes as handover_notes, h.ends_at as deadline')
            ->selectRaw('h.from_user_id, h.to_user_id, l.original_owner_id, l.assigned_to as current_owner_id, h.return_to_user_id')
            ->selectRaw('(select name from users where id = h.from_user_id) as from_name, (select name from users where id = h.to_user_id) as to_name')
            ->selectRaw('(select name from users where id = coalesce(h.return_to_user_id, l.original_owner_id)) as original_owner_name')
            ->selectRaw('(select name from users where id = l.assigned_to) as current_owner_name')
            ->selectRaw("(select min(t.due_at) from crm_tasks t where t.lead_id = l.id and t.status = 'open') as next_follow_up_at")
            ->selectRaw("(select t2.title from crm_tasks t2 where t2.lead_id = l.id and t2.status = 'open' order by t2.due_at limit 1) as next_follow_up_title");
        return $q;
    }

    /** Switch requests (a staff member's request to hand some leads to a colleague) that I sent or that name me as the new owner. */
    private function switched(User $u, string $range)
    {
        $uid = (int) $u->id;
        return DB::table('lead_switch_requests as s')->where('s.company_id', $u->company_id)
            ->where(fn ($w) => $w->where('s.requested_by', $uid)->orWhere('s.to_user_id', $uid))
            ->when($range === 'today', fn ($w) => $w->where('s.created_at', '>=', Carbon::today()))
            ->selectRaw("(select id from leads where id = json_unquote(json_extract(s.lead_ids, '$[0]'))) as id")
            ->selectRaw("(select stage from leads where id = json_unquote(json_extract(s.lead_ids, '$[0]'))) as stage, NULL as priority, NULL as source")
            ->selectRaw("(select group_concat(distinct ct.name separator ', ') from leads sl join contacts ct on ct.id = sl.contact_id where json_contains(s.lead_ids, cast(sl.id as char))) as name, NULL as phone")
            ->selectRaw('s.created_at as at, s.status as handover_status, NULL as handover_type, s.id as switch_id, s.lead_count, s.reason as handover_reason, s.review_note, s.reviewed_at, s.moved_count')
            ->selectRaw('(select name from users where id = s.requested_by) as from_name, (select name from users where id = s.to_user_id) as to_name')
            ->selectRaw('(select name from users where id = s.reviewed_by) as reviewed_by_name');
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
        ] + $this->extras($x);
    }

    /** The detail fields only some cards select (transfers, switch requests, lost reasons); absent ones are left out. */
    private function extras(object $x): array
    {
        $out = [];
        foreach (['handover_id', 'handover_type', 'handover_status', 'handover_reason', 'handover_notes', 'deadline', 'from_user_id', 'to_user_id', 'from_name', 'to_name',
            'original_owner_id', 'original_owner_name', 'current_owner_id', 'current_owner_name', 'next_follow_up_at', 'next_follow_up_title',
            'lost_category', 'lost_reason', 'lead_created_at', 'lead_assigned_at', 'switch_id', 'lead_count', 'review_note', 'reviewed_at', 'moved_count', 'reviewed_by_name'] as $k) {
            if (property_exists($x, $k) && $x->$k !== null) { $out[$k] = $x->$k; }
        }
        return $out;
    }
}
