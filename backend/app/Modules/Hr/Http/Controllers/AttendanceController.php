<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrRegularization;
use App\Modules\Hr\Models\HrAttendanceSession;
use App\Modules\Hr\Models\HrBreakSession;
use App\Modules\Hr\Models\HrBreakType;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendancePhotoStorage;
use App\Modules\Hr\Support\AttendanceSheet;
use App\Modules\Hr\Support\AttendanceService;
use App\Modules\Hr\Support\Geo;
use App\Modules\Hr\Support\HrNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceService $svc,
        private readonly AttendancePhotoStorage $photos,
        private readonly HrNotifier $notifier,
        private readonly AttendanceSheet $sheet,
    ) {}

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function canManage(): bool
    {
        $u = auth()->user();
        return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.attendance.view_all', 'staff.view']);
    }

    private function canEdit(): bool
    {
        $u = auth()->user();
        return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.attendance.edit']);
    }

    private function canViewPhotos(): bool
    {
        $u = auth()->user();
        return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'hr.attendance.view_photos']);
    }

    /**
     * A WFO punch outside the office geofence, on a company that made the
     * radius mandatory, blocks until the staff member gives a reason — the
     * message doubles as the "how far / how much allowed" the mobile app
     * shows, since a validation error's message is the only field that's
     * guaranteed to reach the caller unmodified.
     */
    private function guardMandatoryRadius(HrSetting $settings, string $workMode, array $geo, ?string $reason): void
    {
        if ($workMode !== 'wfo' || !$settings->geofence_mandatory || !$geo['out_of_geofence'] || filled($reason)) {
            return;
        }
        $message = $geo['distance'] === null
            ? ($geo['note_message'] ?? 'Your location could not be checked against the office radius.')
            : "You're {$geo['distance']} m from the office (allowed: {$settings->geofence_radius_m} m).";
        throw ValidationException::withMessages([
            'radius_reason' => "{$message} Add a reason to continue.",
        ]);
    }

    /** Office or home for today: see WfhService::workMode (an approved work-from-home day means home). */
    private function workModeFor(HrStaffProfile $profile, ?HrAttendance $att, ?string $requested = null): string
    {
        return app(\App\Modules\Hr\Support\WfhService::class)->workMode((int) $profile->company_id, (int) $profile->user_id, now(), $requested, $att?->work_mode, (string) $profile->work_mode);
    }

    /** @param array<string,string> $leaveDays date => on_leave|half_day */
    private function gate(HrSetting $settings, HrStaffProfile $profile, ?HrAttendance $today, array $leaveDays): array
    {
        $channel = request()->header('X-Client') === 'mobile' ? 'mobile' : 'web';
        $enabled = \App\Modules\Hr\Support\AttendanceGate::enabledFor($settings, $channel);

        return ['enabled' => $enabled, 'state' => \App\Modules\Hr\Support\AttendanceGate::state(
            $enabled, (bool) $profile->is_active, $this->svc->isWorkingDay($profile, now()), ($leaveDays[now()->toDateString()] ?? null) === 'on_leave', $today, (bool) $today?->openBreak(),
        )];
    }

    /** POST /hr/attendance/gate/dismiss — "Not now" on the clock-in screen shown after a clock-out: it does not come back until the next clock-out. */
    public function dismissGate(): JsonResponse
    {
        $today = HrAttendance::where('company_id', $this->companyId())->where('user_id', (int) auth()->id())->whereDate('work_date', now()->toDateString())->first();
        if ($today?->clock_out_at) { $today->update(['clockin_prompt_dismissed_for' => $today->clock_out_at]); }

        return response()->json(['dismissed' => (bool) $today?->clock_out_at]);
    }

    /** Must this person's punch carry a location? See the `geo_required` note in me(). */
    /** Minutes as hours:minutes for people: 687 -> "11:27", 45 -> "0:45" (written as "11:27 min"). */
    public static function hm(int $minutes): string
    {
        $m = max(0, $minutes);

        return intdiv($m, 60).':'.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
    }

    private function geoRequired(HrSetting $settings, HrStaffProfile $profile, string $workMode): bool
    {
        return (bool) $settings->geofence_mandatory && $settings->hasGeofence() && $profile->isGps() && $workMode === 'wfo';
    }

    /** Where the punch came from: what the caller says, else the phone app (X-Client: mobile) or the web. */
    private function punchSource(Request $request, array $data): string
    {
        return $data['source'] ?? ($request->header('X-Client') === 'mobile' ? 'mobile' : 'web');
    }

    private function storeSelfie(Request $request, string $action, bool $required): ?string
    {
        if (!$request->hasFile('selfie')) {
            if ($required) {
                throw ValidationException::withMessages(['selfie' => 'A selfie is required for this action.']);
            }
            return null;
        }
        return $this->photos->store(auth()->user(), $request->file('selfie'), $action);
    }

    // ── Self service ────────────────────────────────────────────────────────

    /** GET /hr/attendance/me — today + this-month summary. */
    public function me(): JsonResponse
    {
        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $settings = HrSetting::forCompany($companyId);
        $profile = HrStaffProfile::forUser($companyId, $userId);

        $today = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereDate('work_date', today())->with('breaks.breakType', 'sessions')->first();

        $monthRows = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereBetween('work_date', [now()->startOfMonth(), now()->endOfMonth()])->get();

        $leaveDays = $this->svc->approvedLeaveDays($companyId, $userId, now()->startOfMonth(), now()->endOfMonth(), $profile);   // date => on_leave | half_day
        $dayCounts = $this->svc->countDays($monthRows, $leaveDays);

        // while someone is still clocked in the stored worked_minutes is 0 (it is only written at clock-out): show the live figure, not saved
        if ($today && $today->clock_in_at && !$today->clock_out_at) { $today->setAttribute('worked_minutes', $this->svc->liveWorkedMinutes($today)); }

        return response()->json([
            'profile'  => $profile,
            'settings' => $settings->only([
                'office_start', 'office_end', 'geofence_radius_m', 'geofence_mandatory', 'timezone',
                'early_window_minutes', 'grace_minutes',
                'clock_out_early_window_minutes', 'clock_out_grace_minutes',
                'selfie_required_clock_in', 'selfie_required_clock_out',
                'selfie_required_break_start', 'selfie_required_break_end',
            ]) + [
                'late_note_mode' => $settings->lateNoteMode(),   // off | optional | required — "optional" = the reason is added from Attendance after clocking in
                // Does THIS person have to share a location? Only when the company enforces the office radius AND they are GPS-tracked
                // AND working from the office today. (`geofence_mandatory` alone is a company-wide switch — a work-from-home or
                // non-GPS colleague must not be blocked by it.)
                'geo_required' => $this->geoRequired($settings, $profile, $this->workModeFor($profile, $today)),
                'day_start' => \App\Modules\Hr\Support\DayStartScreen::config($settings),   // the screen after the first clock-in / every break-out
            ],
            // what to show instead of the page they opened: clock_in | end_break | after_clock_out | null (see AttendanceGate)
            'gate' => $this->gate($settings, $profile, $today, $leaveDays),
            'wfh_today' => app(\App\Modules\Hr\Support\WfhService::class)->isApprovedDay($companyId, $userId, now()),   // an approved work-from-home day: clock-in defaults to home
            'schedule' => $this->svc->schedule($settings, $profile, now()),
            'shift'    => $profile->shift_id && $profile->shift?->is_active ? ['name' => $profile->shift->name, 'start' => $profile->shift->start_time, 'end' => $profile->shift->end_time, 'grace_minutes' => $this->svc->graceFor($settings, $profile)] : null,
            'today'    => $today,
            'open_break' => $today?->openBreak(),
            'break_types' => HrBreakType::where('company_id', $companyId)->where('is_active', true)->orderBy('sort_order')->get(),
            'month' => [
                'present_days'     => $dayCounts['present'],   // a day covered by approved leave is a leave day, even with a clock-in
                'worked_hours'     => round($this->svc->workedHours($monthRows), 1),
                'late_days'        => $dayCounts['late'],
                'overtime_hours'   => round($monthRows->where('overtime_status', 'approved')->sum('overtime_minutes') / 60, 1),
                'on_leave_days'    => $dayCounts['leave'],
            ],
        ]);
    }

    /**
     * GET /hr/attendance/me/history?month=YYYY-MM — every day in that month (default: current),
     * clock in/out + every break in/out, plus leave requests overlapping the month. Always
     * self-scoped (no HR permission needed) — this is "My Attendance", not the admin view.
     */
    public function myHistory(Request $request): JsonResponse
    {
        $companyId = $this->companyId();
        $userId    = (int) auth()->id();
        $month     = $request->filled('month') ? Carbon::parse($request->string('month') . '-01') : now();
        $start     = $month->copy()->startOfMonth();
        $end       = $month->copy()->endOfMonth();

        $days = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereBetween('work_date', [$start, $end])
            ->with('breaks.breakType:id,name', 'sessions')
            ->orderByDesc('work_date')
            ->get();

        // a day an approved leave covers is a LEAVE day even with a clock-in: show it so, keep the recorded status and flag the clock-in
        $leaveDays = $this->svc->approvedLeaveDays($companyId, $userId, $start, $end);
        $days->each(function ($a) use ($leaveDays) {
            $k = $a->work_date->toDateString();
            if (isset($leaveDays[$k]) && in_array($a->status, ['present', 'absent'], true)) {
                $a->setAttribute('recorded_status', $a->status);
                $a->setAttribute('recorded_late_minutes', (int) $a->late_minutes);   // kept for the record; a leave day is never "late"
                $a->setAttribute('worked_on_leave', (bool) $a->clock_in_at);
                $a->status = $leaveDays[$k];
                $a->late_minutes = 0;
            }
        });

        $leave = \App\Modules\Hr\Models\HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)
            ->whereIn('status', ['approved', 'pending'])
            ->where('start_date', '<=', $end)
            ->where('end_date', '>=', $start)
            ->with('leaveType:id,name,color')
            ->orderByDesc('start_date')
            ->get();

        return response()->json(['data' => $days, 'leave' => $leave, 'month' => $start->format('Y-m')]);
    }

    /**
     * GET /hr/attendance/me/calendar?month=YYYY-MM — one entry per day of the month with a
     * single status (present/absent/on_leave/half_day/weekly_off/upcoming), for the mobile
     * Attendance screen's calendar strip + month tile counts. Days with no `hr_attendance` row
     * are inferred: a non-working day is `weekly_off`, a future day is `upcoming`, and a past
     * working day with neither a row nor an approved leave is `absent` — attendance rows are
     * only ever written by a clock-in or a leave decision, never by a nightly sweep.
     */
    public function myCalendar(Request $request): JsonResponse
    {
        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $profile = HrStaffProfile::forUser($companyId, $userId);
        $month = $request->filled('month') ? Carbon::parse($request->string('month') . '-01') : now();
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $today = today();

        $rows = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereBetween('work_date', [$start, $end])
            ->get(['work_date', 'status', 'late_minutes', 'clock_in_at'])
            ->keyBy(fn ($r) => $r->work_date->toDateString());
        $leaveDays = $this->svc->approvedLeaveDays($companyId, $userId, $start, $end, $profile);   // approved leave decides the day, clock-in or not

        $days = [];
        $counts = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0];
        $absent = array_flip($this->svc->absentDates($companyId, $userId, $start, $end));   // the one definition of "absent" (see AttendanceService::absentDays)
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $key = $d->toDateString();
            $row = $rows->get($key);

            if ($row) {
                $status = $row->status;
            } elseif ($this->svc->isHoliday($companyId, $d)) {
                $status = 'holiday';      // a company holiday — also in the future (25 Dec is a holiday, not an "upcoming" working day)
            } elseif (!$this->svc->isWorkingDay($profile, $d)) {
                $status = 'weekly_off';
            } elseif ($d->gt($today)) {
                $status = 'upcoming';
            } else {
                $status = isset($absent[$key]) ? 'absent' : 'on_leave';
            }
            if ($status === 'absent' && !isset($absent[$key])) { $status = $this->svc->isHoliday($companyId, $d) ? 'holiday' : 'weekly_off'; }
            $onLeave = isset($leaveDays[$key]);
            if ($onLeave) { $status = $leaveDays[$key]; }   // an "absent" row on a holiday / before joining / today is not an absence

            if ($status === 'present') {
                $counts['present']++;
                if ($row && $row->late_minutes > 0) {
                    $counts['late']++;
                }
            } elseif ($status === 'absent') {
                $counts['absent']++;
            } elseif (in_array($status, ['on_leave', 'half_day'], true)) {
                $counts['leave']++;
            }

            $days[] = ['date' => $key, 'status' => $status, 'late' => $status === 'present' && $row && $row->late_minutes > 0, 'worked_on_leave' => $onLeave && $row && $row->clock_in_at !== null];
        }

        return response()->json(['month' => $start->format('Y-m'), 'days' => $days, 'counts' => $counts]);
    }

    /**
     * POST /hr/attendance/precheck — dry run, writes nothing. Given the
     * action the app is about to perform and the device's current position,
     * reports whether a selfie/late-note/radius-reason would be needed —
     * every check here mirrors the real endpoint's own validation exactly,
     * but only ever the ones the company has actually turned on. Lets the
     * app prompt for a reason before the real punch instead of reacting to
     * a failed one; the real endpoint still re-validates everything itself,
     * so this being stale (e.g. the clock ticks past the grace window
     * between the two calls) never lets a bad punch through.
     */
    public function precheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:clock_in,clock_out,break_start,break_end',
            'lat'    => 'nullable|numeric|between:-90,90',
            'lng'    => 'nullable|numeric|between:-180,180',
        ]);

        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $settings = HrSetting::forCompany($companyId);
        $profile = HrStaffProfile::forUser($companyId, $userId);
        $now = now();

        $att = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereDate('work_date', $now->toDateString())->first();

        $workMode = $this->workModeFor($profile, $att);
        $geo = $this->svc->geofence($settings, $profile, $data['lat'] ?? null, $data['lng'] ?? null);
        $radiusReasonNeeded = $workMode === 'wfo' && $settings->geofence_mandatory && $geo['out_of_geofence'];

        $result = [
            'work_mode'            => $workMode,
            'selfie_required'      => (bool) $settings->{"selfie_required_{$data['action']}"},
            'radius_reason_needed' => $radiusReasonNeeded,
            'radius_message'       => null,
            'distance_m'           => $geo['distance'],
            'allowed_m'            => $settings->geofence_radius_m,
            'note_required'        => false,
            'note_optional'        => false,
            'note_message'         => null,
            'note_kind'            => null,   // new_session = asking why a 2nd clock-in the same day
            'late_minutes'         => 0,
            // what kind of delay `late_minutes` is, so the app can word it: late | early_leave | overtime | over_break (null = nothing to report)
            'delay_kind'           => null,
        ];

        if ($radiusReasonNeeded) {
            $result['radius_message'] = $geo['distance'] === null
                ? ($geo['note_message'] ?? 'Your location could not be checked against the office radius.')
                : "You're {$geo['distance']} m from the office (allowed: {$settings->geofence_radius_m} m).";
        }

        $secondSession = $data['action'] === 'clock_in' && $att?->clock_in_at;
        if ($secondSession) {
            // a 2nd (3rd…) clock-in the same day: ask WHY a new session is being started
            $result['note_required'] = true;
            $result['note_kind'] = 'new_session';
            $result['note_message'] = 'You already clocked in earlier today. Why are you clocking in again?';
        }

        if ($data['action'] === 'clock_in' && !$att?->clock_in_at) {
            $sched = $this->svc->schedule($settings, $profile, $now);
            $status = $this->svc->clockInStatus($now, $sched['start'], $settings->early_window_minutes, $this->svc->graceFor($settings, $profile));
            $result['late_minutes'] = $status['late_minutes'];
            $result['delay_kind'] = $status['color'] === 'danger' ? 'late' : null;   // inside the grace minutes is not "late"
            $result['late_note_mode'] = $settings->lateNoteMode();
            if ($status['requires_note'] && $settings->lateNoteMode() === 'required') {
                $result['note_required'] = true;
                $result['note_message'] = 'A reason is required when clocking in late.';
            } elseif ($status['requires_note'] && $settings->lateNoteMode() === 'optional') {
                $result['note_optional'] = true;
                $result['note_message'] = "You're ".self::hm((int) $status['late_minutes'])." min late — you can add a reason (optional).";
            }
        } elseif ($data['action'] === 'clock_out' && $att?->clock_in_at) {
            $sched = $this->svc->schedule($settings, $profile, $now);
            $earlyLeave = $now->lt($sched['end']) ? (int) round($now->diffInSeconds($sched['end']) / 60) : 0;
            $overtime = $now->gt($sched['end']) ? (int) round($sched['end']->diffInSeconds($now) / 60) : 0;
            $isEarly = $earlyLeave > $settings->clock_out_early_window_minutes;
            $isLate = $overtime > $settings->clock_out_grace_minutes;
            $result['late_minutes'] = $isEarly ? $earlyLeave : $overtime;
            $result['delay_kind'] = $isEarly ? 'early_leave' : ($isLate ? 'overtime' : null);
            if (($isEarly || $isLate) && $settings->require_early_leave_note) {
                $result['note_required'] = true;
                $result['note_message'] = $isEarly
                    ? 'A reason is required when leaving before the scheduled end time.'
                    : 'A reason is required — this clock-out is later than usual.';
            }
        } elseif ($data['action'] === 'break_end') {
            $session = $att?->openBreak();
            $type = $session?->breakType;
            if ($session && $type && $type->max_minutes) {
                $minutes = max(0, (int) round($session->start_at->diffInSeconds($now) / 60));
                $overBy = $minutes - $type->max_minutes;
                if ($overBy > 0) {
                    $result['late_minutes'] = $overBy;
                    $result['delay_kind'] = 'over_break';
                    $result['note_required'] = true;
                    $result['note_message'] = 'This break ran '.self::hm((int) $overBy).' min over the limit — add a reason.';
                }
            }
        }

        return response()->json($result);
    }

    /** POST /hr/attendance/clock-in */
    /**
     * POST /hr/attendance/late-note {note} — the person's own reason for today's late clock-in, added AFTER clocking in (company setting
     * "Late clock-in reason = Optional"). Only for a day they were actually late; saved on the attendance row where HR sees it.
     */
    public function addLateNote(Request $request): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $u = auth()->user();
        $settings = HrSetting::forCompany((int) $u->company_id);
        if ($settings->lateNoteMode() === 'off') {
            return response()->json(['message' => 'Late reasons are turned off for your company.'], 422);
        }
        $att = HrAttendance::where('company_id', $u->company_id)->where('user_id', $u->id)->whereDate('work_date', today())->first();
        if (!$att || !$att->clock_in_at || (int) $att->late_minutes <= 0 || $att->clock_in_status !== 'danger') {
            return response()->json(['message' => 'There is no late clock-in today to explain.'], 422);
        }
        $att->update(['late_note' => trim($data['note'])]);

        return response()->json(['message' => 'Reason saved.', 'data' => $att->fresh()]);
    }

    public function clockIn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat'    => 'nullable|numeric|between:-90,90',
            'lng'    => 'nullable|numeric|between:-180,180',
            'note'   => 'nullable|string|max:500',
            'radius_reason' => 'nullable|string|max:500',
            'source' => 'nullable|in:mobile,web,admin',
            'work_mode' => 'nullable|in:wfo,wfh',
            'selfie' => 'nullable|image|max:5120',
        ]);

        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $settings = HrSetting::forCompany($companyId);
        $profile = HrStaffProfile::forUser($companyId, $userId);
        $now = now();

        $att = HrAttendance::firstOrNew([
            'company_id' => $companyId, 'user_id' => $userId, 'work_date' => $now->toDateString(),
        ]);
        // Several sessions a day are allowed (split shifts, accidental clock-outs) — only a
        // session that's still open blocks a new clock-in. Lateness is judged on the first one.
        $source = $this->punchSource($request, $data);
        $isFirstSession = !$att->clock_in_at;
        if (!$isFirstSession && !$att->clock_out_at) {
            throw ValidationException::withMessages(['clock_in' => "You're already clocked in."]);
        }

        $workMode = $this->workModeFor($profile, $att, $data['work_mode'] ?? null);
        $sched = $this->svc->schedule($settings, $profile, $now);
        $status = $isFirstSession
            ? $this->svc->clockInStatus($now, $sched['start'], $settings->early_window_minutes, $this->svc->graceFor($settings, $profile))
            : ['color' => $att->clock_in_status ?: 'success', 'late_minutes' => (int) $att->late_minutes, 'requires_note' => false];
        $geo = $this->svc->geofence($settings, $profile, $data['lat'] ?? null, $data['lng'] ?? null);

        $this->guardMandatoryRadius($settings, $workMode, $geo, $data['radius_reason'] ?? null);

        if (!$isFirstSession && empty(trim((string) ($data['note'] ?? '')))) {
            throw ValidationException::withMessages(['note' => 'Please tell us why you are clocking in again.']);
        }

        if ($isFirstSession && $status['requires_note'] && $settings->lateNoteMode() === 'required' && empty(trim((string) ($data['note'] ?? '')))) {
            throw ValidationException::withMessages(['note' => 'A reason is required when clocking in late.']);
        }

        $photoUrl = $this->storeSelfie($request, 'clock_in', (bool) $settings->selfie_required_clock_in);

        // note: geofence danger wins over the timing colour
        $noteColor = $geo['note_color'] ?? $status['color'];
        $noteMsg = $geo['note_message']
            ?? ($status['late_minutes'] > 0 ? 'Clocked in '.self::hm((int) $status['late_minutes']).' min late.' : 'On time.');

        if ($isFirstSession) {
            $att->fill([
                'clock_in_at'              => $now,
                'clock_in_lat'            => $data['lat'] ?? null,
                'clock_in_lng'            => $data['lng'] ?? null,
                'clock_in_distance_m'     => $geo['distance'],
                'clock_in_out_of_geofence' => $geo['out_of_geofence'],
                'clock_in_photo_url'      => $photoUrl,
                'clock_in_radius_reason'  => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null,
                'clock_in_status'         => $status['color'],
                'work_mode'               => $workMode,
                'source'                  => $source,
                'late_minutes'            => $status['late_minutes'],
                'late_note'               => $data['note'] ?? null,
                'status'                  => 'present',
                'note_color'              => $noteColor,
                'note_message'            => ($data['note'] ?? null) ? ($noteMsg . ' — ' . $data['note']) : $noteMsg,
            ]);
        } else {
            // Back on the clock: the day is open again, so the previous session's punch-out
            // summary (early leave / overtime) is dropped and recomputed at the next clock-out.
            $att->fill([
                'clock_out_at' => null, 'clock_out_lat' => null, 'clock_out_lng' => null,
                'clock_out_distance_m' => null, 'clock_out_photo_url' => null, 'clock_out_radius_reason' => null,
                'early_leave_minutes' => 0, 'early_leave_note' => null,
                'overtime_minutes' => 0, 'overtime_note' => null, 'overtime_status' => 'none',
            ]);
        }
        $att->save();

        HrAttendanceSession::create([
            'company_id' => $companyId, 'user_id' => $userId, 'attendance_id' => $att->id,
            'clock_in_at' => $now,
            'clock_in_lat' => $data['lat'] ?? null, 'clock_in_lng' => $data['lng'] ?? null,
            'clock_in_distance_m' => $geo['distance'],
            'clock_in_photo_url' => $photoUrl,
            'clock_in_radius_reason' => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null,
            'clock_in_note' => $data['note'] ?? null,
            'source' => $source,
        ]);

        // one row per punch in the company's Google Sheet (when switched on) — queued, never blocks the punch
        $this->sheet->record(auth()->user(), 'Clock in', [
            'at' => $now, 'work_mode' => $workMode, 'source' => $source,
            'timing' => $isFirstSession
                ? ($status['color'] === 'danger' ? self::hm((int) $status['late_minutes']).' min late'
                    : ($status['late_minutes'] > 0 ? self::hm((int) $status['late_minutes']).' min after start (within grace)' : 'On time'))
                : 'Back on the clock',
            'note' => $data['note'] ?? null, 'distance' => $geo['distance'], 'outside' => (bool) $geo['out_of_geofence'],
            'radius_reason' => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null, 'photo' => $photoUrl,
        ]);

        $this->svc->syncAvailability($settings, $companyId, $userId, 'working');

        if ($isFirstSession && $status['requires_note']) {
            $this->notifier->notify(
                $settings->late_clockin_notify_user_ids,
                'hr_late_clock_in',
                '⏰ Late clock-in',
                auth()->user()->name . " clocked in ".self::hm((int) $status['late_minutes']).' min late'
                    . (!empty($data['note']) ? ": {$data['note']}" : '.'),
                ['user_id' => $userId, 'attendance_id' => $att->id],
            );
        }

        return response()->json(['data' => $att->fresh()->load('breaks', 'sessions'), 'status' => $status, 'geofence' => $geo,
            'day_start' => \App\Modules\Hr\Support\DayStartScreen::forEvent($settings, 'clock_in', $isFirstSession)], 201);
    }

    /** POST /hr/attendance/clock-out */
    public function clockOut(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat'  => 'nullable|numeric|between:-90,90',
            'lng'  => 'nullable|numeric|between:-180,180',
            'note' => 'nullable|string|max:500',
            'radius_reason' => 'nullable|string|max:500',
            'selfie' => 'nullable|image|max:5120',
        ]);

        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $settings = HrSetting::forCompany($companyId);
        $profile = HrStaffProfile::forUser($companyId, $userId);
        $now = now();

        $att = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereDate('work_date', $now->toDateString())->first();
        if (!$att || !$att->clock_in_at) {
            throw ValidationException::withMessages(['clock_out' => 'Not clocked in today.']);
        }
        $session = $att->openSession();
        if ($att->clock_out_at || !$session) {
            throw ValidationException::withMessages(['clock_out' => "You're already clocked out. Clock in to start a new session."]);
        }
        if ($att->openBreak()) {
            throw ValidationException::withMessages(['clock_out' => 'End your open break before clocking out.']);
        }

        $sched = $this->svc->schedule($settings, $profile, $now);
        $earlyLeave = $now->lt($sched['end']) ? (int) round($now->diffInSeconds($sched['end']) / 60) : 0;
        // overtime is time worked AFTER the shift end — and never from before the person clocked in (in 23:00, out 23:59 is 59 minutes, not 359)
        $breaks = (int) $att->breaks()->whereNotNull('end_at')->sum('minutes');
        $overtime = $this->svc->overtimeMinutes($att->clock_in_at, $now, $sched, $breaks, (int) $settings->overtime_min_minutes);   // only past the shift end AND beyond a full shift's worked hours
        $isEarly = $earlyLeave > $settings->clock_out_early_window_minutes;
        $isLate = $overtime > $settings->clock_out_grace_minutes;

        $geo = $this->svc->geofence($settings, $profile, $data['lat'] ?? null, $data['lng'] ?? null);
        $this->guardMandatoryRadius($settings, (string) ($att->work_mode ?: $profile->work_mode), $geo, $data['radius_reason'] ?? null);

        if ($isEarly && $settings->require_early_leave_note && empty($data['note'])) {
            throw ValidationException::withMessages(['note' => 'A reason is required when leaving before the scheduled end time.']);
        }
        if ($isLate && empty($data['note']) && $settings->require_early_leave_note) {
            throw ValidationException::withMessages(['note' => 'A reason is required — this clock-out is later than usual.']);
        }

        $photoUrl = $this->storeSelfie($request, 'clock_out', (bool) $settings->selfie_required_clock_out);

        $att->fill([
            'clock_out_at'         => $now,
            'clock_out_lat'        => $data['lat'] ?? null,
            'clock_out_lng'        => $data['lng'] ?? null,
            'clock_out_distance_m' => $geo['distance'],
            'clock_out_photo_url'  => $photoUrl,
            'clock_out_radius_reason' => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null,
            'early_leave_minutes'  => $earlyLeave,
            'early_leave_note'     => $earlyLeave > 0 ? ($data['note'] ?? null) : null,
            'overtime_minutes'     => $overtime,
            'overtime_note'        => $overtime > 0 ? ($data['note'] ?? null) : null,
            'overtime_status'      => $overtime > 0 ? ($settings->overtime_needs_approval ? 'pending' : 'approved') : 'none',
        ])->save();
        // the day's verdict once the person has clocked out: less than half the shift worked is a half day / absent, not "present"
        if (in_array($att->status, ['present', 'half_day', 'absent'], true)) {
            $verdict = $this->svc->dayVerdict(max(0, (int) round($att->clock_in_at->diffInSeconds($now) / 60) - $breaks), $sched);
            $att->update(['status' => $verdict] + ($verdict === 'absent' ? ['late_minutes' => 0] : []));
        }

        $session->update([
            'clock_out_at' => $now,
            'clock_out_lat' => $data['lat'] ?? null, 'clock_out_lng' => $data['lng'] ?? null,
            'clock_out_distance_m' => $geo['distance'],
            'clock_out_photo_url' => $photoUrl,
            'clock_out_radius_reason' => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null,
            'clock_out_note' => $data['note'] ?? null,
        ]);

        $this->sheet->record(auth()->user(), 'Clock out', [
            'at' => $now, 'work_mode' => $att->work_mode, 'source' => $this->punchSource($request, []),
            'timing' => $earlyLeave > 0 ? self::hm((int) $earlyLeave).' min early' : ($overtime > 0 ? self::hm((int) $overtime).' min overtime' : 'On time'),
            'note' => $data['note'] ?? null, 'distance' => $geo['distance'], 'outside' => (bool) $geo['out_of_geofence'],
            'radius_reason' => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null, 'photo' => $photoUrl,
        ]);

        $this->svc->recomputeTotals($att);
        $this->svc->syncAvailability($settings, $companyId, $userId, 'off');

        if ($isEarly || $isLate) {
            $this->notifier->notify(
                $settings->late_clockout_notify_user_ids,
                $isEarly ? 'hr_early_clock_out' : 'hr_late_clock_out',
                $isEarly ? '⏰ Early clock-out' : '⏰ Late clock-out',
                auth()->user()->name . ' ' . ($isEarly
                    ? "left {$earlyLeave} min before their scheduled end time"
                    : "clocked out {$overtime} min after their scheduled end time")
                    . (!empty($data['note']) ? ": {$data['note']}" : '.'),
                ['user_id' => $userId, 'attendance_id' => $att->id],
            );
        }

        return response()->json(['data' => $att->fresh()->load('breaks', 'sessions')]);
    }

    /**
     * POST /hr/attendance/request-reopen — self-service "I accidentally clocked out".
     * Superseded by multi-session days (clockIn() now simply opens a new session after a
     * clock-out); kept so older app builds that still call it keep working. It needs a manager's
     * approval — clock_out_at is never cleared just because the staff member asked.
     */
    public function requestReopen(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);

        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $settings = HrSetting::forCompany($companyId);

        $att = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereDate('work_date', today())->first();

        if (!$att || !$att->clock_out_at) {
            throw ValidationException::withMessages(['reopen' => "You're not clocked out today — nothing to reopen."]);
        }
        if ($att->reopen_status === 'pending') {
            throw ValidationException::withMessages(['reopen' => 'A reopen request for today is already pending.']);
        }

        if ($settings->reopen_auto_approve) {
            // No manager in the loop by company choice — grant it immediately, but still
            // record the request as reviewed-by-nobody/auto so the audit trail (who asked,
            // why, when) survives exactly as it would for a manually approved one.
            $att->update([
                'reopen_reason'       => $data['reason'],
                'reopen_requested_at' => now(),
                'reopen_reviewed_by'  => null,
                'reopen_reviewed_at'  => now(),
                ...$this->reopenApprovalFields(),
            ]);

            $this->notifier->notify(
                $settings->late_clockout_notify_user_ids,
                'hr_reopen_auto_approved',
                '🔓 Attendance reopened (auto-approved)',
                auth()->user()->name . " clocked back in after an auto-approved reopen: {$data['reason']}",
                ['user_id' => $userId, 'attendance_id' => $att->id],
            );

            return response()->json(['data' => $att->fresh(), 'auto_approved' => true]);
        }

        $att->update([
            'reopen_status'       => 'pending',
            'reopen_reason'       => $data['reason'],
            'reopen_requested_at' => now(),
            'reopen_reviewed_by'  => null,
            'reopen_reviewed_at'  => null,
        ]);

        $this->notifier->notify(
            $settings->late_clockout_notify_user_ids,
            'hr_reopen_request',
            '🔓 Attendance reopen request',
            auth()->user()->name . " wants today's clock-out undone: {$data['reason']}",
            ['user_id' => $userId, 'attendance_id' => $att->id],
        );

        return response()->json(['data' => $att->fresh(), 'auto_approved' => false]);
    }

    /** Fields that undo a clock-out — shared by an admin approval and an auto-approval. */
    private function reopenApprovalFields(): array
    {
        return [
            'reopen_status'        => 'approved',
            'clock_out_at'         => null,
            'clock_out_lat'        => null,
            'clock_out_lng'        => null,
            'clock_out_distance_m' => null,
            'clock_out_photo_url'  => null,
            'clock_out_radius_reason' => null,
            'early_leave_minutes'  => 0,
            'early_leave_note'     => null,
            'overtime_minutes'     => 0,
            'overtime_note'        => null,
            'overtime_status'      => 'none',
        ];
    }

    /** GET /hr/attendance/reopen-requests — pending (default) or all reopen requests, for review. */
    public function reopenRequests(Request $request): JsonResponse
    {
        abort_unless($this->canManage(), 403, 'No HR permission.');

        $rows = HrAttendance::where('company_id', $this->companyId())
            ->whereNotNull('reopen_status')
            ->when(!$request->boolean('all'), fn ($q) => $q->where('reopen_status', 'pending'))
            ->with('user:id,name,avatar,department')
            ->orderByDesc('reopen_requested_at')
            ->paginate((int) min(max($request->integer('per_page', 50), 1), 200));

        return response()->json($rows);
    }

    /** POST /hr/attendance/{id}/reopen — approve (clears clock_out_at so they can clock back
     *  in) or reject a staff member's reopen request. */
    public function reviewReopen(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canManage(), 403, 'No HR permission.');

        $data = $request->validate(['decision' => 'required|in:approved,rejected']);
        $att = HrAttendance::where('company_id', $this->companyId())->findOrFail($id);

        if ($att->reopen_status !== 'pending') {
            throw ValidationException::withMessages(['reopen' => 'This request has already been reviewed.']);
        }

        $att->update([
            'reopen_reviewed_by' => auth()->id(),
            'reopen_reviewed_at' => now(),
            ...($data['decision'] === 'approved' ? $this->reopenApprovalFields() : ['reopen_status' => 'rejected']),
        ]);

        return response()->json(['data' => $att->fresh()]);
    }

    // ── Breaks ─────────────────────────────────────────────────────────────

    public function breakStart(Request $request): JsonResponse
    {
        $data = $request->validate([
            'break_type_id' => 'nullable|integer',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'radius_reason' => 'nullable|string|max:500',
            'selfie' => 'nullable|image|max:5120',
        ]);

        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $settings = HrSetting::forCompany($companyId);
        $profile = HrStaffProfile::forUser($companyId, $userId);

        $att = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereDate('work_date', today())->first();
        if (!$att || !$att->clock_in_at || $att->clock_out_at) {
            throw ValidationException::withMessages(['break' => 'You must be clocked in to start a break.']);
        }
        if ($att->openBreak()) {
            throw ValidationException::withMessages(['break' => 'A break is already running.']);
        }

        $type = ($data['break_type_id'] ?? null)
            ? HrBreakType::where('company_id', $companyId)->find($data['break_type_id'])
            : null;

        if ($type && $type->daily_limit) {
            $used = $att->breaks()->where('break_type_id', $type->id)->count();
            if ($used >= $type->daily_limit) {
                throw ValidationException::withMessages(['break' => "Daily limit reached for \"{$type->name}\" ({$type->daily_limit}/day)."]);
            }
        }

        $geo = $this->svc->geofence($settings, $profile, $data['lat'] ?? null, $data['lng'] ?? null);
        $this->guardMandatoryRadius($settings, (string) ($att->work_mode ?: $profile->work_mode), $geo, $data['radius_reason'] ?? null);

        $photoUrl = $this->storeSelfie($request, 'break_start', (bool) $settings->selfie_required_break_start);

        $session = HrBreakSession::create([
            'company_id'      => $companyId,
            'user_id'         => $userId,
            'attendance_id'   => $att->id,
            'break_type_id'   => $type?->id,
            'start_at'        => now(),
            'start_lat'       => $data['lat'] ?? null,
            'start_lng'       => $data['lng'] ?? null,
            'start_distance_m' => $geo['distance'],
            'start_status'    => $geo['out_of_geofence'] ? 'danger' : 'info',
            'start_photo_url' => $photoUrl,
        ]);

        $this->sheet->record(auth()->user(), 'Break start', [
            'at' => $session->start_at, 'work_mode' => $att->work_mode, 'source' => $this->punchSource($request, []),
            'timing' => $type ? "{$type->name}" . ($type->max_minutes ? " (up to {$type->max_minutes} min)" : '') : 'Break',
            'distance' => $geo['distance'], 'outside' => (bool) $geo['out_of_geofence'],
            'radius_reason' => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null,
            'break_type' => $type?->name, 'photo' => $photoUrl,
        ]);

        $this->svc->syncAvailability($settings, $companyId, $userId, 'on_break');

        return response()->json(['data' => $session->load('breakType')], 201);
    }

    public function breakEnd(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lat'  => 'nullable|numeric|between:-90,90',
            'lng'  => 'nullable|numeric|between:-180,180',
            'note' => 'nullable|string|max:500',
            'radius_reason' => 'nullable|string|max:500',
            'selfie' => 'nullable|image|max:5120',
        ]);

        $companyId = $this->companyId();
        $userId = (int) auth()->id();
        $settings = HrSetting::forCompany($companyId);
        $profile = HrStaffProfile::forUser($companyId, $userId);

        $att = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->whereDate('work_date', today())->first();
        $session = $att?->openBreak();
        if (!$session) {
            throw ValidationException::withMessages(['break' => 'No running break.']);
        }

        $geo = $this->svc->geofence($settings, $profile, $data['lat'] ?? null, $data['lng'] ?? null);
        $this->guardMandatoryRadius($settings, (string) ($att->work_mode ?: $profile->work_mode), $geo, $data['radius_reason'] ?? null);

        $now = now();
        $minutes = max(0, (int) round($session->start_at->diffInSeconds($now) / 60));
        $type = $session->breakType;
        $overBy = ($type && $type->max_minutes && $minutes > $type->max_minutes) ? $minutes - $type->max_minutes : 0;

        if ($overBy > 0 && empty($data['note'])) {
            throw ValidationException::withMessages(['note' => "This break ran {$overBy} min over the limit — add a reason."]);
        }

        $photoUrl = $this->storeSelfie($request, 'break_end', (bool) $settings->selfie_required_break_end);

        $session->update([
            'end_at'          => $now,
            'end_lat'         => $data['lat'] ?? null,
            'end_lng'         => $data['lng'] ?? null,
            'end_distance_m'  => $geo['distance'],
            'minutes'         => $minutes,
            'over_limit'      => $overBy > 0,
            'over_by_minutes' => $overBy,
            'note'            => $data['note'] ?? null,
            'end_photo_url'   => $photoUrl,
        ]);

        $this->svc->recomputeTotals($att);
        $this->sheet->record(auth()->user(), 'Break end', [
            'at' => $now, 'work_mode' => $att->work_mode, 'source' => $this->punchSource($request, []),
            'timing' => $overBy > 0 ? "{$minutes} min ({$overBy} min over the limit)" : "{$minutes} min",
            'note' => $data['note'] ?? null, 'distance' => $geo['distance'], 'outside' => (bool) $geo['out_of_geofence'],
            'radius_reason' => $geo['out_of_geofence'] ? ($data['radius_reason'] ?? null) : null,
            'break_type' => $type?->name, 'photo' => $photoUrl,
        ]);

        $this->svc->syncAvailability($settings, $companyId, $userId, 'working');

        if ($overBy > 0) {
            $this->notifier->notify(
                $settings->break_overrun_notify_user_ids,
                'hr_break_overrun',
                '⏰ Break ran over',
                auth()->user()->name . " took a break {$overBy} min over the limit"
                    . (!empty($data['note']) ? ": {$data['note']}" : '.'),
                ['user_id' => $userId, 'attendance_id' => $att->id],
            );
        }

        return response()->json([
            'data' => $session->fresh()->load('breakType'),
            'over_limit' => $overBy > 0,
            'over_by_minutes' => $overBy,
            'day_start' => \App\Modules\Hr\Support\DayStartScreen::forEvent($settings, 'break_end'),   // back from a break: the day-start screen again
        ]);
    }

    // ── Team / admin ───────────────────────────────────────────────────────

    /** GET /hr/attendance — team attendance for a day/range. */
    public function index(Request $request): JsonResponse
    {
        abort_unless($this->canManage(), 403, 'No HR permission.');
        $scope = auth()->user()->hrScopeIds();   // "my team only" managers

        $rows = HrAttendance::where('company_id', $this->companyId())
            ->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope))
            ->with('user:id,name,avatar,department', 'breaks:id,attendance_id,break_type_id,start_at,end_at,minutes,over_limit', 'breaks.breakType:id,name', 'sessions')
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('date'), fn ($q) => $q->whereDate('work_date', $request->date('date')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('work_date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('work_date', '<=', $request->date('to')))
            ->when(!$request->hasAny(['date', 'from', 'to']), fn ($q) => $q->whereDate('work_date', today()))
            ->orderByDesc('work_date')->orderByDesc('clock_in_at')
            ->paginate((int) min(max($request->integer('per_page', 100), 1), 1000));

        if (!$this->canViewPhotos()) {
            $rows->getCollection()->each(function ($att) {
                $att->makeHidden(['clock_in_photo_url', 'clock_out_photo_url', 'clock_in_lat', 'clock_in_lng', 'clock_out_lat', 'clock_out_lng']);
                $att->sessions->each->makeHidden(['clock_in_photo_url', 'clock_out_photo_url', 'clock_in_lat', 'clock_in_lng', 'clock_out_lat', 'clock_out_lng']);
            });
        }

        // which leave type backs each "on leave" day
        $leaveDays = $rows->getCollection()->filter(fn ($a) => in_array($a->status, ['on_leave', 'half_day'], true));
        if ($leaveDays->isNotEmpty()) {
            $leaves = \App\Modules\Hr\Models\HrLeaveRequest::where('company_id', $this->companyId())->whereIn('user_id', $leaveDays->pluck('user_id')->unique())->where('status', 'approved')
                ->whereDate('start_date', '<=', $leaveDays->max('work_date'))->whereDate('end_date', '>=', $leaveDays->min('work_date'))->with('leaveType:id,name')->get();
            $leaveDays->each(function ($a) use ($leaves) {
                $l = $leaves->first(fn ($x) => (int) $x->user_id === (int) $a->user_id && $x->start_date->lte($a->work_date) && $x->end_date->gte($a->work_date));
                $a->setAttribute('leave_name', $l?->leaveType?->name);
                $a->setAttribute('leave_linked', (bool) $l);
            });
        }

        return response()->json($rows);
    }

    /** POST /hr/attendance — admin creates a missed / manual attendance row. */
    public function storeEntry(Request $request): JsonResponse
    {
        abort_unless($this->canEdit(), 403, 'No permission to edit attendance.');

        $data = $request->validate([
            'user_id'      => 'required|integer',
            'work_date'    => 'required|date',
            'clock_in_at'  => 'nullable|date',
            'clock_out_at' => 'nullable|date',
            'status'       => 'nullable|in:present,absent,on_leave,half_day,weekly_off',
            'note_message' => 'nullable|string|max:255',
            'leave_type_id' => 'nullable|integer',   // the leave type a day marked "on leave" is taken from
        ]);

        $person = \App\Models\User::where('company_id', $this->companyId())->findOrFail($data['user_id']);
        $existing = HrAttendance::where('company_id', $this->companyId())->where('user_id', $person->id)->whereDate('work_date', \Illuminate\Support\Carbon::parse($data['work_date'])->toDateString())->first();
        // a day marked absent / on leave / weekly off carries no clock times: the ones already on the day are cleared, not carried along
        $noTimes = in_array($data['status'] ?? null, ['absent', 'on_leave', 'weekly_off'], true);
        if ($noTimes) { $data['clock_in_at'] = null; $data['clock_out_at'] = null; }
        $keepIn = $noTimes ? null : ($data['clock_in_at'] ?? $existing?->clock_in_at); $keepOut = $noTimes ? null : ($data['clock_out_at'] ?? $existing?->clock_out_at);
        $this->assertEntryValid($person, $data['work_date'], $keepIn, $keepOut, $data['status'] ?? null, $existing);

        $att = HrAttendance::firstOrNew([
            'company_id' => $this->companyId(),
            'user_id'    => $data['user_id'],
            'work_date'  => \Illuminate\Support\Carbon::parse($data['work_date'])->toDateString(),
        ]);
        $att->fill([
            'clock_in_at'  => $noTimes ? null : ($data['clock_in_at'] ?? $att->clock_in_at),
            'clock_out_at' => $noTimes ? null : ($data['clock_out_at'] ?? $att->clock_out_at),
            'status'       => $data['status'] ?? ($data['clock_in_at'] ?? $att->clock_in_at ? 'present' : ($att->status ?: 'absent')),
            'note_message' => $data['note_message'] ?? $att->note_message ?? 'Manual entry',
            'note_color'   => $att->note_color ?? 'info',
            'source'       => 'admin',
        ]);
        \Illuminate\Support\Facades\DB::transaction(function () use ($att, $person, $existing, $data, $noTimes) {
            if ($noTimes && $existing) {   // the day's old sessions / breaks / lateness / overtime go with its clock times
                $existing->sessions()->delete(); $existing->breaks()->delete();
                $att->fill(['late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0, 'overtime_status' => 'none', 'worked_minutes' => 0, 'break_minutes' => 0, 'clock_in_status' => null]);
            }
            $att->save();
            $this->syncLeaveWithStatus($att, $person, $existing?->status, $data['leave_type_id'] ?? null);
            $this->syncSessionsFromDay($att);
            $this->applyScheduleMetrics($att);
        });

        return response()->json(['data' => $att->fresh()->load('sessions')], 201);
    }

    /** PATCH /hr/attendance/{id} — admin correction of a wrong / missed entry. */
    public function update(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canEdit(), 403, 'No permission to edit attendance.');

        $att = HrAttendance::where('company_id', $this->companyId())->findOrFail($id);
        $data = $request->validate([
            'clock_in_at'  => 'nullable|date',
            'clock_out_at' => 'nullable|date',
            'status'       => 'nullable|in:present,absent,on_leave,half_day,weekly_off',
            'note_message' => 'nullable|string|max:255',
            'note_color'   => 'nullable|in:danger,warning,success,info,primary',
            'overtime_status' => 'nullable|in:none,pending,approved,rejected',
            'leave_type_id' => 'nullable|integer',
            'is_test'      => 'nullable|boolean',   // mark / unmark a test entry — it is then left out of every HR figure
        ]);
        // only when times or status are being changed — a note edit on an older, imperfect row still goes through
        if (array_intersect_key($data, array_flip(['clock_in_at', 'clock_out_at', 'status']))) $this->assertEntryValid(\App\Models\User::where('company_id', $this->companyId())->findOrFail($att->user_id), $att->work_date->toDateString(),
            array_key_exists('clock_in_at', $data) ? $data['clock_in_at'] : $att->clock_in_at, array_key_exists('clock_out_at', $data) ? $data['clock_out_at'] : $att->clock_out_at, $data['status'] ?? $att->status, $att);
        if (!empty($data['clock_out_at'])) { $data['clock_out_auto'] = false; }   // a real clock-out replaces the automatic one
        $oldStatus = $att->status; $typeId = $data['leave_type_id'] ?? null; unset($data['leave_type_id']);
        \Illuminate\Support\Facades\DB::transaction(function () use ($att, $data, $oldStatus, $typeId) {
            $att->update($data);
            if (array_key_exists('status', $data)) {
                $this->syncLeaveWithStatus($att, \App\Models\User::findOrFail($att->user_id), $oldStatus, $typeId);
            }
            $this->syncSessionsFromDay($att);
            $this->applyScheduleMetrics($att);
        });

        return response()->json(['data' => $att->fresh()->load('sessions')]);
    }

    private const LEAVE_MARK = 'Marked on leave in attendance';

    /**
     * Keeps leave and attendance one story. A day marked "on leave" is backed by an approved leave request of a chosen type (so the type is
     * recorded and the balance goes down); one already covered by an approved leave is just linked. Moving a day away from "on leave"
     * cancels the request this created (a multi-day request someone else entered is left alone — cancel it under Leave Requests).
     */
    private function syncLeaveWithStatus(HrAttendance $att, \App\Models\User $person, ?string $oldStatus, ?int $typeId): void
    {
        $cid = $this->companyId(); $date = $att->work_date->copy()->startOfDay();
        $status = $att->status;
        $cover = fn () => \App\Modules\Hr\Models\HrLeaveRequest::where('company_id', $cid)->where('user_id', $person->id)->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->with('leaveType')->first();

        if (in_array($oldStatus, ['on_leave', 'half_day'], true) && ! in_array($status, ['on_leave', 'half_day'], true)) {
            \App\Modules\Hr\Models\HrLeaveRequest::where('company_id', $cid)->where('user_id', $person->id)->where('status', 'approved')->where('reason', self::LEAVE_MARK)
                ->whereDate('start_date', $date)->whereDate('end_date', $date)->update(['status' => 'cancelled']);   // the balance comes back
            return;
        }
        if (! in_array($status, ['on_leave', 'half_day'], true)) { return; }

        if ($c = $cover()) {
            if ($c->status === 'pending') {
                throw ValidationException::withMessages(['status' => "{$person->name} has a leave request for this day that is still waiting — approve it under Leave Requests instead."]);
            }
            $att->update(['note_message' => 'On leave: ' . ($c->leaveType?->name ?? 'Leave')]);
            return;
        }
        if (! $typeId) {
            if ($status === 'half_day') { return; }   // a half day can also be a part-day of work; leave is only booked when a type is chosen
            throw ValidationException::withMessages(['leave_type_id' => 'Pick the leave type (e.g. Sick leave) — a day marked on leave is taken from that balance.']);
        }
        $type = \App\Modules\Hr\Models\HrLeaveType::where('company_id', $cid)->where('is_active', true)->find($typeId);
        if (! $type) { throw ValidationException::withMessages(['leave_type_id' => 'That leave type is not available.']); }
        $half = $status === 'half_day';
        $days = $half ? 0.5 : $this->svc->leaveDays($cid, (int) $person->id, $date, $date);
        if ($days <= 0) { throw ValidationException::withMessages(['status' => 'That day is a weekly off or a holiday — it needs no leave.']); }
        $bal = app(\App\Modules\Hr\Support\LeaveBalanceService::class)->balance($cid, (int) $person->id, $type, $date);
        if (! $bal['unlimited'] && $days > $bal['available'] + 0.001) {
            throw ValidationException::withMessages(['leave_type_id' => "{$person->name} has only {$bal['available']} day(s) of {$type->name} available."]);
        }
        \App\Modules\Hr\Models\HrLeaveRequest::create(['company_id' => $cid, 'user_id' => $person->id, 'leave_type_id' => $type->id, 'start_date' => $date, 'end_date' => $date,
            'days' => $days, 'half_day' => $half, 'half_day_session' => $half ? 'first_half' : null, 'reason' => self::LEAVE_MARK, 'status' => 'approved', 'reviewed_by' => auth()->id(), 'reviewed_at' => now()]);
        $att->update(['note_message' => 'On leave: ' . $type->name . ($half ? ' (half day)' : '')]);
    }

    /**
     * One rule set for every hand-made entry (add and edit): a real day, after the person joined, not in the future, clock-out after
     * clock-in, times that belong to that day, and no "present" without a clock-in. Throws a 422 naming the field.
     */
    private function assertEntryValid(\App\Models\User $person, string $workDate, $in, $out, ?string $status, ?HrAttendance $existing = null): void
    {
        $day = \Illuminate\Support\Carbon::parse($workDate)->startOfDay();
        $in = $in ? \Illuminate\Support\Carbon::parse($in) : null;
        $out = $out ? \Illuminate\Support\Carbon::parse($out) : null;
        $status = $status ?: ($in ? 'present' : ($existing?->status ?: 'absent'));
        $fail = fn (string $field, string $msg) => throw ValidationException::withMessages([$field => $msg]);

        if ($day->gt(today())) { $fail('work_date', 'The date is in the future — attendance can only be recorded for today or earlier.'); }
        $joined = $person->joined_on ?: $person->created_at;
        if ($joined && $day->lt(\Illuminate\Support\Carbon::parse($joined)->startOfDay())) {
            $fail('work_date', "{$person->name} joined on " . \Illuminate\Support\Carbon::parse($joined)->format('d M Y') . ' — there can be no attendance before that.');
        }
        if ($in && $in->gt(now()->addMinutes(5))) { $fail('clock_in_at', 'Clock-in is in the future.'); }
        if ($out && $out->gt(now()->addMinutes(5))) { $fail('clock_out_at', 'Clock-out is in the future.'); }
        if ($in && ! $in->isSameDay($day) && ! ($in->lt($day) && $in->gte($day->copy()->subHours(6)))) { $fail('clock_in_at', 'Clock-in must be on the attendance date (' . $day->format('d M Y') . ').'); }
        if ($out && ! $in) { $fail('clock_in_at', 'Add the clock-in time as well — a clock-out needs one.'); }
        if ($in && $out && $out->lte($in)) { $fail('clock_out_at', 'Clock-out must be after clock-in.'); }
        if ($in && $out && $in->diffInHours($out) > 24) { $fail('clock_out_at', 'Clock-out is more than 24 hours after clock-in — check the date.'); }
        if (in_array($status, ['present', 'half_day'], true) && ! $in) { $fail('clock_in_at', ucfirst(str_replace('_', ' ', $status)) . ' needs a clock-in time.'); }
        if (in_array($status, ['absent', 'on_leave', 'weekly_off'], true) && ($in || $out)) { $fail('status', 'A day marked ' . str_replace('_', ' ', $status) . ' cannot have clock times — clear them or mark it present.'); }
    }

    /** GET /hr/attendance/register?month=YYYY-MM[&format=csv] — the monthly register (muster roll). */
    public function register(Request $request, \App\Modules\Hr\Support\AttendanceRegister $reg)
    {
        abort_unless($this->canManage(), 403, 'No HR permission.');
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');
        $data = $reg->build($this->companyId(), $month);
        if ($request->query('format') !== 'csv') { return response()->json($data); }
        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_merge(['Staff', 'Department'], array_column($data['days'], 'day'), ['Present', 'Half days', 'Leave', 'Absent', 'Weekly off', 'Holidays', 'Late days']));
            foreach ($data['rows'] as $r) {
                fputcsv($out, array_merge([$r['name'], $r['department']], array_values($r['cells']), [$r['totals']['P'], $r['totals']['HD'], $r['totals']['L'], $r['totals']['A'], $r['totals']['WO'], $r['totals']['H'], $r['totals']['late']]));
            }
            fputcsv($out, []); fputcsv($out, ['P = present, A = absent, HD = half day, L = leave, WO = weekly off, H = holiday']);
            fclose($out);
        }, "attendance-register-{$month}.csv", ['Content-Type' => 'text/csv']);
    }

    /**
     * POST /hr/attendance/import (multipart: file CSV, dry_run, overwrite) — backfill many days at once.
     * Columns (header row, any order): staff (email or exact name) · date · in · out · status · note. Every row goes through the same checks as a hand-made entry.
     */
    public function importCsv(Request $request): JsonResponse
    {
        abort_unless($this->canEdit(), 403, 'No permission to edit attendance.');
        $request->validate(['file' => 'required|file|max:5120', 'dry_run' => 'nullable|boolean', 'overwrite' => 'nullable|boolean']);
        if (!in_array(strtolower($request->file('file')->getClientOriginalExtension()), ['csv', 'txt'], true)) {
            throw ValidationException::withMessages(['file' => 'Upload a CSV file (in Excel: Save As → CSV).']);
        }
        $raw = (string) file_get_contents($request->file('file')->getRealPath());
        if (str_starts_with($raw, "\xEF\xBB\xBF")) { $raw = substr($raw, 3); }
        $delim = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count(strtok($raw, "\n") ?: '', $d))->first();
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $raw); rewind($fh);
        $head = null; $rows = [];
        while (($r = fgetcsv($fh, 0, $delim)) !== false) {
            if (count(array_filter($r, fn ($c) => trim((string) $c) !== '')) === 0) { continue; }
            if (!$head) {
                $head = array_map(fn ($h) => preg_replace('/[^a-z]/', '', mb_strtolower((string) $h)), $r);
                continue;
            }
            $rows[] = $r;
            if (count($rows) > 2000) { throw ValidationException::withMessages(['file' => 'Too many rows (limit 2,000) — import it in parts.']); }
        }
        fclose($fh);
        $col = function (array $names) use ($head) { foreach ($names as $n) { $i = array_search($n, (array) $head, true); if ($i !== false) return $i; } return null; };
        $c = ['staff' => $col(['staff', 'email', 'employee', 'name', 'staffemail']), 'date' => $col(['date', 'workdate', 'day']), 'in' => $col(['in', 'clockin', 'intime', 'checkin']),
              'out' => $col(['out', 'clockout', 'outtime', 'checkout']), 'status' => $col(['status']), 'note' => $col(['note', 'notes', 'remarks', 'reason'])];
        if ($c['staff'] === null || $c['date'] === null) {
            throw ValidationException::withMessages(['file' => 'The first row must name the columns: staff (email or name), date, in, out — status and note are optional.']);
        }

        $cid = $this->companyId(); $dry = $request->boolean('dry_run'); $over = $request->boolean('overwrite');
        $users = \App\Models\User::where('company_id', $cid)->get(['id', 'name', 'email', 'joined_on', 'created_at']);
        $byEmail = $users->keyBy(fn ($u) => mb_strtolower($u->email)); $byName = $users->groupBy(fn ($u) => mb_strtolower(trim($u->name)));
        $parseDate = function (string $v): ?Carbon {
            foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd-M-Y', 'd M Y', 'd/m/y', 'd.m.Y'] as $f) { try { $d = Carbon::createFromFormat('!' . $f, trim($v)); if ($d && $d->format($f) === trim($v) && $d->year > 2000) return $d; } catch (\Throwable) {} }
            return null;
        };
        $parseTime = function (string $v, Carbon $day): ?Carbon {
            $v = trim($v); if ($v === '') return null;
            foreach (['H:i', 'H:i:s', 'g:i A', 'g:i a', 'h:i A'] as $f) { try { $t = Carbon::createFromFormat('!' . $f, $v); if ($t) return $day->copy()->setTime($t->hour, $t->minute); } catch (\Throwable) {} }
            try { return Carbon::parse($v); } catch (\Throwable) { return null; }
        };

        $report = []; $saved = 0; $seen = [];
        foreach ($rows as $n => $r) {
            $line = $n + 2; $get = fn (?int $i) => $i === null ? '' : trim((string) ($r[$i] ?? ''));
            $err = function (string $m) use (&$report, $line, $get, $c) { $report[] = ['line' => $line, 'staff' => $get($c['staff']), 'date' => $get($c['date']), 'ok' => false, 'message' => $m]; };
            $who = $get($c['staff']);
            $person = $byEmail->get(mb_strtolower($who)) ?? (($g = $byName->get(mb_strtolower($who))) && $g->count() === 1 ? $g->first() : null);
            if (!$person) { $err($byName->get(mb_strtolower($who)) ? 'More than one staff member has that name — use the email.' : 'No staff member matches "' . $who . '".'); continue; }
            $day = $parseDate($get($c['date']));
            if (!$day) { $err('Date not understood (use 2026-12-08 or 08/12/2026).'); continue; }
            $in = $parseTime($get($c['in']), $day); $out = $parseTime($get($c['out']), $day);
            if ($get($c['in']) !== '' && !$in) { $err('Clock-in time not understood.'); continue; }
            if ($get($c['out']) !== '' && !$out) { $err('Clock-out time not understood.'); continue; }
            if ($in && $out && $out->lte($in) && $out->hour < 12 && $in->hour >= 12) { $out->addDay(); }   // a night shift written as 22:00 → 06:00
            $status = mb_strtolower(str_replace([' ', '-'], '_', $get($c['status'])));
            $status = ['p' => 'present', 'a' => 'absent', 'hd' => 'half_day', 'halfday' => 'half_day', 'wo' => 'weekly_off', 'l' => 'on_leave', 'leave' => 'on_leave'][$status] ?? $status;
            if ($status !== '' && !in_array($status, ['present', 'absent', 'half_day', 'weekly_off', 'on_leave'], true)) { $err('Status must be present, absent, half_day or weekly_off.'); continue; }
            if ($status === 'on_leave') { $err('Record leave under Leave Requests → Apply leave for staff (it needs a leave type and balance).'); continue; }
            $key = $person->id . '|' . $day->toDateString();
            if (isset($seen[$key])) { $err('The same person and date appear twice in the file.'); continue; }
            $seen[$key] = true;
            $existing = HrAttendance::where('company_id', $cid)->where('user_id', $person->id)->whereDate('work_date', $day)->first();
            if ($existing && ($existing->clock_in_at || $existing->status !== 'absent') && !$over) { $err('Already has attendance for that day (tick "overwrite" to replace it).'); continue; }
            try {
                $this->assertEntryValid($person, $day->toDateString(), $in, $out, $status ?: null, $existing);
            } catch (ValidationException $e) { $err((string) collect($e->errors())->flatten()->first()); continue; }

            if (!$dry) {
                \Illuminate\Support\Facades\DB::transaction(function () use ($cid, $person, $day, $in, $out, $status, $get, $c, $existing) {
                    $att = $existing ?? new HrAttendance(['company_id' => $cid, 'user_id' => $person->id, 'work_date' => $day->toDateString()]);
                    $att->fill(['clock_in_at' => $in, 'clock_out_at' => $out, 'status' => $status ?: ($in ? 'present' : 'absent'), 'note_message' => $get($c['note']) ?: 'Imported from CSV', 'note_color' => $att->note_color ?? 'info', 'source' => 'admin']);
                    if (!$in && $existing) { $att->clock_in_at = null; $att->clock_out_at = null; }
                    $att->save();
                    $this->syncSessionsFromDay($att);
                    $this->applyScheduleMetrics($att);
                });
            }
            $saved++;
            $report[] = ['line' => $line, 'staff' => $person->name, 'date' => $day->toDateString(), 'ok' => true, 'message' => $dry ? 'Will be saved' : 'Saved'];
        }
        $bad = count(array_filter($report, fn ($x) => !$x['ok']));
        return response()->json(['dry_run' => $dry, 'saved' => $saved, 'errors' => $bad, 'total' => count($rows), 'rows' => array_slice($report, 0, 500),
            'message' => $dry ? "{$saved} of " . count($rows) . ' row(s) are ready to import' . ($bad ? ", {$bad} need fixing." : '.') : "{$saved} day(s) imported" . ($bad ? ", {$bad} skipped." : '.')]);
    }

    /** DELETE /hr/attendance/{id} — remove a wrong entry (its sessions and breaks go with it). Not once payroll for that month is released. */
    public function destroy(int $id): JsonResponse
    {
        abort_unless($this->canEdit(), 403, 'No permission to edit attendance.');
        $att = HrAttendance::where('company_id', $this->companyId())->findOrFail($id);
        $period = $att->work_date->format('Y-m');
        if (\App\Modules\Hr\Models\HrPayrollRun::where('company_id', $this->companyId())->where('period', $period)->where('status', 'released')->exists()) {
            throw ValidationException::withMessages(['attendance' => "Payroll for {$att->work_date->format('F Y')} is already released — reopen it before deleting attendance from that month."]);
        }
        \Illuminate\Support\Facades\Log::info('Attendance entry deleted', ['attendance_id' => $att->id, 'user_id' => $att->user_id, 'work_date' => $att->work_date->toDateString(), 'by' => auth()->id(), 'clock_in' => (string) $att->clock_in_at, 'clock_out' => (string) $att->clock_out_at]);
        \App\Modules\Hr\Models\HrLeaveRequest::where('company_id', $this->companyId())->where('user_id', $att->user_id)->where('status', 'approved')->where('reason', self::LEAVE_MARK)
            ->whereDate('start_date', $att->work_date)->whereDate('end_date', $att->work_date)->update(['status' => 'cancelled']);   // a leave day booked from this entry goes with it
        $att->delete();
        return response()->json(['message' => 'Attendance entry deleted.']);
    }

    /**
     * An admin edits the day's first clock-in / last clock-out. Mirror that onto the sessions:
     * the first session takes the new clock-in, the last takes the new clock-out, and a day
     * with a clock-in but no sessions (manual entry) gets one.
     */
    private function syncSessionsFromDay(HrAttendance $att): void
    {
        if (!$att->clock_in_at) {
            return;
        }
        $sessions = $att->sessions()->get();
        if ($sessions->isEmpty()) {
            HrAttendanceSession::create([
                'company_id' => $att->company_id, 'user_id' => $att->user_id, 'attendance_id' => $att->id,
                'clock_in_at' => $att->clock_in_at, 'clock_out_at' => $att->clock_out_at, 'source' => 'admin',
            ]);
            return;
        }
        $sessions->first()->update(['clock_in_at' => $att->clock_in_at]);
        if ($att->clock_out_at) {
            $sessions->last()->update(['clock_out_at' => $att->clock_out_at]);
        }
    }

    /** Recompute late / early-leave / overtime / worked minutes against the schedule. */
    private function applyScheduleMetrics(HrAttendance $att): void
    {
        $settings = HrSetting::forCompany($att->company_id);
        $profile  = HrStaffProfile::forUser($att->company_id, $att->user_id);
        $date     = \Illuminate\Support\Carbon::parse($att->work_date);
        $sched    = $this->svc->schedule($settings, $profile, $date);

        if ($att->clock_in_at) {
            $st = $this->svc->clockInStatus($att->clock_in_at, $sched['start'], $settings->early_window_minutes, $this->svc->graceFor($settings, $profile));
            $att->late_minutes = $st['late_minutes'];
            $att->clock_in_status = $st['color'];
        }
        if ($att->clock_out_at) {
            $att->early_leave_minutes = $att->clock_out_at->lt($sched['end']) ? (int) round($att->clock_out_at->diffInSeconds($sched['end']) / 60) : 0;
            $breaks = (int) $att->breaks()->whereNotNull('end_at')->sum('minutes');
            $att->overtime_minutes = $att->clock_in_at ? $this->svc->overtimeMinutes($att->clock_in_at, $att->clock_out_at, $sched, $breaks, (int) $settings->overtime_min_minutes) : 0;
            // a day that is mostly not worked is a half day / absent — not "present", and its late minutes mean nothing (in 23:00 for a 09:00 shift is not "840 late")
            if ($att->clock_in_at && in_array($att->status, ['present', 'half_day', 'absent'], true)) {
                $worked = max(0, (int) round($att->clock_in_at->diffInSeconds($att->clock_out_at) / 60) - $breaks);
                $att->status = $this->svc->dayVerdict($worked, $sched);
                if ($att->status === 'absent') { $att->late_minutes = 0; }
            }
            // overtime on a hand-made / corrected day enters the same approval flow as a live clock-out (it used to stay "none": never listed, never paid)
            if ($att->overtime_minutes > 0 && in_array($att->overtime_status, [null, 'none'], true)) { $att->overtime_status = $settings->overtime_needs_approval ? 'pending' : 'approved'; }
            elseif ($att->overtime_minutes <= 0 && $att->overtime_status === 'pending') { $att->overtime_status = 'none'; }
        }
        $att->save();
        $this->svc->recomputeTotals($att);
        $this->syncAvailabilityForToday($att);
    }

    /** An admin-entered or corrected punch for TODAY changes who may receive leads, the same as a live clock-in / out would. */
    private function syncAvailabilityForToday(HrAttendance $att): void
    {
        if (!$att->work_date->isToday()) { return; }
        $state = $att->clock_in_at && !$att->clock_out_at ? 'working' : 'off';
        if ($state === 'off' && !$att->clock_out_at) { return; }   // nothing punched: leave the availability as it is
        $this->svc->syncAvailability(HrSetting::forCompany((int) $att->company_id), (int) $att->company_id, (int) $att->user_id, $state);
    }

    // ── Missed punches: regularisation, overtime approvals, export ─────────

    /** POST /hr/attendance/regularize { work_date, clock_in_time?, clock_out_time?, reason } — ask a manager to correct a day's punches. */
    public function regularize(Request $request): JsonResponse
    {
        $d = $request->validate([
            'work_date' => 'required|date|before:today|after_or_equal:' . now()->subDays(31)->toDateString(),
            'clock_in_time' => 'nullable|date_format:H:i', 'clock_out_time' => 'nullable|date_format:H:i',
            'reason' => 'required|string|max:500',
        ], ['work_date.before' => 'Corrections are for days that are over — today you can still clock in or out.', 'work_date.after_or_equal' => 'A correction can be asked for within 31 days.']);
        if (empty($d['clock_in_time']) && empty($d['clock_out_time'])) {
            throw ValidationException::withMessages(['clock_in_time' => 'Give the clock-in time, the clock-out time, or both.']);
        }
        if (!empty($d['clock_in_time']) && !empty($d['clock_out_time']) && $d['clock_out_time'] <= $d['clock_in_time']) {
            throw ValidationException::withMessages(['clock_out_time' => 'The clock-out must be after the clock-in.']);
        }
        $cid = $this->companyId(); $uid = (int) auth()->id();
        if (HrRegularization::where('user_id', $uid)->whereDate('work_date', $d['work_date'])->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['work_date' => 'You already have a correction waiting for that day.']);
        }
        $row = HrRegularization::create(['company_id' => $cid, 'user_id' => $uid, 'work_date' => $d['work_date'], 'clock_in_time' => $d['clock_in_time'] ?? null,
            'clock_out_time' => $d['clock_out_time'] ?? null, 'reason' => $d['reason'], 'status' => 'pending']);
        $settings = HrSetting::forCompany($cid);
        $this->notifier->notify($settings->leave_request_notify_user_ids, 'hr_regularization', '🛠️ Attendance correction requested',
            auth()->user()->name . ' asked to correct ' . Carbon::parse($d['work_date'])->format('d M') . ' — needs review.', ['regularization_id' => $row->id, 'user_id' => $uid]);
        return response()->json(['data' => $row, 'message' => 'Correction requested.'], 201);
    }

    /** GET /hr/attendance/regularizations?scope=mine|team&status= */
    public function regularizations(Request $request): JsonResponse
    {
        $team = $request->query('scope') === 'team' && $this->canEdit();
        $rows = HrRegularization::where('company_id', $this->companyId())->with('user:id,name')
            ->when(!$team, fn ($q) => $q->where('user_id', auth()->id()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('work_date')->limit(300)->get();
        return response()->json(['data' => $rows]);
    }

    /** POST /hr/attendance/regularizations/{id}/review { decision, note } — approving corrects the attendance record. */
    public function reviewRegularization(Request $request, int $id): JsonResponse
    {
        abort_unless($this->canEdit(), 403, 'No permission to edit attendance.');
        $d = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:255']);
        $row = HrRegularization::where('company_id', $this->companyId())->findOrFail($id);
        if ($row->status !== 'pending') { throw ValidationException::withMessages(['decision' => "This request is already {$row->status}."]); }

        $attId = null;
        if ($d['decision'] === 'approved') {
            $date = $row->work_date->toDateString();
            $att = HrAttendance::firstOrNew(['company_id' => $row->company_id, 'user_id' => $row->user_id, 'work_date' => $date]);
            $in = $row->clock_in_time ? Carbon::parse($date . ' ' . $row->clock_in_time) : $att->clock_in_at;
            $out = $row->clock_out_time ? Carbon::parse($date . ' ' . $row->clock_out_time) : $att->clock_out_at;
            if (!$in) { throw ValidationException::withMessages(['decision' => 'There is no clock-in on that day and none was given — it cannot be corrected.']); }
            if ($out && $out->lte($in)) { throw ValidationException::withMessages(['decision' => 'The corrected clock-out would be before the clock-in.']); }
            $att->fill(['clock_in_at' => $in, 'clock_out_at' => $out, 'status' => 'present', 'source' => 'admin', 'clock_out_auto' => false,
                'note_color' => 'info', 'note_message' => 'Corrected on request: ' . $row->reason]);
            $att->save();
            $this->syncSessionsFromDay($att);
            $this->applyScheduleMetrics($att);
            $att = $att->fresh();
            if ($att->overtime_minutes > 0) {   // a corrected late finish is overtime like any other — it goes through the same approval
                $att->update(['overtime_status' => HrSetting::forCompany($this->companyId())->overtime_needs_approval ? 'pending' : 'approved']);
            }
            $attId = $att->id;
        }
        $row->update(['status' => $d['decision'], 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $d['note'] ?? null, 'attendance_id' => $attId]);
        $this->notifier->notify([(int) $row->user_id], 'hr_regularization', $d['decision'] === 'approved' ? '✅ Attendance corrected' : '❌ Correction not approved',
            'Your correction for ' . $row->work_date->format('d M') . ' was ' . $d['decision'] . (!empty($d['note']) ? ': ' . $d['note'] : '.'), ['regularization_id' => $row->id, 'action' => 'open_attendance']);   // the person's own attendance, not the manager's register
        return response()->json(['data' => $row->fresh('user:id,name')]);
    }

    /** GET /hr/attendance/overtime?status=pending|approved|rejected&month=YYYY-MM — everyone's overtime waiting for (or past) a decision. */
    public function overtimeList(Request $request): JsonResponse
    {
        abort_unless($this->canManage(), 403, 'No HR permission.');
        $status = in_array($request->query('status'), ['pending', 'approved', 'rejected'], true) ? $request->query('status') : 'pending';
        $min = max(1, (int) HrSetting::forCompany($this->companyId())->overtime_min_minutes);   // entries under the company's minimum are not overtime
        $rows = HrAttendance::where('company_id', $this->companyId())->where('overtime_minutes', '>=', $min)->where('overtime_status', $status)
            ->when(preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')), fn ($q) => $q->whereYear('work_date', substr($request->query('month'), 0, 4))->whereMonth('work_date', substr($request->query('month'), 5, 2)))
            ->with('user:id,name,department')->orderByDesc('work_date')->limit(500)
            ->get(['id', 'user_id', 'work_date', 'clock_in_at', 'clock_out_at', 'overtime_minutes', 'overtime_note', 'overtime_status']);
        return response()->json(['data' => $rows, 'total_minutes' => (int) $rows->sum('overtime_minutes')]);
    }

    /** POST /hr/attendance/overtime/bulk { ids[], decision, note } */
    public function bulkOvertime(Request $request): JsonResponse
    {
        $u = auth()->user();
        abort_unless($u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.leave.approve', 'hr.manage']), 403, 'No approval permission.');
        $d = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:255']);
        $n = HrAttendance::where('company_id', $this->companyId())->whereIn('id', $d['ids'])->where('overtime_status', 'pending')->where('overtime_minutes', '>=', max(1, (int) HrSetting::forCompany($this->companyId())->overtime_min_minutes))
            ->update(['overtime_status' => $d['decision'], 'overtime_approved_by' => auth()->id(), 'overtime_reviewed_at' => now()]);
        return response()->json(['message' => "{$n} overtime entr" . ($n === 1 ? 'y' : 'ies') . " {$d['decision']}.", 'count' => $n]);
    }

    /**
     * GET /hr/attendance/export?month=YYYY-MM[&department=][&user_id=] — the month as an Excel workbook:
     * sheet 1 a staff × day grid (P present, A absent, L leave, HD half day, WO weekly off, H holiday, ! = missed clock-out) with totals;
     * sheet 2 one row per punch day (in, out, hours, late / early / overtime).
     */
    public function export(Request $request)
    {
        abort_unless($this->canManage(), 403, 'No HR permission.');
        $cid = $this->companyId();
        $m = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month')) ? (string) $request->query('month') : now()->format('Y-m');
        $from = Carbon::createFromFormat('!Y-m', $m)->startOfMonth(); $to = $from->copy()->endOfMonth();
        $profiles = HrStaffProfile::where('company_id', $cid)->where('is_active', true)->with('user:id,name,department,joined_on,created_at')->get()
            ->filter(fn ($p) => $p->user)
            ->when($request->filled('user_id'), fn ($c) => $c->where('user_id', $request->integer('user_id')))
            ->when($request->filled('department'), fn ($c) => $c->filter(fn ($p) => $p->user->department === $request->query('department')))
            ->sortBy(fn ($p) => $p->user->name)->values();

        $rows = HrAttendance::where('company_id', $cid)->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])->whereIn('user_id', $profiles->pluck('user_id'))
            ->get()->groupBy('user_id');
        $leaves = \App\Modules\Hr\Models\HrLeaveRequest::where('company_id', $cid)->where('status', 'approved')->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get()->groupBy('user_id');

        $days = (int) $from->daysInMonth;
        $head = ['Employee', 'Department'];
        for ($d = 1; $d <= $days; $d++) { $head[] = $d . ' ' . $from->copy()->day($d)->format('D'); }
        $head = array_merge($head, ['Present', 'Absent', 'Leave', 'Half day', 'Off / holiday', 'Late days', 'Worked hrs', 'Overtime hrs (approved)', 'Missed clock-outs']);
        $grid = [$head]; $detail = [['Date', 'Employee', 'Department', 'Clock in', 'Clock out', 'Worked hrs', 'Late (min)', 'Early leave (min)', 'Overtime (min)', 'Overtime status', 'Status', 'Note']];

        foreach ($profiles as $p) {
            $uid = (int) $p->user_id; $att = ($rows[$uid] ?? collect())->keyBy(fn ($r) => $r->work_date->toDateString());
            $absent = array_flip($this->svc->absentDates($cid, $uid, $from, $to));
            $leaveDays = [];
            foreach (($leaves[$uid] ?? collect()) as $lv) { for ($x = $lv->start_date->copy(); $x->lte($lv->end_date); $x->addDay()) { $leaveDays[$x->toDateString()] = true; } }
            $line = [$p->user->name, $p->user->department]; $c = ['P' => 0, 'A' => 0, 'L' => 0, 'HD' => 0, 'O' => 0, 'late' => 0, 'miss' => 0];
            for ($d = 1; $d <= $days; $d++) {
                $date = $from->copy()->day($d); $k = $date->toDateString(); $r = $att->get($k);
                if ($r && $r->clock_in_at) {
                    $miss = $r->missing_punch; $code = ($r->status === 'half_day' ? 'HD' : 'P') . ($miss ? '!' : '');
                    $r->status === 'half_day' ? $c['HD']++ : $c['P']++; if ($r->late_minutes > 0) { $c['late']++; } if ($miss) { $c['miss']++; }
                } elseif ($r && in_array($r->status, ['on_leave', 'half_day'], true) || isset($leaveDays[$k])) {
                    $code = ($r && $r->status === 'half_day') ? 'HD' : 'L'; $code === 'HD' ? $c['HD']++ : $c['L']++;
                } elseif ($this->svc->isHoliday($cid, $date)) { $code = 'H'; $c['O']++;
                } elseif (!$this->svc->isWorkingDay($p, $date)) { $code = 'WO'; $c['O']++;
                } elseif ($date->gt(today())) { $code = '';
                } elseif (isset($absent[$k])) { $code = 'A'; $c['A']++;
                } else { $code = ''; }
                $line[] = $code;
                if ($r && $r->clock_in_at) {
                    $detail[] = [$k, $p->user->name, $p->user->department, $r->clock_in_at->format('H:i'), $r->clock_out_at?->format('H:i') ?? '', round($this->svc->workedMinutesFor($r) / 60, 2),
                        (int) $r->late_minutes, (int) $r->early_leave_minutes, (int) $r->overtime_minutes, $r->overtime_status === 'none' ? '' : $r->overtime_status, $r->status,
                        $r->missing_punch ? ($r->clock_out_auto ? 'Auto clock-out' : 'No clock-out') : ''];
                }
            }
            $mine = $att->values();
            $line = array_merge($line, [$c['P'], $c['A'], $c['L'], $c['HD'], $c['O'], $c['late'], round($this->svc->workedHours($mine), 2),
                round($mine->where('overtime_status', 'approved')->sum('overtime_minutes') / 60, 2), $c['miss']]);
            $grid[] = $line;
        }

        // totals row: people present each day (P / half day), then the sum of every summary column
        if (count($grid) > 1) {
            $body = array_slice($grid, 1);
            $total = ['Total', ''];
            for ($d = 0; $d < $days; $d++) { $total[] = count(array_filter($body, fn ($row) => str_starts_with((string) ($row[2 + $d] ?? ''), 'P') || str_starts_with((string) ($row[2 + $d] ?? ''), 'HD'))) ?: ''; }
            for ($c = 2 + $days; $c < count($head); $c++) { $total[] = round(array_sum(array_map(fn ($row) => (float) ($row[$c] ?? 0), $body)), 2); }
            $grid[] = $total;
        }

        $widths = array_merge([24, 16], array_fill(0, $days, 6), [9, 9, 8, 9, 13, 10, 11, 14, 14]);
        return \App\Support\XlsxWriter::make()
            ->sheet('Attendance ' . $m, $grid, ['widths' => $widths, 'freeze' => [1, 2], 'center' => true, 'center_from' => 2])
            ->sheet('Daily detail', $detail, ['widths' => [12, 24, 16, 10, 10, 11, 10, 14, 13, 14, 11, 16], 'freeze' => [1, 0]])
            ->download("attendance-{$m}.xlsx");
    }

    /** POST /hr/attendance/{id}/overtime — approve/reject the late-leaving / overtime. */
    public function reviewOvertime(Request $request, int $id): JsonResponse
    {
        $u = auth()->user();
        abort_unless(
            $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.leave.approve', 'hr.manage']),
            403, 'No approval permission.',
        );

        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:255']);
        $att = HrAttendance::where('company_id', $this->companyId())->findOrFail($id);

        $att->update([
            'overtime_status'      => $data['decision'],
            'overtime_approved_by' => auth()->id(),
            'overtime_reviewed_at' => now(),
            'overtime_note'        => ($data['note'] ?? null) ? ($att->overtime_note . ' | ' . $data['note']) : $att->overtime_note,
        ]);

        return response()->json(['data' => $att->fresh()]);
    }

    /** GET /hr/attendance/payroll?month=YYYY-MM — hours + earnings per staff. */
    public function payroll(Request $request): JsonResponse
    {
        abort_unless($this->canManage(), 403, 'No HR permission.');

        $month = $request->filled('month')
            ? Carbon::createFromFormat('Y-m', $request->string('month'))->startOfMonth()
            : now()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $settings = HrSetting::forCompany($this->companyId());

        $profiles = HrStaffProfile::where('company_id', $this->companyId())->with('user:id,name,department')->get();

        $rows = $profiles->map(function (HrStaffProfile $p) use ($month, $end, $settings) {
            $att = HrAttendance::where('company_id', $p->company_id)->where('user_id', $p->user_id)
                ->whereBetween('work_date', [$month, $end])->get();

            // Working days so far this month (this staff's own weekly-off / company hours), for the attendance %.
            $workingDays = 0;
            for ($d = $month->copy(); $d->lte(min($end, now()->endOfDay())); $d->addDay()) {
                if ($this->svc->isWorkingDay($p, $d)) { $workingDays++; }
            }
            $leaveDaysMap = $this->svc->approvedLeaveDays((int) $p->company_id, (int) $p->user_id, $month, $end, $p);
            $dayCounts = $this->svc->countDays($att, $leaveDaysMap);
            $presentDays = $dayCounts['present'];

            $workedHours = $this->svc->workedHours($att);
            $otHours = round($att->where('overtime_status', 'approved')->sum('overtime_minutes') / 60, 2);
            $rate = $p->hourly_rate
                ?? ($p->monthly_salary ? round($p->monthly_salary / (26 * 8), 2) : null);

            $basePay = $rate !== null ? round($workedHours * $rate, 2) : null;
            $otPay = $rate !== null ? round($otHours * $rate * $settings->overtime_multiplier, 2) : null;

            return [
                'user'          => $p->user,
                'present_days'  => $presentDays,
                'working_days'  => $workingDays,
                'attendance_pct' => $workingDays > 0 ? min(100, round($presentDays / $workingDays * 100, 1)) : null,
                'leave_days'    => $dayCounts['leave'],
                'late_days'     => $dayCounts['late'],
                'worked_hours'  => $workedHours,
                'overtime_hours' => $otHours,
                'hourly_rate'   => $rate,
                'base_pay'      => $basePay,
                'overtime_pay'  => $otPay,
                'total_pay'     => $basePay !== null ? round($basePay + ($otPay ?? 0), 2) : null,
            ];
        });

        return response()->json(['month' => $month->format('Y-m'), 'data' => $rows]);
    }
}
