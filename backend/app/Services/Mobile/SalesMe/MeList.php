<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * One Sales Home list for the signed-in person's OWN items (hot leads, tasks, follow-ups, installments), a page at a time.
 * Each list is its own class; this holds what they share: offset / limit paging (limit 10 by default, 30 at most) and "a failure leaves the list empty, never breaks the screen".
 * Response: {tab, items[], has_more, counts}. One extra row is fetched to know whether "Load more" is needed.
 */
abstract class MeList
{
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 30;

    /** hot | tasks | followups | installments */
    abstract public function tab(): string;

    /** Up to $limit + 1 rows starting at $offset (the extra row is only the "there is a next page" signal). */
    abstract protected function rows(User $u, Request $r, int $offset, int $limit): array;

    /** Extra totals that ride along with a page (the Tasks list sends Overdue / Today / Done); null when the list has none. */
    protected function counts(User $u, Request $r): ?array
    {
        return null;
    }

    public function page(User $u, Request $r): array
    {
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(self::MAX_LIMIT, max(1, (int) $r->query('limit', self::DEFAULT_LIMIT)));
        $rows = $this->safe(fn () => $this->rows($u, $r, $offset, $limit), []);

        return ['tab' => $this->tab(), 'items' => array_slice($rows, 0, $limit), 'has_more' => count($rows) > $limit, 'counts' => $this->counts($u, $r)];
    }

    /** Run one section; a failure (missing table, odd data) leaves it empty instead of breaking the screen. */
    protected function safe(callable $f, mixed $fallback = null): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }
}
