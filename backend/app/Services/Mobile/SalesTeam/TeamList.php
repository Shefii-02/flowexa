<?php

namespace App\Services\Mobile\SalesTeam;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * One drill-down list behind a Team card. Each kind is its own class; this holds what they share: the team scope, offset / limit paging
 * (limit 20 by default, 50 at most) and the row shape. Response: {kind, items[{id, lead_id, name, phone, title, subtitle, at, owner_id, owner, stage}], has_more}.
 */
abstract class TeamList
{
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT = 50;

    abstract public function kind(): string;

    /** Up to $limit + 1 rows from $offset (the extra row only tells the app there is a next page). */
    abstract protected function rows(TeamScope $s, int $offset, int $limit): array;

    public function page(User $u, Request $r): array
    {
        $scope = TeamScope::for($u);
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(self::MAX_LIMIT, max(1, (int) $r->query('limit', self::DEFAULT_LIMIT)));
        $rows = $this->safe(fn () => $this->rows($scope, $offset, $limit), []);

        return ['kind' => $this->kind(), 'items' => array_slice($rows, 0, $limit), 'has_more' => count($rows) > $limit];
    }

    protected function today(): string
    {
        return Carbon::today()->toDateTimeString();
    }

    /** The team's leads joined to the contact and the owner, ready to select {@see self::columns()}. */
    protected function leadsWithOwner(TeamScope $s)
    {
        return $s->leads($s->ids())->leftJoin('contacts as c', 'c.id', '=', 'leads.contact_id')->leftJoin('users as o', 'o.id', '=', 'leads.assigned_to');
    }

    /** The columns every list needs; a list that also reads a newer column (lost_at, enrolled_at, close_reason) names it in $extra, so the others keep working on a database that has not got it yet. */
    protected function columns(array $extra = []): array
    {
        return array_merge(['leads.id', 'leads.stage', 'leads.assigned_to', 'leads.created_at', 'leads.updated_at', 'c.name', 'c.phone', 'o.name as owner'], $extra);
    }

    protected function shape($l, string $sub, ?string $at): array
    {
        return ['id' => $l->id, 'lead_id' => $l->id, 'name' => $l->name ?: $l->phone, 'phone' => $l->phone, 'title' => $l->name ?: $l->phone,
            'subtitle' => $sub, 'at' => $at, 'owner_id' => $l->assigned_to, 'owner' => $l->owner, 'stage' => $l->stage];
    }

    protected function stageLabel($l): string
    {
        return ucfirst(str_replace('_', ' ', (string) $l->stage));
    }

    protected function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }
}
