<?php

namespace App\Modules\Hr\Support;

use App\Models\CrmTask;
use App\Models\DailyReport;
use App\Models\Lead;
use App\Models\ListingSale;
use App\Models\User;
use App\Modules\Hr\Models\HrAttendance;
use App\Services\StaffPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** End-of-day report: the day's numbers for one person, saving the report, and telling the people they report to. */
class DailyReportService
{
    public function __construct(private readonly AttendanceService $att) {}

    /** @return array<string,int|float> */
    public function stats(int $cid, int $uid, Carbon $day): array
    {
        $acts = fn () => DB::table('lead_activities')->where('company_id', $cid)->where('user_id', $uid)->whereDate('happened_at', $day);
        $mine = fn () => Lead::where('company_id', $cid)->where('assigned_to', $uid);
        $row = HrAttendance::where('company_id', $cid)->where('user_id', $uid)->whereDate('work_date', $day)->first();
        return [
            'calls' => (int) $acts()->where('kind', 'call')->count(),
            'connected' => (int) $acts()->where('kind', 'call')->where('outcome', 'connected')->count(),
            'other_contacts' => (int) $acts()->whereNotIn('kind', ['call', 'note'])->count(),
            'leads_touched' => (int) $acts()->distinct()->count('lead_id'),
            'followups_done' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', 'followup')->where('status', 'done')->whereDate('completed_at', $day)->count(),
            'followups_pending' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', 'followup')->where('status', 'open')->where('due_at', '<=', $day->copy()->endOfDay())->count(),
            'tasks_done' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', '!=', 'followup')->where('status', 'done')->whereDate('completed_at', $day)->count(),
            'routine_due' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->whereNotNull('template_id')->whereDate('generated_for', $day)->count(),
            'routine_done' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->whereNotNull('template_id')->whereDate('generated_for', $day)->where('status', 'done')->count(),
            'new_leads' => (int) $mine()->whereDate('assigned_at', $day)->count(),
            'conversions' => (int) Lead::countedAdmissions($cid)->where('assigned_to', $uid)->whereDate('enrolled_at', $day)->count(),
            'lost' => (int) $mine()->whereDate('lost_at', $day)->count(),
            'sales_amount' => round((float) ListingSale::counted($cid)->where('staff_id', $uid)->whereDate('sold_at', $day)->sum('amount'), 2),
            'worked_minutes' => $row ? $this->att->workedMinutesFor($row) : 0,
        ];
    }

    /** Saves and "sends" the report (stats frozen as of now) and pushes it to the people this person reports to. */
    public function submit(User $u, Carbon $day, ?string $note, bool $auto = false): DailyReport
    {
        $r = DailyReport::updateOrCreate(['user_id' => $u->id, 'report_date' => $day->toDateString()],
            ['company_id' => $u->company_id, 'stats' => $this->stats((int) $u->company_id, (int) $u->id, $day), 'note' => $note !== null ? trim($note) : null, 'auto' => $auto, 'sent_at' => now()]);
        $s = $r->stats;
        foreach ($this->managers($u) as $mid) {
            StaffPush::toStaff($mid, 'task_reminders', 'day_report', "📝 {$u->name}'s day report" . ($auto ? ' (auto)' : ''),
                "{$s['calls']} calls · {$s['followups_done']} follow-ups done · {$s['conversions']} converted" . ($s['sales_amount'] > 0 ? ' · ₹' . number_format($s['sales_amount']) : ''), ['action' => 'open_day_reports']);
        }
        return $r;
    }

