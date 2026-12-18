<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** GET /app/sales/me/hot-leads — open leads assigned to me (not won, not lost), hottest priority first, then most recently updated. */
class HotLeadsForMe extends MeList
{
    public function tab(): string
    {
        return 'hot';
    }

    protected function rows(User $u, Request $r, int $offset, int $limit): array
    {
        $cid = (int) $u->company_id;

        return DB::table('leads')->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->where('leads.company_id', $cid)->whereNull('leads.deleted_at')
                ->where('leads.assigned_to', $u->id)->whereNotIn('leads.stage', ['enrolled', 'lost'])
                ->orderByRaw("FIELD(leads.priority, 'urgent', 'high', 'medium', 'low') = 0")->orderByRaw("FIELD(leads.priority, 'urgent', 'high', 'medium', 'low')")->orderByDesc('leads.updated_at')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)
                ->get(['leads.id', 'leads.stage', 'leads.updated_at', 'leads.source', 'leads.priority', 'leads.origin_label', 'c.name', 'c.phone', 'c.email'])
                ->map(fn ($l) => ['id' => $l->id, 'lead_id' => $l->id, 'name' => $l->name ?: $l->phone, 'phone' => $l->phone, 'title' => $l->name ?: $l->phone,
                    'subtitle' => str_replace('_', ' ', (string) $l->stage), 'at' => $l->updated_at, 'badge' => null, 'overdue' => false,
                    'stage' => $l->stage, 'priority' => $l->priority, 'source' => $l->source, 'origin' => $l->origin_label, 'email' => $l->email])->all();
    }
}
