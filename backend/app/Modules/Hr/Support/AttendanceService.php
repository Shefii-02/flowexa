<?php

namespace App\Modules\Hr\Support;

use App\Models\CompanyWorkingHour;
use App\Models\StaffAvailability;
use App\Modules\Hr\Models\HrAttendance;
use App\Modules\Hr\Models\HrLeaveRequest;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use Illuminate\Support\Carbon;

/**
 * Attendance business rules: schedule resolution, clock-in status colouring,
 * geofence evaluation and (optional) staff-availability syncing.
 */
class AttendanceService
{
    /**
     * Scheduled start/end datetimes for a staff member on a given date.
     * Precedence: the staff member's own duty hours → the company's per-weekday
     * working hours → the flat hr_settings office hours.
     */
    public function schedule(HrSetting $settings, HrStaffProfile $profile, Carbon $date): array
    {
        // A shift the staff member is on wins; otherwise their own duty hours, then the company's.
        $shift = $profile->shift_id ? $profile->shift : null;
        if ($shift && !$shift->is_active) { $shift = null; }
        $start = $shift?->start_time ?: $profile->duty_start;
        $end   = $shift?->end_time   ?: $profile->duty_end;

        if (!$start || !$end) {
            $wh = CompanyWorkingHour::where('company_id', $profile->company_id)
                ->where('weekday', (int) $date->dayOfWeek)->first();
            if ($wh && $wh->is_open) {
                $start = $start ?: $wh->start_time;
                $end   = $end ?: $wh->end_time;
            }
        }

        $start = $start ?: $settings->office_start;
        $end   = $end ?: $settings->office_end;

        $s = $date->copy()->setTimeFromTimeString((string) $start);
        $e = $date->copy()->setTimeFromTimeString((string) $end);
        if ($e->lte($s)) { $e->addDay(); }   // a night shift (e.g. 22:00 – 06:00) ends the next morning

        return ['start' => $s, 'end' => $e];
    }

    /** Minutes after the start that still count as only "slightly late": the staff member's shift grace, else the company's. */
    public function graceFor(HrSetting $settings, HrStaffProfile $profile): int
    {
        $shift = $profile->shift_id ? $profile->shift : null;
        return (int) (($shift && $shift->is_active && $shift->grace_minutes !== null) ? $shift->grace_minutes : $settings->grace_minutes);
    }

    /**
     * Colour + lateness for a clock-in relative to the scheduled start.
     *
     *   before (start - earlyWindow)        → info / primary   (very early)
     *   within (start - earlyWindow)…start  → success          (on time)
     *   start … start + grace               → warning          (slightly late)
     *   after  start + grace                → danger           (late)
     *
     * @return array{color: string, late_minutes: int, requires_note: bool}
     */
    public function clockInStatus(Carbon $now, Carbon $start, int $earlyWindow, int $grace): array
    {
        $lateMinutes = max(0, (int) round($start->diffInSeconds($now, false) / 60));

        if ($now->lt($start->copy()->subMinutes($earlyWindow))) {
            $color = 'info';
        } elseif ($now->lt($start)) {
            $color = 'success';
        } elseif ($now->lte($start->copy()->addMinutes($grace))) {
            $color = 'success';   // inside the grace minutes: on time — not "late", and no late minutes are recorded (a 09:05 punch on a 09:00 start with 10 min grace)
            $lateMinutes = 0;
        } else {
            $color = 'danger';
        }

        return [
            'color'         => $color,
            'late_minutes'  => $lateMinutes,
            'requires_note' => $color === 'danger',
        ];
    }

