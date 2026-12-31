<?php

namespace App\Services\Mobile;

use App\Models\User;
use App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface;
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
    public function __construct(private readonly LeadRepositoryInterface $leadRepository) {}

    /** @return array{cards: list<array<string,mixed>>} */
    public function forUser(User $u): array
    {
        $cid = (int) $u->company_id;
        $uid = (int) $u->id;
        $today = Carbon::today();
        $from2d = $today->copy()->subDays(2)->toDateTimeString();   // missed follow-ups: due in the 2 days before today vs older
        $monthStart = now()->startOfMonth()->toDateTimeString();

        $an = $this->safe(fn () => $this->leadRepository->analytics($cid, $uid, $u->hasPermission('leads.view_all'), $uid), []);
        $byStage = collect($an['by_stage'] ?? []);
        $total = (int) ($an['total'] ?? 0);

        $leads = fn () => DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->where('assigned_to', $uid);
        $calls = fn () => DB::table('lead_activities as a')->join('leads as l', 'l.id', '=', 'a.lead_id')->whereNull('l.deleted_at')
            ->where('a.company_id', $cid)->where('a.kind', 'call')->where('a.user_id', $uid);
        $missedFollowups = fn () => LeadFollowUpService::scopeTasks(DB::table('crm_tasks as t')->where('t.company_id', $cid), 'missed_pending', $uid);
        // a lead handed from one person to another (a single transfer or a bulk reassign), counted once per lead; $col = 'from' | 'to'
        $moves = fn (string $col, ?string $since = null) => DB::table('lead_events as e')->join('leads as l', 'l.id', '=', 'e.lead_id')->whereNull('l.deleted_at')
            ->where('e.company_id', $cid)->whereIn('e.event', ['assigned', 'reassigned_bulk'])
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.from')) REGEXP '^[0-9]+\$'")
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload, '$.{$col}')) AS UNSIGNED) = ?", [$uid])
            ->when($since, fn ($q) => $q->where('e.created_at', '>=', $since))
            ->distinct()->count('e.lead_id');

        $won = (int) $byStage->get('enrolled', 0);
        $lost = (int) $byStage->get('lost', 0);
        $stage = fn (string $k) => (int) $byStage->get($k, 0);

        $newToday = (int) ($an['new_today']['total'] ?? 0);
        $untouched = $this->safe(fn () => $leads()->where('stage', 'new')->whereNotExists(fn ($e) => $e->selectRaw('1')->from('lead_activities as la')->whereColumn('la.lead_id', 'leads.id'))->count(), 0);
        $dueToday = (int) ($an['followups_today']['pending'] ?? 0);
        $missed = (int) ($an['followups_missed']['pending'] ?? 0);
        $missedRecent = $this->safe(fn () => $missedFollowups()->where('t.due_at', '>=', $from2d)->distinct()->count('t.lead_id'), 0);
        $missedOld = $this->safe(fn () => $missedFollowups()->where('t.due_at', '<', $from2d)->distinct()->count('t.lead_id'), 0);
        $missedCallsToday = $this->safe(fn () => $calls()->where('a.direction', 'missed')->where('a.happened_at', '>=', $today->toDateTimeString())->count(), 0);
        $missedCallsAll = $this->safe(fn () => $calls()->where('a.direction', 'missed')->count(), 0);
        $calledToday = $this->safe(fn () => $calls()->where('a.direction', '!=', 'missed')->where('a.happened_at', '>=', $today->toDateTimeString())->count(), 0);
        $calledOpen = $this->safe(fn () => $calls()->where('a.direction', '!=', 'missed')->whereIn('a.lead_id', $leads()->whereNotIn('stage', ['enrolled', 'lost'])->select('id'))->distinct()->count('a.lead_id'), 0);
        $closedToday = $this->safe(fn () => $leads()->where('stage', 'enrolled')->where('enrolled_at', '>=', $today->toDateTimeString())->count(), 0);
        $lostToday = $this->safe(fn () => $leads()->where('stage', 'lost')->where('lost_at', '>=', $today->toDateTimeString())->count(), 0);
        $toMe = $this->safe(fn () => $moves('to', $monthStart), 0);
        $fromMe = $this->safe(fn () => $moves('from', $monthStart), 0);
        $toMeAll = $this->safe(fn () => $moves('to'), 0);
        $fromMeAll = $this->safe(fn () => $moves('from'), 0);

        return ['cards' => [
            $this->card('my_leads', 'My leads', 'lavender', ['active', max(0, $total - $won - $lost)], ['total', $total],
                "active / total\nNew {$stage('new')} · Contacted {$stage('contacted')}\nFollow-up {$stage('follow_up')}", '/leads'),
            $this->card('new_leads', 'New leads', 'peach', ['today', $newToday], ['pending (not touched)', $untouched],
                'today / pending (not touched)', '/leads', ['stage' => 'new']),
            $this->card('followups', 'Follow-ups', 'blue', ['today', $dueToday], ['missed', $missed],
                'today / missed', '/leads', ['card' => 'fu_today_pending']),
            $this->card('missed_followups', 'Missed follow-ups', 'red', ['last 2 days', $missedRecent], ['older', $missedOld],
                'missed follow-ups: last 2 days / older', '/leads', ['card' => 'fu_missed_pending']),
            $this->card('missed_calls', 'Missed', 'sand', ['today', $missedCallsToday], ['overall', $missedCallsAll],
                'missed calls: today / overall', '/call-logs', ['today' => 1]),
            $this->card('called', 'Contacted', 'blue', ['calls today', $calledToday], ['open leads called', $calledOpen],
                'calls today / open leads called', '/call-logs', ['today' => 1]),   // Called = the call log (incoming · outgoing · missed · received), today's calls
            $this->card('closed', 'Converted', 'green', ['won today', $closedToday], ['overall', $won],
                'won today / overall', '/leads', ['stage' => 'enrolled']),
            $this->card('lost', 'Lost', 'sand', ['lost today', $lostToday], ['overall', $lost],
                'lost today / overall', '/leads', ['stage' => 'lost']),
            $this->card('transferred', 'Transferred', 'lavender', ['to me', $toMe], ['from me', $fromMe],
                "to me / from me · this month\nOverall {$toMeAll}/{$fromMeAll}", '/leads', ['card' => 'transferred'], true),
        ]];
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
