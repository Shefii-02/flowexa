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
        // the owner is the account holder, not an employee who files a day report
        $ownerRoleIds = \Illuminate\Support\Facades\DB::table('roles')->where('company_id', $cid)->where('name', 'owner')->pluck('id')->all();
        $people = User::where('company_id', $cid)->where('is_active', true)->when($ownerRoleIds, fn ($q) => $q->where(fn ($w) => $w->whereNull('role_id')->orWhereNotIn('role_id', $ownerRoleIds)))->when($visible, fn ($q) => $q->whereIn('id', $visible))->orderBy('name')->get(['id', 'name', 'designation']);
        // daily_reports comes from migration 2026_12_27_000001 — until it has run, nobody has sent a report, so list everyone as not sent instead of a 500.
        $reps = Schema::hasTable('daily_reports') ? DailyReport::where('company_id', $cid)->whereDate('report_date', $day)->whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id') : collect();
        // ->get(), never $reps[$id]->…: on a collection a missing key is an "Undefined array key" error (a 500) — and most people have not sent a report
        return response()->json(['date' => $day->toDateString(), 'rows' => $people->map(fn ($p) => $this->row($p, $reps->get($p->id)))->values()]);
    }

    /** One person's line on the team page; $rep is null when they have not sent a report. */
    private function row(User $p, ?DailyReport $rep): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'designation' => $p->designation, 'sent' => $rep !== null, 'auto' => (bool) ($rep?->auto ?? false),
            'sent_at' => $rep?->sent_at?->toIso8601String(), 'note' => $rep?->note, 'stats' => $rep?->stats];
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