    /**
     * Evaluate a GPS position against the office geofence. Never blocks — an
     * out-of-range punch is recorded with a danger note (per product rule).
     *
     * @return array{distance: ?int, out_of_geofence: bool, note_color: ?string, note_message: ?string}
     */
    public function geofence(HrSetting $settings, HrStaffProfile $profile, ?float $lat, ?float $lng): array
    {
        $none = ['distance' => null, 'out_of_geofence' => false, 'note_color' => null, 'note_message' => null];

        if (!$settings->hasGeofence()) {
            return $none;
        }
        if (!$profile->isGps()) {
            // not a GPS-checked person: nothing is enforced, but the distance is still recorded when a location was sent (so the day shows where they punched from)
            return $lat !== null && $lng !== null ? ['distance' => Geo::meters($lat, $lng, (float) $settings->office_lat, (float) $settings->office_lng)] + $none : $none;
        }
        if ($lat === null || $lng === null) {
            return ['distance' => null, 'out_of_geofence' => true, 'note_color' => 'danger', 'note_message' => 'No GPS location provided for a GPS-based check-in.'];
        }

        $distance = Geo::meters($lat, $lng, (float) $settings->office_lat, (float) $settings->office_lng);
        $out = $distance > $settings->geofence_radius_m;

        return [
            'distance'        => $distance,
            'out_of_geofence' => $out,
            'note_color'      => $out ? 'danger' : null,
            'note_message'    => $out ? "Punched {$distance} m from the office (allowed: {$settings->geofence_radius_m} m)." : null,
        ];
    }

    /**
     * Whether `$date` is a working day for this staff member — their own `weekly_off`
     * override (if set) takes precedence over the company's per-weekday hours, which in turn
     * fall back to Mon–Fri when the company hasn't configured any. Mirrors the same precedence
     * PayrollService uses when counting a period's working days.
     */
    public function isWorkingDay(HrStaffProfile $profile, Carbon $date): bool
    {
        // a company holiday is never a working day — one rule for attendance, leave, payroll and targets
        if ($this->isHoliday((int) $profile->company_id, $date)) { return false; }

        if (is_array($profile->weekly_off) && $profile->weekly_off !== []) {
            return !in_array($date->dayOfWeek, $profile->weekly_off, true);
        }

        $openWeekdays = CompanyWorkingHour::where('company_id', $profile->company_id)
            ->where('is_open', true)->pluck('weekday')->all();

        return in_array($date->dayOfWeek, $openWeekdays ?: [1, 2, 3, 4, 5], true);
    }

    /**
     * Working days still to go in a month, TODAY INCLUDED (today can still be worked, and its target is not settled until it ends). One rule for every
     * page that talks about "days left" (My Target, the sales dashboard), so two screens can never disagree by a day. A past month has none left and a
     * future month has all of its working days left.
     */
    public function workingDaysLeft(HrStaffProfile $profile, Carbon $today, Carbon $monthStart, Carbon $monthEnd): int
    {
        $from = $today->copy()->startOfDay();
        if ($from->lt($monthStart)) { $from = $monthStart->copy()->startOfDay(); }
        $n = 0;
        for ($d = $from; $d->lte($monthEnd); $d->addDay()) {
            if ($this->isWorkingDay($profile, $d->copy())) { $n++; }
        }

        return $n;
    }

    /** Whether the company has marked the date as a holiday. */
    public function isHoliday(int $companyId, Carbon $date): bool
    {
        // one query per company and year, kept for a minute — the day loops (payroll, leave, calendars) ask about every date
        $k = $companyId . ':' . $date->year;
        if (!isset(self::$holidayCache[$k]) || self::$holidayCache[$k][0] < time()) {
            self::$holidayCache[$k] = [time() + 60, \App\Models\CompanyHoliday::where('company_id', $companyId)->whereYear('date', $date->year)->get()
                ->map(fn ($h) => $h->date->toDateString())->flip()->all()];
        }
        return isset(self::$holidayCache[$k][1][$date->toDateString()]);
    }

    /** @var array<string, array{0:int, 1:array<string,int>}> */
    private static array $holidayCache = [];

    /**
     * Closes a day nobody clocked out of: clock-out at the scheduled end (never later than now), the open session and any open break ended there,
     * marked as an automatic close so it is flagged for correction. No overtime or early-leave is invented.
     */
    public function autoClockOut(HrAttendance $att, HrSetting $settings, HrStaffProfile $profile): bool
    {
        if (!$att->clock_in_at || $att->clock_out_at) { return false; }
        $end = $this->schedule($settings, $profile, $att->work_date->copy())['end'];
        if ($end->lt($att->clock_in_at)) { $end = $att->clock_in_at->copy(); }
        if ($end->gt(now())) { return false; }
        foreach ($att->breaks()->whereNull('end_at')->get() as $b) {
            $b->update(['end_at' => $end, 'minutes' => max(0, (int) round($b->start_at->diffInSeconds($end) / 60))]);
        }
        $att->sessions()->whereNull('clock_out_at')->update(['clock_out_at' => $end]);
        $att->update(['clock_out_at' => $end, 'clock_out_auto' => true, 'overtime_minutes' => 0, 'overtime_status' => 'none', 'early_leave_minutes' => 0,
            'note_message' => trim(($att->note_message ?? '') . ' Auto clock-out at the scheduled end — no clock-out was recorded.')]);
        $this->recomputeTotals($att->fresh());
        return true;
    }



