<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Lead\Services\LeadFollowUpService;
use App\Modules\Lead\Services\LeadStageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /leads/staff-overview/{staff}/work?from=&to= — one employee's day-to-day lead work for the "View" on Leads by staff.
 * The cards are always TODAY; the four lists are over the whole history unless a from / to date range is given.
 * Follow-ups and missed ones belong to the person they are assigned to; contacts are the calls / messages that person logged.
 */
class StaffWorkController extends Controller
{
    /**
     * GET /leads/staff-overview/summary?from=&to= — the Leads by staff cards for a date range (default today): the whole team's numbers, and the same
     * numbers per staff member (keyed by user id) for the extra columns. Follow-ups / missed belong to the person they are assigned to.
     */
    public function summary(Request $request): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $from = $request->filled('from') ? Carbon::parse((string) $request->query('from'))->startOfDay() : now()->startOfDay();
        $to = $request->filled('to') ? Carbon::parse((string) $request->query('to'))->endOfDay() : now()->endOfDay();
        if ($to->lt($from)) { [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()]; }
        if ($from->diffInDays($to) > 366) { $from = $to->copy()->subDays(366)->startOfDay(); }

        $won = LeadStageService::keysOfType($cid, 'won'); $lost = LeadStageService::keysOfType($cid, 'lost');
        $leads = fn () => DB::table('leads as l')->where('l.company_id', $cid)->whereNull('l.deleted_at');
        $acts = fn () => DB::table('lead_activities as a')->join('leads as l', 'l.id', '=', 'a.lead_id')->where('a.company_id', $cid)->whereNull('l.deleted_at')->whereBetween('a.happened_at', [$from, $to]);
        // follow-ups whose due date is in the range (cancelled ones never count)
        $due = fn () => DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at')
            ->where('t.type', 'followup')->whereIn('t.status', ['open', 'done'])->whereBetween('t.due_at', [$from, $to]);
        // Missed is "as it stands now", NOT limited to the dates: a follow-up only counts as missed once its date AND time have passed (and the lead was not called in the grace days), so a
        // due-date range could miss ones that are overdue now — Missed read 0 for everyone while View showed the real number.
        // Same definition as the View page and the Leads page card.
        $missed = fn (string $b) => LeadFollowUpService::scopeTasks(DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at'), $b);
        $enr = fn () => \App\Modules\Lead\Services\LeadRules::onlyCountedAdmissions($leads(), $cid, 'l')->whereIn('l.stage', $won)->whereBetween('l.enrolled_at', [$from, $to]);

        $newN = $leads()->whereBetween('l.created_at', [$from, $to])->count();
        $enrN = $enr()->count();
        $team = [
            'new_leads'   => $newN,
            'unassigned_new' => $leads()->whereBetween('l.created_at', [$from, $to])->whereNull('l.assigned_to')->count(),
            'assigned'    => $leads()->whereBetween('l.assigned_at', [$from, $to])->count(),
            'contacted'   => (clone $acts())->distinct()->count('a.lead_id'),
            'calls'       => (clone $acts())->where('a.kind', 'call')->count(),
            'followups'   => ['total' => (clone $due())->distinct()->count('t.lead_id'), 'pending' => (clone $due())->where('t.status', 'open')->distinct()->count('t.lead_id'), 'completed' => (clone $due())->where('t.status', 'done')->distinct()->count('t.lead_id')],
            'missed'      => ['pending' => $missed('missed_pending')->distinct()->count('t.lead_id'), 'completed' => $missed('missed_done')->distinct()->count('t.lead_id')],
            'enrolled'    => $enrN,
            'lost'        => $leads()->whereIn('l.stage', $lost)->whereBetween('l.lost_at', [$from, $to])->count(),
            'conversion'  => $newN > 0 ? round($enrN / $newN * 100, 1) : 0,
            'sale_value'  => round((float) $enr()->sum('l.sale_value'), 2),
        ];

        $pick = fn ($q, string $col, string $agg = 'COUNT(*)') => $q->selectRaw("$col as uid, $agg n")->groupBy($col)->pluck('n', 'uid');
        $assigned = $pick($leads()->whereBetween('l.assigned_at', [$from, $to])->whereNotNull('l.assigned_to'), 'l.assigned_to');
        $contacted = $pick($acts(), 'a.user_id', 'COUNT(DISTINCT a.lead_id)');
        $calls = $pick($acts()->where('a.kind', 'call'), 'a.user_id');
        $fuPending = $pick($due()->where('t.status', 'open')->whereNotNull('t.assigned_to'), 't.assigned_to', 'COUNT(DISTINCT t.lead_id)');
        $missedPending = $pick($missed('missed_pending')->whereNotNull('t.assigned_to'), 't.assigned_to', 'COUNT(DISTINCT t.lead_id)');
        $enrolled = $pick($enr()->whereNotNull('l.assigned_to'), 'l.assigned_to');
        $perStaff = [];
        foreach ([$assigned, $contacted, $calls, $fuPending, $missedPending, $enrolled] as $m) { foreach ($m->keys() as $id) { $perStaff[(int) $id] ??= null; } }
        foreach (array_keys($perStaff) as $id) {
            $perStaff[$id] = ['assigned' => (int) ($assigned[$id] ?? 0), 'contacted' => (int) ($contacted[$id] ?? 0), 'calls' => (int) ($calls[$id] ?? 0),
                'followups_pending' => (int) ($fuPending[$id] ?? 0), 'missed_pending' => (int) ($missedPending[$id] ?? 0), 'enrolled' => (int) ($enrolled[$id] ?? 0)];
        }

        return response()->json(['range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'team' => $team, 'by_staff' => (object) $perStaff]);
    }

    public function show(Request $request, int $staff): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $user = DB::table('users')->where('company_id', $cid)->where('id', $staff)->first(['id', 'name', 'email', 'department']);
        abort_unless($user, 404);

        $from = $request->filled('from') ? Carbon::parse((string) $request->query('from'))->startOfDay() : null;
        $to = $request->filled('to') ? Carbon::parse((string) $request->query('to'))->endOfDay() : null;
        $range = fn ($q, string $col) => $q->when($from, fn ($x) => $x->where($col, '>=', $from))->when($to, fn ($x) => $x->where($col, '<=', $to));
        $t0 = now()->startOfDay(); $t1 = now()->endOfDay();

        $acts = fn () => DB::table('lead_activities as a')->join('leads as l', 'l.id', '=', 'a.lead_id')->where('a.company_id', $cid)->whereNull('l.deleted_at')->where('a.user_id', $staff);
        $tasks = fn (string $bucket) => LeadFollowUpService::scopeTasks(DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at'), $bucket, $staff);
        $closed = array_merge(LeadStageService::keysOfType($cid, 'won'), LeadStageService::keysOfType($cid, 'lost'));
        $mine = fn () => DB::table('leads as l')->where('l.company_id', $cid)->whereNull('l.deleted_at')->where('l.assigned_to', $staff);

        $cards = [
            'contacts_today'   => (clone $acts())->whereBetween('a.happened_at', [$t0, $t1])->distinct()->count('a.lead_id'),
            'calls_today'      => (clone $acts())->whereBetween('a.happened_at', [$t0, $t1])->where('a.kind', 'call')->count(),
            'assigned_today'   => (clone $mine())->whereBetween('l.assigned_at', [$t0, $t1])->count(),
            // new contacts = leads this person owns that are still New (not worked yet); 'today' = the ones that reached them today
            'new_contacts'     => ['total' => (clone $mine())->where('l.stage', 'new')->count(), 'today' => (clone $mine())->where('l.stage', 'new')->whereBetween('l.assigned_at', [$t0, $t1])->count()],
            // every follow-up assigned to this person, whatever its date (cancelled ones never count) — the same rows the Follow-ups tab lists
            'followups_total'  => (function () use ($cid, $staff) {
                $all = fn () => DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at')
                    ->where('t.type', 'followup')->where('t.assigned_to', $staff);
                return ['total' => (clone $all())->whereIn('t.status', ['open', 'done'])->distinct()->count('t.lead_id'),
                        'pending' => (clone $all())->where('t.status', 'open')->distinct()->count('t.lead_id'),
                        'completed' => (clone $all())->where('t.status', 'done')->distinct()->count('t.lead_id')];
            })(),
            'followups_today'  => ['total' => $tasks('today_all')->distinct()->count('t.lead_id'), 'pending' => $tasks('today_pending')->distinct()->count('t.lead_id'), 'completed' => $tasks('today_done')->distinct()->count('t.lead_id')],
            'missed'           => ['pending' => $tasks('missed_pending')->distinct()->count('t.lead_id'), 'completed' => $tasks('missed_done')->distinct()->count('t.lead_id')],
            'completed_leads'  => (clone $mine())->whereIn('l.stage', $closed)->count(),
        ];

        $named = fn ($q) => $q->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id');

        // contacts the person made (latest first)
        $contacts = $range($named($acts()), 'a.happened_at')->orderByDesc('a.happened_at')->limit(200)
            ->get(['a.id', 'a.lead_id', 'a.kind', 'a.outcome', 'a.notes', 'a.happened_at', 'l.stage', 'c.name', 'c.phone'])
            ->map(fn ($r) => ['id' => $r->id, 'lead_id' => $r->lead_id, 'name' => $r->name, 'phone' => $r->phone, 'stage' => $r->stage, 'kind' => $r->kind, 'outcome' => $r->outcome, 'note' => $r->notes, 'at' => Carbon::parse($r->happened_at)->toIso8601String()]);

        $taskRow = fn ($r) => ['id' => $r->id, 'lead_id' => $r->lead_id, 'name' => $r->name, 'phone' => $r->phone, 'stage' => $r->stage, 'status' => $r->status, 'priority' => $r->priority, 'note' => $r->description, 'due_at' => $r->due_at ? Carbon::parse($r->due_at)->toIso8601String() : null];
        $taskCols = ['t.id', 't.lead_id', 't.status', 't.priority', 't.description', 't.due_at', 'l.stage', 'c.name', 'c.phone'];
        $followups = $range($named(DB::table('crm_tasks as t')->join('leads as l', 'l.id', '=', 't.lead_id')->where('t.company_id', $cid)->whereNull('l.deleted_at')
            ->where('t.type', 'followup')->where('t.assigned_to', $staff)->whereIn('t.status', ['open', 'done'])), 't.due_at')
            ->orderByDesc('t.due_at')->limit(200)->get($taskCols)->map($taskRow);
        $missed = $range($named($tasks('missed_all')), 't.due_at')->orderByDesc('t.due_at')->limit(200)->get($taskCols)->map($taskRow);

        // new contacts: leads this person owns that are still New, newest assignment first; the dates narrow it by when they were assigned
        $newContacts = $range($named($mine())->where('l.stage', 'new'), 'l.assigned_at')->orderByDesc('l.assigned_at')->limit(200)
            ->get(['l.id', 'l.stage', 'l.source', 'l.category', 'l.priority', 'l.assigned_at', 'l.created_at', 'c.name', 'c.phone'])
            ->map(fn ($r) => ['lead_id' => $r->id, 'name' => $r->name, 'phone' => $r->phone, 'stage' => $r->stage, 'source' => $r->source, 'category' => $r->category, 'priority' => $r->priority,
                'assigned_at' => $r->assigned_at ? Carbon::parse($r->assigned_at)->toIso8601String() : null, 'created_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null]);

        // leads this person owns that are closed (enrolled / lost), by the date they closed
        $completed = $named($mine())->whereIn('l.stage', $closed)
            ->when($from, fn ($x) => $x->whereRaw('COALESCE(l.enrolled_at, l.lost_at) >= ?', [$from]))->when($to, fn ($x) => $x->whereRaw('COALESCE(l.enrolled_at, l.lost_at) <= ?', [$to]))
            ->orderByRaw('COALESCE(l.enrolled_at, l.lost_at) DESC')->limit(200)
            ->get(['l.id', 'l.stage', 'l.enrolled_at', 'l.lost_at', 'l.sale_value', 'l.close_reason', 'c.name', 'c.phone'])
            ->map(fn ($r) => ['lead_id' => $r->id, 'name' => $r->name, 'phone' => $r->phone, 'stage' => $r->stage, 'closed_at' => ($r->enrolled_at ?? $r->lost_at) ? Carbon::parse($r->enrolled_at ?? $r->lost_at)->toIso8601String() : null,
                'sale_value' => $r->sale_value !== null ? (float) $r->sale_value : null, 'reason' => $r->close_reason]);

        return response()->json([
            'staff' => $user, 'range' => ['from' => $from?->toDateString(), 'to' => $to?->toDateString()], 'cards' => $cards,
            'contacts' => $contacts, 'new_contacts' => $newContacts, 'followups' => $followups, 'missed' => $missed, 'completed' => $completed,
        ]);
    }
}
