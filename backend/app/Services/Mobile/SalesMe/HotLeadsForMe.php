<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /app/sales/me/hot-leads — open leads assigned to me (not won, not lost): the ones I have NOT worked today first, hottest priority first, then
 * most recently updated. A lead I already called / messaged / logged an activity on today sinks to the bottom and is marked `done_today`, so the
 * top of the list is always what still needs me.
 */
class HotLeadsForMe extends MeList
{
    public function tab(): string
    {
        return 'hot';
    }

    protected function rows(User $u, Request $r, int $offset, int $limit): array
    {
        $cid = (int) $u->company_id;
        $today = now()->startOfDay()->toDateTimeString();
        $worked = "(COALESCE(leads.followed_up_at >= ?, 0) OR EXISTS (SELECT 1 FROM lead_activities la WHERE la.lead_id = leads.id AND la.user_id = ? AND la.kind <> 'note' AND la.happened_at >= ?))";

        return DB::table('leads')->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->where('leads.company_id', $cid)->whereNull('leads.deleted_at')
                ->where('leads.assigned_to', $u->id)->whereNotIn('leads.stage', ['enrolled', 'lost'])
                ->orderByRaw("{$worked} ASC", [$today, $u->id, $today])
                ->orderByRaw("FIELD(leads.priority, 'urgent', 'high', 'medium', 'low') = 0")->orderByRaw("FIELD(leads.priority, 'urgent', 'high', 'medium', 'low')")->orderByDesc('leads.updated_at')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)
                ->select(['leads.id', 'leads.stage', 'leads.updated_at', 'leads.source', 'leads.priority', 'leads.origin_label', 'c.name', 'c.phone', 'c.email'])->selectRaw("{$worked} as done_today", [$today, $u->id, $today])->get()
                ->map(fn ($l) => ['id' => $l->id, 'lead_id' => $l->id, 'name' => $l->name ?: $l->phone, 'phone' => $l->phone, 'title' => $l->name ?: $l->phone,
                    'subtitle' => str_replace('_', ' ', (string) $l->stage), 'at' => $l->updated_at, 'badge' => null, 'overdue' => false,
                    'stage' => $l->stage, 'priority' => $l->priority, 'source' => $l->source, 'origin' => $l->origin_label, 'email' => $l->email, 'done_today' => (bool) $l->done_today])->all();
    }
}