    /** The staff member's own profile, or an unsaved blank one — enough to apply the company's weekly-off rules. */
    public function profileFor(int $companyId, int $userId): HrStaffProfile
    {
        return HrStaffProfile::where('company_id', $companyId)->where('user_id', $userId)->first()
            ?? new HrStaffProfile(['company_id' => $companyId, 'user_id' => $userId]);
    }

    /** Days of leave a date range really uses: weekly offs and company holidays in between are not leave. */
    public function leaveDays(int $companyId, int $userId, Carbon $start, Carbon $end): float
    {
        $profile = $this->profileFor($companyId, $userId);
        $holidays = \App\Models\CompanyHoliday::where('company_id', $companyId)->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->pluck('date')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
        $n = 0;
        for ($d = $start->copy()->startOfDay(); $d->lte($end); $d->addDay()) {
            if ($this->isWorkingDay($profile, $d) && !in_array($d->toDateString(), $holidays, true)) { $n++; }
        }
        return (float) $n;
    }

    /**
     * Minutes worked on a day. The stored figure only exists once someone clocks out, so a day with a clock-in and no clock-out used to read 0.
     * Such a day counts from the clock-in to now (today) or to the scheduled end of that day (earlier days), less breaks — an estimate the
     * attendance screens mark as "no clock-out" so it can be corrected.
     */
    public function workedMinutesFor(HrAttendance $att, ?HrSetting $settings = null, ?HrStaffProfile $profile = null): int
    {
        if ((int) $att->worked_minutes > 0 || !$att->clock_in_at || $att->clock_out_at) { return (int) $att->worked_minutes; }
        if ($att->work_date->isToday()) { return $this->liveWorkedMinutes($att); }
        $settings ??= HrSetting::forCompany((int) $att->company_id);
        $profile ??= $this->profileFor((int) $att->company_id, (int) $att->user_id);
        $end = $this->schedule($settings, $profile, $att->work_date->copy())['end'];
        if ($end->lte($att->clock_in_at)) { return 0; }
        return max(0, (int) round($att->clock_in_at->diffInSeconds($end) / 60) - (int) $att->break_minutes);
    }

    /** Hours worked across a set of one person's attendance rows (missing clock-outs estimated as above). */
    public function workedHours(\Illuminate\Support\Collection $rows): float
    {
        // rows may come from a plain DB::table() query — turn them into attendance models so the casts (dates) apply
        $rows = $rows->map(fn ($r) => $r instanceof HrAttendance ? $r : (new HrAttendance())->newFromBuilder((array) $r));
        $first = $rows->first();
        if (!$first) { return 0.0; }
        $settings = HrSetting::forCompany((int) $first->company_id);
        $profile = $this->profileFor((int) $first->company_id, (int) $first->user_id);
        return round($rows->sum(fn ($r) => $this->workedMinutesFor($r, $settings, $profile)) / 60, 2);
    }

    /**
     * The one definition of "absent" every screen uses (payroll, the calendar, My Attendance, the staff overview):
     * a past working day — not a weekly off, not a company holiday, not before they joined — with no clock-in and no approved leave.
     * Today is never counted (the day is not over).
     */
    public function absentDays(int $companyId, int $userId, Carbon $from, Carbon $to): int
    {
        return count($this->absentDates($companyId, $userId, $from, $to));
    }

