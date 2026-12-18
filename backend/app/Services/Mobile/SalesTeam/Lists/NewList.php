<?php

namespace App\Services\Mobile\SalesTeam\Lists;

use App\Services\Mobile\SalesTeam\TeamList;
use App\Services\Mobile\SalesTeam\TeamScope;
use Illuminate\Support\Facades\DB;

/** GET /app/sales/team/new — open leads nobody has touched (no activity at all), no-owner first. */
class NewList extends TeamList
{
    public function kind(): string
    {
        return 'new';
    }

    protected function rows(TeamScope $s, int $offset, int $limit): array
    {
        return $this->leadsWithOwner($s)->whereNotIn('leads.stage', ['enrolled', 'lost'])->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('lead_activities as a')->whereColumn('a.lead_id', 'leads.id'))
            ->orderByRaw('leads.assigned_to IS NULL DESC')->orderBy('leads.created_at')->offset($offset)->limit($limit + 1)->get($this->columns())
            ->map(fn ($l) => $this->shape($l, ($l->owner ?: 'No owner') . ' · untouched', $l->created_at))->all();
    }
}
