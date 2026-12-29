<?php

namespace App\Services\Mobile\SalesMe;

use App\Models\User;
use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Modules\Lead\Repositories\LeadRepository;
use Illuminate\Http\Request;

/**
 * GET /app/sales/my_leads?filter=… — the "My leads" page behind the Home cards: one endpoint, one `filter`, the signed-in person's OWN items.
 *
 *   leads ......... all · new · contacted · follow_ups (due today, still open) · missed (follow-ups missed) · called (a call / note logged today)
 *                   won (= closed) · lost (= lost_leads) · transferred
 *   installments .. installments_missed (due today or earlier: the due day counts as missed) · installments_upcoming (due later)
 *   tasks ......... tasks_missed (open, due before today) · tasks_pending (open, due today) · tasks_upcoming (open, scheduled after today) · tasks (missed + today)
 *
 * Lead filters reuse the Leads page's own filters, so a list here has exactly the leads its Home card counts. Spaces, dashes and case in `filter` do not matter
 * ("Follow-ups", "lost leads"). Paging: `offset` + `limit` (default 10, max 30). Response: {filter, kind: lead|installment|task, items[], has_more, total}.
 */
class MyLeads extends MeList
{
    public const LEADS = [
        'all', 'new', 'contacted', 'follow_ups', 'missed', 'called', 'won', 'lost', 'transferred', 'starred', 'assigned_today',
    ];
    public const INSTALLMENTS = ['installments_missed', 'installments_upcoming'];
    public const TASKS = ['tasks', 'tasks_missed', 'tasks_pending', 'tasks_upcoming'];

    private const ALIASES = ['closed' => 'won', 'lost_leads' => 'lost', 'followups' => 'follow_ups', 'follow_up' => 'follow_ups', 'my_leads' => 'all', '' => 'all',
        'installments' => 'installments_missed', 'installment' => 'installments_missed'];

    /** The canonical filter name, or null when it is not one we know. */
    public static function normalize(?string $raw): ?string
    {
        $f = trim((string) preg_replace('/[\s\-]+/', '_', strtolower((string) $raw)), '_');
        $f = self::ALIASES[$f] ?? $f;

        return in_array($f, [...self::LEADS, ...self::INSTALLMENTS, ...self::TASKS], true) ? $f : null;
    }

    public function tab(): string
    {
        return 'my_leads';
    }

    public function kind(string $filter): string
    {
        return in_array($filter, self::INSTALLMENTS, true) ? 'installment' : (in_array($filter, self::TASKS, true) ? 'task' : 'lead');
    }

    public function page(User $u, Request $r): array
    {
        $filter = self::normalize($r->query('filter'));
        abort_if($filter === null, 422, 'Unknown filter.');
        $offset = max(0, (int) $r->query('offset', 0));
        $limit = min(self::MAX_LIMIT, max(1, (int) $r->query('limit', self::DEFAULT_LIMIT)));
        $kind = $this->kind($filter);

        $page = match ($kind) {
            'installment' => $this->viaList(app(InstallmentsForMe::class), $u, $offset, $limit, ['state' => $filter === 'installments_upcoming' ? 'upcoming' : 'missed']),
            'task' => $this->viaList(app(TasksForMe::class), $u, $offset, $limit, ['scope' => ['tasks_missed' => 'overdue', 'tasks_pending' => 'today', 'tasks_upcoming' => 'upcoming'][$filter] ?? null]),
            default => $this->leads($u, $filter, $offset, $limit),
        };

        return ['filter' => $filter, 'kind' => $kind] + $page;
    }

    /** installments and tasks already have their own list classes; run them with the right state / scope. */
    private function viaList(MeList $list, User $u, int $offset, int $limit, array $extra): array
    {
        $p = $list->page($u, Request::create('/', 'GET', ['offset' => $offset, 'limit' => $limit] + array_filter($extra)));

        return ['items' => $p['items'], 'has_more' => $p['has_more'], 'total' => $this->totalOf($list, $u, $extra, $p, $offset)];
    }

    /** Task and installment lists only know "one more page?"; the total is the page's own count when it all fits, and otherwise counted from the task counts. */
    private function totalOf(MeList $list, User $u, array $extra, array $p, int $offset): ?int
    {
        if ($list instanceof TasksForMe) {
            $c = $p['counts'] ?? [];
            $scope = $extra['scope'] ?? null;

            return $scope === null ? (int) (($c['overdue'] ?? 0) + ($c['today'] ?? 0)) : (int) ($c[$scope] ?? 0);
        }

        return $p['has_more'] ? null : $offset + count($p['items']);   // installments: exact once the last page is reached
    }

    private function leads(User $u, string $filter, int $offset, int $limit): array
    {
        $today = now()->toDateString();
        $dto = LeadFilterDTO::fromRequest(['assigned_to' => $u->id] + match ($filter) {
            'new'         => ['stage' => 'new'],
            'contacted'   => ['stage' => 'contacted'],
            'follow_ups'  => ['followup' => 'today_pending'],
            'missed'      => ['followup' => 'missed_pending'],
            'called'      => ['contact_from' => $today, 'contact_to' => $today],
            'won'         => ['stage' => 'enrolled'],
            'lost'        => ['stage' => 'lost'],
            'transferred' => ['transferred' => 1],
            'starred'     => ['starred' => 1],
            default       => [],
        });

        return $this->safe(function () use ($u, $dto, $offset, $limit, $filter) {
            $q = app(LeadRepository::class)->mine((int) $u->company_id, (int) $u->id, $dto);
            if ($filter === 'assigned_today') {
                $q->whereDate('leads.assigned_at', now()->toDateString());
            }
            $rows = (clone $q)->with('contact:id,name,phone,email')->latest('leads.updated_at')->orderByDesc('leads.id')->offset($offset)->limit($limit + 1)->get();

            return [
                'items' => $rows->take($limit)->map(fn ($l) => [
                    'id' => $l->id, 'lead_id' => $l->id, 'name' => $l->contact?->name ?: $l->contact?->phone, 'phone' => $l->contact?->phone, 'title' => $l->contact?->name ?: $l->contact?->phone,
                    'subtitle' => str_replace('_', ' ', (string) $l->stage), 'at' => $l->updated_at?->toDateTimeString(), 'badge' => null, 'overdue' => false,
                    'stage' => $l->stage, 'priority' => $l->priority, 'source' => $l->source, 'origin' => $l->origin_label, 'email' => $l->contact?->email,
                ])->values()->all(),
                'has_more' => $rows->count() > $limit,
                'total' => (clone $q)->count(),
            ];
        }, ['items' => [], 'has_more' => false, 'total' => 0]);
    }

    protected function rows(User $u, Request $r, int $offset, int $limit): array
    {
        return [];   // page() is overridden: this list has several kinds of rows
    }
}