    /** @return string[] the dates counted by absentDays() */
    public function absentDates(int $companyId, int $userId, Carbon $from, Carbon $to): array
    {
        $profile = $this->profileFor($companyId, $userId);
        $user = \App\Models\User::find($userId);
        $joined = ($user?->joined_on ?? $user?->created_at)?->copy()->startOfDay();
        $start = $joined && $joined->gt($from) ? $joined : $from->copy()->startOfDay();
        $yesterday = today()->subDay();
        // today is never counted for a day with no record (it is not over) — but a day an admin explicitly marked absent counts straight away
        $stop = $to->copy()->startOfDay()->gt(today()) ? today() : $to->copy()->startOfDay();
        if ($start->gt($stop)) { return []; }

        $rows = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)->whereBetween('work_date', [$start->toDateString(), $stop->toDateString()])
            ->get(['work_date', 'status', 'clock_in_at'])->keyBy(fn ($r) => $r->work_date->toDateString());
        $holidays = \App\Models\CompanyHoliday::where('company_id', $companyId)->whereBetween('date', [$start->toDateString(), $stop->toDateString()])
            ->get()->map(fn ($h) => $h->date->toDateString())->flip();
        $onLeave = [];
        foreach (HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')
            ->whereDate('start_date', '<=', $stop)->whereDate('end_date', '>=', $start)->get() as $lv) {
            for ($d = $lv->start_date->copy(); $d->lte($lv->end_date); $d->addDay()) { $onLeave[$d->toDateString()] = true; }
        }

