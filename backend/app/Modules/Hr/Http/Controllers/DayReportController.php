<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\DailyReport;
use App\Models\User;
use App\Modules\Hr\Support\DailyReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class DayReportController extends Controller
{
    public function __construct(private readonly DailyReportService $svc) {}

    private function day(Request $r): Carbon { return $r->filled('date') ? Carbon::parse($r->query('date'))->startOfDay() : today(); }

    // GET /hr/day-report?date= — my numbers for the day, and the report if I already sent it
    public function mine(Request $r): JsonResponse
    {
        $u = auth()->user(); $day = $this->day($r);
        $rep = DailyReport::where('user_id', $u->id)->whereDate('report_date', $day)->first();
        return response()->json(['date' => $day->toDateString(), 'stats' => $rep?->stats ?? $this->svc->stats((int) $u->company_id, (int) $u->id, $day), 'note' => $rep?->note,
            'sent_at' => $rep?->sent_at?->toIso8601String(), 'auto' => (bool) $rep?->auto, 'goes_to' => User::whereIn('id', $this->svc->managers($u))->pluck('name')]);
    }

    // POST /hr/day-report { note?, date? } — send (or re-send) my report
    public function submit(Request $r): JsonResponse
    {
        $d = $r->validate(['note' => 'nullable|string|max:2000', 'date' => 'nullable|date|before_or_equal:today']);
        $day = isset($d['date']) ? Carbon::parse($d['date'])->startOfDay() : today();
        $rep = $this->svc->submit(auth()->user(), $day, $d['note'] ?? null);
        return response()->json(['message' => 'Report sent.', 'sent_at' => $rep->sent_at?->toIso8601String()]);
    }

    // GET /hr/day-reports?date= — managers: everyone's report for the day (and who has not sent one)
    public function team(Request $r): JsonResponse
    {
        $u = auth()->user();
        abort_unless($u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'staff.view']) || count((array) $u->accessible_user_ids) > 0, 403, 'No permission.');   // company admin: always; a team leader / head: for the people they oversee
        $day = $this->day($r); $cid = (int) $u->company_id;
        $visible = $u->hrScopeIds() ?? (($u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('hr.manage')) ? null : $u->leadOwnerIds());
        $people = User::where('company_id', $cid)->where('is_active', true)->when($visible, fn ($q) => $q->whereIn('id', $visible))->orderBy('name')->get(['id', 'name', 'designation']);
        // daily_reports comes from migration 2026_12_27_000001 — until it has run, nobody has sent a report, so list everyone as not sent instead of a 500.
        $reps = Schema::hasTable('daily_reports') ? DailyReport::where('company_id', $cid)->whereDate('report_date', $day)->whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id') : collect();
        return response()->json(['date' => $day->toDateString(), 'rows' => $people->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'designation' => $p->designation,
            'sent' => (bool) ($reps[$p->id] ?? null), 'auto' => (bool) ($reps[$p->id]->auto ?? false), 'sent_at' => $reps[$p->id]?->sent_at?->toIso8601String() ?? null, 'note' => $reps[$p->id]->note ?? null, 'stats' => $reps[$p->id]->stats ?? null])->values()]);
    }

    // GET /hr/team-day?date=&user_id= — Team Day Overview: every person I oversee (numbers, lead status, attendance), or one person's detail
    public function overview(Request $r): JsonResponse
    {
        $u = auth()->user();
        abort_unless($u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'leads.view_all', 'staff.view']) || count((array) $u->accessible_user_ids) > 0, 403, 'No permission.');
        $uid = $r->filled('user_id') ? (int) $r->query('user_id') : null;
        return response()->json($this->svc->overview($u, $this->day($r), $uid));
    }
}
