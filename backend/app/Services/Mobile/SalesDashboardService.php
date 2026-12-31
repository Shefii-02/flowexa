<?php

namespace App\Services\Mobile;

use App\Models\User;
use App\Modules\Lead\Services\LeadFollowUpService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind the mobile Sales Home cards. Everything is the signed-in person's OWN assigned leads (assigned_to = them),
 * and the lead totals come from the same analytics() the Leads page uses, so a card here equals the matching card there.
 * Each figure is fetched on its own: one that fails (missing table, odd data) shows 0 instead of breaking the screen.
 */
class SalesDashboardService
{
    /** Card key => [title, tint, list slug, caption, wide]. The figures come from the SAME query as the card's Today | All list (CardLists::totals). */
    private const CARDS = [
        'my_leads'         => ['My leads', 'lavender', 'my-leads', 'assigned today / all my leads'],
        'new_leads'        => ['New leads', 'peach', 'new-leads', 'new today / all new'],
        'followups'        => ['Follow-ups', 'blue', 'follow-ups', 'due today / all open follow-ups'],
        'missed_followups' => ['Missed follow-ups', 'red', 'missed-follow-ups', 'missed today / all missed'],
        'missed_calls'     => ['Missed', 'sand', 'missed', 'missed calls: today / all'],
        'called'           => ['Contacted', 'blue', 'contacted', 'contacted today / all'],
        'closed'           => ['Converted', 'green', 'converted', 'won today / all'],
        'lost'             => ['Lost', 'sand', 'lost', 'lost today / all'],
        'transferred'      => ['Transferred', 'lavender', 'transferred', 'moved today / all (to me and from me)'],
        'transferred_to_me'   => ['Transferred to me', 'lavender', 'transferred-to-me', 'handed to me today / all'],
        'transferred_from_me' => ['Transferred from me', 'peach', 'transferred-from-me', 'handed away today / all'],
        'switched'         => ['Switch leads', 'sand', 'switched', 'switch requests today / all'],
    ];

    /** @return array{cards: list<array<string,mixed>>} */
    public function forUser(User $u): array
    {
        $lists = app(\App\Services\Mobile\SalesMe\CardLists::class);
        $cards = [];
        foreach (self::CARDS as $key => [$title, $tint, $slug, $caption]) {
            $t = $this->safe(fn () => $lists->totals($u, $slug), ['today' => 0, 'all' => 0]);
            $cards[] = $this->card($key, $title, $tint, ['today', $t['today']], ['all', $t['all']], $caption, '/leads', [], $key === 'transferred');
        }

        return ['cards' => $cards];
    }

    /**
     * The numbers on the Home quick-action buttons. my_day = what is on my plate (open follow-ups + tasks that are overdue or due today, closed leads left out);
     * tasks_open = my not-yet-done tasks (not follow-ups); followups_today = follow-ups due today; missed_calls = today's missed calls; inbox_unread = chats with unread.
     *
     * @return array<string,int>
     */
    public function quickCounts(User $u, \App\Services\Mobile\SalesMe\InboxList $inbox): array
    {
        $cid = (int) $u->company_id;
        $uid = (int) $u->id;
        $start = Carbon::today();
        $closed = $this->safe(fn () => LeadFollowUpService::closedStages($cid), ['enrolled', 'lost']);
        $tasks = fn () => \App\Models\CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('status', 'open')
            ->where(fn ($q) => $q->whereNull('lead_id')->orWhereNotExists(fn ($c) => $c->selectRaw('1')->from('leads as cl')->whereColumn('cl.id', 'crm_tasks.lead_id')->whereIn('cl.stage', $closed)));
        $today = $this->safe(fn () => (int) $tasks()->where('due_at', '>=', $start)->where('due_at', '<=', now()->endOfDay())->count(), 0);
        $overdue = $this->safe(fn () => (int) $tasks()->where('due_at', '<', $start)->count(), 0);
        // due earlier today and still open: the "missed today" part of the day
        $missedToday = $this->safe(fn () => (int) $tasks()->where('due_at', '>=', $start)->where('due_at', '<', now())->count(), 0);

        return [
            'my_day' => $today + $overdue, 'my_day_today' => $today, 'my_day_overdue' => $overdue, 'my_day_missed_today' => $missedToday,
            'followups_today' => $this->safe(fn () => (int) $tasks()->where('type', 'followup')->where('due_at', '>=', $start)->where('due_at', '<=', now()->endOfDay())->count(), 0),
            'tasks_open' => $this->safe(fn () => (int) $tasks()->where('type', '!=', 'followup')->count(), 0),
            'inbox_unread' => $this->safe(fn () => $inbox->unreadTotal($u), 0),
            'missed_calls' => $this->safe(fn () => (int) DB::table('lead_activities as a')->join('leads as l', 'l.id', '=', 'a.lead_id')->whereNull('l.deleted_at')
                ->where('a.company_id', $cid)->where('a.kind', 'call')->where('a.user_id', $uid)->where('a.direction', 'missed')->where('a.happened_at', '>=', $start->toDateTimeString())->count(), 0),
        ];
    }

    /** @param array{0:string,1:int} $primary @param array{0:string,1:int} $secondary */
    private function card(string $key, string $title, string $tint, array $primary, array $secondary, string $caption, string $route, array $query = [], bool $wide = false): array
    {
        return [
            'key' => $key, 'title' => $title, 'tint' => $tint, 'wide' => $wide, 'caption' => $caption, 'route' => $route, 'query' => $query,
            'primary' => ['label' => $primary[0], 'value' => (int) $primary[1]],
            'secondary' => ['label' => $secondary[0], 'value' => (int) $secondary[1]],
        ];
    }

    private function safe(callable $f, mixed $fallback): mixed
    {
        try { return $f(); } catch (\Throwable $e) { report($e); return $fallback; }
    }
}