        $out = [];
        for ($d = $start->copy(); $d->lte($stop); $d->addDay()) {
            $k = $d->toDateString();
            if (!$this->isWorkingDay($profile, $d) || $holidays->has($k) || isset($onLeave[$k])) { continue; }
            $row = $rows->get($k);
            if ($d->gt($yesterday) && !($row && $row->status === 'absent' && !$row->clock_in_at)) { continue; }
            if ($row && ($row->clock_in_at || in_array($row->status, ['present', 'on_leave', 'half_day', 'weekly_off'], true))) { continue; }
            $out[] = $k;
        }
        return $out;
    }

    /**
     * Half-days to pay as half: days marked half_day (no clock-in needed) that are NOT already a half-day of approved leave
     * (a leave request carries its own 0.5 and is paid / deducted by its leave type).
     * @return string[] dates
     */
    public function halfDayDates(int $companyId, int $userId, Carbon $from, Carbon $to): array
    {
        $profile = $this->profileFor($companyId, $userId);
        $stop = $to->copy()->startOfDay()->gt(today()) ? today() : $to->copy()->startOfDay();
        if ($from->copy()->startOfDay()->gt($stop)) { return []; }
        $holidays = \App\Models\CompanyHoliday::where('company_id', $companyId)->whereBetween('date', [$from->toDateString(), $stop->toDateString()])->get()->map(fn ($h) => $h->date->toDateString())->flip();
        $leaves = HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')
            ->whereDate('start_date', '<=', $stop)->whereDate('end_date', '>=', $from)->get();
        $out = [];
        foreach (HrAttendance::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'half_day')->whereBetween('work_date', [$from->toDateString(), $stop->toDateString()])->get(['work_date']) as $r) {
            $d = $r->work_date->copy();
            if (!$this->isWorkingDay($profile, $d) || $holidays->has($d->toDateString())) { continue; }
            if ($leaves->contains(fn ($l) => $l->start_date->lte($d) && $l->end_date->gte($d))) { continue; }
            $out[] = $d->toDateString();
        }
        return $out;
    }

    /** "Anjali is on Sick leave on 12 Dec" when the person has approved or waiting leave covering the date (a task due then may not get done), else null. */
    public function leaveWarning(int $companyId, int $userId, Carbon $date): ?string
    {
        $lv = HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->with('leaveType:id,name')->orderBy('status')->first();
        if (!$lv) { return null; }
        $name = \App\Models\User::whereKey($userId)->value('name') ?: 'The assignee';
        return "{$name} " . ($lv->status === 'pending' ? 'has requested' : 'is on') . ' ' . ($lv->leaveType?->name ?? 'leave') . ($lv->half_day ? ' (half day)' : '') . ' on ' . $date->format('d M') . ' — this may not get done that day.';
    }

    /**
     * Days marked "on leave" in attendance that no approved leave request covers (marked before leave and attendance were linked, or by hand).
     * They have no type and no balance behind them, so payroll treats them as unpaid until an admin links them (Edit the day → pick the leave type).
     * @return string[] dates
     */
    public function unlinkedLeaveDates(int $companyId, int $userId, Carbon $from, Carbon $to): array
    {
        $rows = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'on_leave')->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])->get(['work_date']);
        if ($rows->isEmpty()) { return []; }
        $leaves = HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get();
        return $rows->filter(fn ($r) => !$leaves->contains(fn ($l) => $l->start_date->lte($r->work_date) && $l->end_date->gte($r->work_date)))
            ->map(fn ($r) => $r->work_date->toDateString())->values()->all();
    }

    /**
     * The working days an APPROVED leave covers, as date => "on_leave" | "half_day". Approved leave decides the day's status wherever attendance is shown
     * (My attendance, the register), exactly as payroll and the Leave Calendar already count it, even when the person also clocked in that day: the
     * clock-in stays on record, the day is simply a leave day. A weekly off or a holiday inside the leave is not a leave day.
     * @return array<string,string>
     */
    public function approvedLeaveDays(int $companyId, int $userId, Carbon $from, Carbon $to, ?HrStaffProfile $profile = null): array
    {
        $profile ??= $this->profileFor($companyId, $userId);
        $out = [];
        $leaves = \App\Modules\Hr\Models\HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')
            ->whereDate('start_date', '<=', $to->toDateString())->whereDate('end_date', '>=', $from->toDateString())->get();
        foreach ($leaves as $lv) {
            $start = $lv->start_date->copy()->startOfDay();
            $end = $lv->end_date->copy()->startOfDay();
            for ($d = $start->lt($from->copy()->startOfDay()) ? $from->copy()->startOfDay() : $start; $d->lte($end) && $d->lte($to); $d->addDay()) {
                if (!$this->isWorkingDay($profile, $d->copy()) || $this->isHoliday($companyId, $d)) { continue; }
                $k = $d->toDateString();
                if (($out[$k] ?? null) === 'on_leave') { continue; }   // a full day wins over a half day on the same date
                $out[$k] = $lv->half_day ? 'half_day' : 'on_leave';
            }
        }

        return $out;
    }

    /**
     * present / late / leave / half-day day counts for a set of attendance rows, with APPROVED LEAVE deciding the day: a day an approved leave covers is
     * a leave day (never present, never late), even if the person also clocked in. One rule for the dashboard card, My attendance, the admin summary and
     * payroll (whose late-day penalty must never be charged for a leave day).
     * @param \Illuminate\Support\Collection<int, \App\Modules\Hr\Models\HrAttendance> $rows
     * @param array<string,string> $leaveDays from approvedLeaveDays()
     * @return array{present:int, late:int, leave:int, half_day:int}
     */
    public function countDays($rows, array $leaveDays): array
    {
        $free = $rows->filter(fn ($r) => !isset($leaveDays[$r->work_date->toDateString()]));   // days no approved leave covers

        return [
            'present'  => $free->where('status', 'present')->count(),
            'late'     => $free->where('late_minutes', '>', 0)->count(),
            'leave'    => collect($leaveDays)->filter(fn ($v) => $v === 'on_leave')->count() + $free->where('status', 'on_leave')->count(),
            'half_day' => collect($leaveDays)->filter(fn ($v) => $v === 'half_day')->count() + $free->where('status', 'half_day')->count(),
        ];
    }

    /** Whether the staff member has an approved leave covering the date. */
    public function onApprovedLeave(int $companyId, int $userId, Carbon $date): bool
    {
        return HrLeaveRequest::where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->exists();
    }

    /**
     * Sync staff_availability from attendance state, if the company opted in.
     * $state ∈ working | on_break | off
     */
    public function syncAvailability(HrSetting $settings, int $companyId, int $userId, string $state): void
    {
        if (!$settings->auto_availability) {
            return;
        }

        $av = StaffAvailability::ensureExists($companyId, $userId);

        // staff_availability.status enum = online | away | offline | busy
        match ($state) {
            'working'  => $av->update(['is_online' => true, 'is_available' => true, 'status' => 'online', 'last_seen_at' => now()]),
            'on_break' => $av->update(['is_online' => true, 'is_available' => false, 'status' => 'busy', 'last_seen_at' => now()]),
            default    => $av->update(['is_online' => false, 'is_available' => false, 'status' => 'offline', 'last_seen_at' => now()]),
        };
    }

    /** Recompute break_minutes / worked_minutes on an attendance row. */
    /**
     * Overtime = minutes worked past the shift end, and only the part beyond a FULL shift's worked hours — so a late arrival who works
     * 7h40 of a 9h shift gets none, and a 59-minute punch after closing time gets none. Below the company's minimum it is not overtime.
     */
    public function overtimeMinutes(Carbon $in, Carbon $out, array $sched, int $breakMinutes, int $minimum): int
    {
        $otFrom = $in->gt($sched['end']) ? $in : $sched['end'];
        $pastEnd = $out->gt($otFrom) ? (int) round($otFrom->diffInSeconds($out) / 60) : 0;
        $worked = max(0, (int) round($in->diffInSeconds($out) / 60) - $breakMinutes);
        $shift = (int) round($sched['start']->diffInSeconds($sched['end']) / 60);
        $ot = max(0, min($pastEnd, $worked - $shift));
        return $ot < $minimum ? 0 : $ot;
    }

    /** What a finished day counts as: a full day's presence, a half day, or absent (less than a quarter of the shift worked). */
    public function dayVerdict(int $workedMinutes, array $sched): string
    {
        $shift = max(1, (int) round($sched['start']->diffInSeconds($sched['end']) / 60));
        return $workedMinutes >= $shift * 0.5 ? 'present' : ($workedMinutes >= $shift * 0.25 ? 'half_day' : 'absent');
    }

    public function recomputeTotals(HrAttendance $att): void
    {
        $breakMinutes = (int) $att->breaks()->whereNotNull('end_at')->sum('minutes');

        $worked = max(0, $this->closedSessionMinutes($att) - $breakMinutes);

        $att->update(['break_minutes' => $breakMinutes, 'worked_minutes' => $worked]);
    }

    /** Whole minutes across every completed clock-in/out session (falls back to the day's own punches for sessionless legacy/manual rows). */
    private function closedSessionMinutes(HrAttendance $att): int
    {
        $sessions = $att->sessions()->get();
        if ($sessions->isEmpty()) {
            return ($att->clock_in_at && $att->clock_out_at)
                ? (int) round($att->clock_in_at->diffInSeconds($att->clock_out_at) / 60) : 0;
        }

        return (int) round($sessions->filter(fn ($s) => $s->clock_out_at)
            ->sum(fn ($s) => $s->clock_in_at->diffInSeconds($s->clock_out_at)) / 60);
    }

    /**
     * Minutes worked so far today, live — unlike `worked_minutes` (only stored at clock-out),
     * this counts up to now (or to clock-out if already punched out) minus completed breaks
     * and any break currently in progress. Used by the dashboard "worked today" tile while
     * a staff member is still clocked in.
     */
    public function liveWorkedMinutes(HrAttendance $att): int
    {
        if (!$att->clock_in_at) {
            return 0;
        }
        $sessions = $att->sessions()->get();
        $total = $sessions->isEmpty()
            ? $att->clock_in_at->diffInSeconds($att->clock_out_at ?: now())
            : $sessions->sum(fn ($s) => $s->clock_in_at->diffInSeconds($s->clock_out_at ?: now()));
        $completedBreaks = (int) $att->breaks()->whereNotNull('end_at')->sum('minutes');
        $openBreak = $att->openBreak();
        $openBreakMinutes = $openBreak ? max(0, (int) round($openBreak->start_at->diffInSeconds(now()) / 60)) : 0;

        return max(0, (int) round($total / 60) - $completedBreaks - $openBreakMinutes);
    }

    /**
     * Consecutive calendar days (ending today, or yesterday if today has no attendance yet)
     * with a "present" attendance row. Powers the dashboard's day-streak tile.
     */
    public function dayStreak(int $companyId, int $userId): int
    {
        $presentDates = HrAttendance::where('company_id', $companyId)->where('user_id', $userId)
            ->where('status', 'present')
            ->orderByDesc('work_date')
            ->limit(400)
            ->pluck('work_date')
            ->map(fn ($d) => $d->toDateString())
            ->flip();

        $cursor = today();
        if (!$presentDates->has($cursor->toDateString())) {
            $cursor = $cursor->copy()->subDay();
        }

        $streak = 0;
        while ($presentDates->has($cursor->toDateString())) {
            $streak++;
            $cursor->subDay();
        }

        return $streak;
    }
}