    /** Who reads it: people who list this person under "Accessible users"; with nobody, the company owners. @return int[] */
    public function managers(User $u): array
    {
        $ids = User::where('company_id', $u->company_id)->where('is_active', true)->where('id', '!=', $u->id)->get(['id', 'accessible_user_ids'])
            ->filter(fn ($m) => in_array((int) $u->id, array_map('intval', (array) $m->accessible_user_ids), true))->pluck('id')->map(fn ($i) => (int) $i)->all();
        if ($ids) { return $ids; }
        return User::where('company_id', $u->company_id)->where('is_active', true)->where('id', '!=', $u->id)->whereHas('role', fn ($r) => $r->where('name', 'owner'))->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /** The people this viewer may look at: owners / admins / HR managers / "view all leads" → everyone active; a team leader → themself and the people they are over. */
    public function staffFor(User $v)
    {
        $all = $v->isOwner() || $v->isSuperAdmin() || $v->hasAnyPermission(['hr.manage', 'leads.view_all']);
        return User::where('company_id', $v->company_id)->where('is_active', true)->when(!$all, fn ($q) => $q->whereIn('id', $v->leadOwnerIds()))->orderBy('name')->get(['id', 'name', 'designation']);
    }

    /** One person's lead picture for a day: where their leads stand now, what moved today, and what is overdue. */
    public function leadStatus(int $cid, int $uid, Carbon $day): array
    {
        $mine = fn () => Lead::where('company_id', $cid)->where('assigned_to', $uid);
        return [
            'open' => (int) $mine()->whereNotIn('stage', ['enrolled', 'lost'])->count(),
            'by_stage' => $mine()->selectRaw('stage, COUNT(*) c')->groupBy('stage')->pluck('c', 'stage')->map(fn ($c) => (int) $c)->all(),
            'untouched' => (int) $mine()->where('stage', 'new')->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id'))->count(),
            'moved_today' => (int) DB::table('lead_events')->where('company_id', $cid)->where('user_id', $uid)->where('event', 'stage_changed')->whereDate('created_at', $day)->count(),
            'overdue_followups' => (int) CrmTask::where('company_id', $cid)->where('assigned_to', $uid)->where('type', 'followup')->where('status', 'open')->where('due_at', '<', $day->copy()->startOfDay())->count(),
        ];
    }

    /** Team Day Overview: a row per person (numbers, lead status, attendance) and totals; with $detailFor, that person's calls, stage moves and sales of the day. */
    public function overview(User $v, Carbon $day, ?int $detailFor = null): array
    {
        $cid = (int) $v->company_id;
        $people = $this->staffFor($v);
        if ($detailFor) { $people = $people->where('id', $detailFor)->values(); }
        $att = HrAttendance::where('company_id', $cid)->whereDate('work_date', $day)->whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id');
        $sent = DailyReport::where('company_id', $cid)->whereDate('report_date', $day)->whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id');
        $rows = $people->map(function ($p) use ($cid, $day, $att, $sent) {
            $a = $att[$p->id] ?? null;
            return ['id' => $p->id, 'name' => $p->name, 'designation' => $p->designation,
                'attendance' => ['clock_in_at' => $a?->clock_in_at?->toIso8601String(), 'clock_out_at' => $a?->clock_out_at?->toIso8601String(), 'status' => $a?->status, 'late_minutes' => (int) ($a->late_minutes ?? 0), 'worked_minutes' => $a ? $this->att->workedMinutesFor($a) : 0],
                'stats' => $this->stats($cid, (int) $p->id, $day), 'leads' => $this->leadStatus($cid, (int) $p->id, $day), 'report_sent' => (bool) ($sent[$p->id] ?? null)];
        })->values();
        $sum = fn (string $k) => (float) $rows->sum(fn ($r) => $r['stats'][$k] ?? 0);
        $out = ['date' => $day->toDateString(), 'rows' => $rows,
            'totals' => ['staff' => $rows->count(), 'present' => $rows->filter(fn ($r) => $r['attendance']['clock_in_at'])->count(), 'calls' => (int) $sum('calls'), 'connected' => (int) $sum('connected'), 'followups_done' => (int) $sum('followups_done'),
                'followups_pending' => (int) $sum('followups_pending'), 'new_leads' => (int) $sum('new_leads'), 'conversions' => (int) $sum('conversions'), 'lost' => (int) $sum('lost'), 'sales_amount' => round($sum('sales_amount'), 2),
                'untouched' => (int) $rows->sum(fn ($r) => $r['leads']['untouched']), 'overdue_followups' => (int) $rows->sum(fn ($r) => $r['leads']['overdue_followups']), 'reports_sent' => $rows->where('report_sent', true)->count()],
            'stages' => \App\Modules\Lead\Services\LeadStageService::all($cid)->map(fn ($st) => ['key' => $st->key, 'label' => $st->label, 'color' => $st->color])->values(),
            'staff' => $this->staffFor($v)->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()];
        if ($detailFor && $people->count()) {
            $out['detail'] = [
                'calls' => DB::table('lead_activities as a')->join('leads as l', 'l.id', '=', 'a.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->where('a.company_id', $cid)->where('a.user_id', $detailFor)->whereDate('a.happened_at', $day)
                    ->orderByDesc('a.happened_at')->limit(150)->get(['a.lead_id', 'a.kind', 'a.direction', 'a.outcome', 'a.duration_seconds', 'a.notes', 'a.happened_at', 'c.name', 'c.phone']),
                'moves' => DB::table('lead_events as e')->join('leads as l', 'l.id', '=', 'e.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->where('e.company_id', $cid)->where('e.user_id', $detailFor)->where('e.event', 'stage_changed')->whereDate('e.created_at', $day)
                    ->orderByDesc('e.created_at')->limit(100)->get(['e.lead_id', 'e.payload', 'e.created_at', 'c.name'])->map(fn ($m) => ['lead_id' => $m->lead_id, 'name' => $m->name, 'at' => $m->created_at, 'from' => json_decode($m->payload, true)['from'] ?? null, 'to' => json_decode($m->payload, true)['to'] ?? null]),
                'sales' => ListingSale::counted($cid)->where('staff_id', $detailFor)->whereDate('sold_at', $day)->orderByDesc('sold_at')->limit(100)->get(['id', 'amount', 'sold_at'])];
        }
        return $out;
    }

    /** The evening digest for one manager: the day's lead status across the people they oversee, as a short push body. Null when there is nothing to say. */
    public function digestFor(User $m, Carbon $day): ?array
    {
        $o = $this->overview($m, $day);
        $o['rows'] = $o['rows']->filter(fn ($r) => $r['id'] !== $m->id)->values();
        if ($o['rows']->isEmpty()) { return null; }
        $t = $o['totals'];
        $top = $o['rows']->sortByDesc(fn ($r) => $r['stats']['conversions'] * 100000 + $r['stats']['sales_amount'] + $r['stats']['calls'])->first();
        $absent = $o['rows']->filter(fn ($r) => !$r['attendance']['clock_in_at'])->count();
        $body = "{$t['calls']} calls · {$t['new_leads']} new · {$t['conversions']} converted · {$t['lost']} lost" . ($t['sales_amount'] > 0 ? ' · ₹' . number_format($t['sales_amount']) : '')
            . " · {$t['followups_pending']} follow-ups pending · {$t['untouched']} untouched" . ($absent ? " · {$absent} absent" : '')
            . ($top && ($top['stats']['calls'] + $top['stats']['conversions']) > 0 ? " · top: {$top['name']}" : '');
        return ['title' => '📊 Day sales summary — ' . $day->format('d M'), 'body' => $body];
    }
}
