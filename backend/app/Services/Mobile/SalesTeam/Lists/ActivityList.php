<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;
use Illuminate\Support\Facades\DB;

/** GET /app/sales/team/activity — what the people I lead logged today (calls, notes, outcomes), newest first. */
class ActivityList extends TeamList
{
    public function kind(): string
    {
        return 'activity';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        $ids = $s->ids();
        $staffIds = $s->staffIds();

        return DB::table('lead_activities as a')->join('leads', 'leads.id', '=', 'a.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->leftJoin('users as o', 'o.id', '=', 'a.user_id')
            ->where('a.company_id', $s->companyId())->where('a.happened_at', '>=', $this->today())->when($ids !== null, fn ($q) => $q->whereIn('a.user_id', $staffIds))
            ->orderByDesc('a.happened_at')->offset($offset)->limit($limit + 1)->get(['leads.id', 'c.name', 'c.phone', 'a.kind', 'a.outcome', 'a.happened_at', 'o.name as owner', 'a.user_id'])
            ->map(fn ($a) => ['id' => $a->id, 'lead_id' => $a->id, 'name' => $a->name ?: $a->phone, 'phone' => $a->phone, 'title' => $a->name ?: $a->phone,
                'subtitle' => trim(ucfirst($a->kind) . ($a->outcome ? ' · ' . str_replace('_', ' ', $a->outcome) : '') . ' · ' . $a->owner, ' ·'), 'at' => $a->happened_at, 'owner_id' => $a->user_id, 'owner' => $a->owner])->all();
    }
}
