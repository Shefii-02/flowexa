<?php

namespace App\Services\LeadAssignment;

use App\Modules\Hr\Models\HrAttendance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns a "who may receive leads" choice into the list of user ids the engine may pick from.
 *
 *   all              every eligible employee                         → null (no restriction)
 *   online           everyone clocked in right now (HR attendance)   → their ids
 *   selected         the chosen employees                            → those ids
 *   selected_online  the chosen employees who are clocked in         → the overlap
 *   selected_any     the chosen employees, online or not             → those ids (attendance is not asked)
 *
 * Whether the person is online / available is checked for every scope EXCEPT `all` and `selected_any` (see ignoresAvailability()).
 *
 * "Clocked in" = today's attendance row has a clock-in, no clock-out yet, and no break in progress.
 * An empty result is returned as [NOBODY], never as [] — an empty pool means "no restriction" to the engine.
 */
class StaffPoolResolver
{
    public const SCOPES = ['all', 'online', 'selected', 'selected_online', 'selected_any'];
    /** Scopes that name the staff by hand. */
    public const SELECTED_SCOPES = ['selected', 'selected_online', 'selected_any'];
    /** Scopes that hand a lead out without asking whether the person is online / away / clocked in (capacity still applies). */
    public const IGNORES_AVAILABILITY = ['all', 'selected_any'];
    public const NOBODY = -1;

    /** Scopes that depend on HR attendance. */
    public const ATTENDANCE_SCOPES = ['online', 'selected_online'];

    /** Is the HR section (attendance) available to this company — in its plan, and installed? */
    public function attendanceAvailable(int $companyId): bool
    {
        // asked up to three times per assigned lead — remember the answer for a minute (a plan change shows up on the next minute)
        $hit = self::$hrMemo[$companyId] ?? null;
        if ($hit && time() - $hit[0] < 60) {
            return $hit[1];
        }
        $ok = false;
        if (Schema::hasTable('hr_attendance')) {
            $company = \App\Models\Company::find($companyId);
            $ok = $company ? \App\Support\Entitlements::has($company, 'hr') : false;
        }
        self::$hrMemo[$companyId] = [time(), $ok];
        return $ok;
    }

    /** @var array<int,array{0:int,1:bool}> */
    private static array $hrMemo = [];

    public static function forgetMemo(): void { self::$hrMemo = []; self::$gateMemo = []; }

    /**
     * "Attendance controls lead-assignment availability" is on (HR → Office Details) and HR is in the plan: then a person only receives leads
     * while clocked in (and not on a break / leave). Memoised for a minute like attendanceAvailable().
     */
    public function attendanceGated(int $companyId): bool
    {
        $hit = self::$gateMemo[$companyId] ?? null;
        if ($hit && time() - $hit[0] < 60) { return $hit[1]; }
        $on = false;
        try {
            $on = $this->attendanceAvailable($companyId) && Schema::hasTable('hr_settings')
                && DB::table('hr_settings')->where('company_id', $companyId)->where('auto_availability', true)->exists();
        } catch (\Throwable) {}
        self::$gateMemo[$companyId] = [time(), $on];
        return $on;
    }

    /** @var array<int,array{0:int,1:bool}> */
    private static array $gateMemo = [];

    /**
     * Narrows a pool (null = everyone) to the people clocked in right now when attendance controls availability. `selected_any` ("online or not")
     * and a pool an admin picked for one click are the admin's explicit choice and are left alone by the callers.
     * @param int[]|null $pool @return int[]|null
     */
    public function gate(int $companyId, ?array $pool): ?array
    {
        if (! $this->attendanceGated($companyId)) { return $pool; }
        $online = $this->onlineIds($companyId);
        $this->healFromAttendance($companyId, $online);
        $narrowed = $pool === null ? $online : array_values(array_intersect($pool, $online));
        return $narrowed ?: [self::NOBODY];
    }

    public function ignoresAvailability(?string $scope): bool
    {
        return in_array($scope, self::IGNORES_AVAILABILITY, true);
    }

    /** True when this scope relies on attendance but HR is not available — the engine then falls back to round robin over everyone. */
    public function fallsBackToEveryone(int $companyId, ?string $scope): bool
    {
        return in_array($scope, self::ATTENDANCE_SCOPES, true) && !$this->attendanceAvailable($companyId);
    }

    /** @return int[]|null null = any eligible employee */
    public function resolve(int $companyId, ?string $scope, ?array $staffIds): ?array
    {
        $scope = in_array($scope, self::SCOPES, true) ? $scope : 'all';
        if ($this->fallsBackToEveryone($companyId, $scope)) {
            // HR is not available, so nobody can be "online": attendance-based choices become "all staff" / "the selected staff"
            $scope = $scope === 'online' ? 'all' : 'selected';
        }
        $selected = array_values(array_unique(array_map('intval', $staffIds ?? [])));

        $pool = match ($scope) {
            'all'             => null,
            'online'          => $this->healed($companyId),
            'selected'        => $selected,
            'selected_online' => array_values(array_intersect($selected, $this->healed($companyId))),
            'selected_any'    => $selected,
        };

        if ($pool === null) {
            return null;
        }
        return $pool ?: [self::NOBODY];
    }

    private function healed(int $companyId): array
    {
        $ids = $this->onlineIds($companyId);
        $this->healFromAttendance($companyId, $ids);
        return $ids;
    }

    /**
     * Attendance is the truth for "is this person here": someone clocked in right now whose availability row still says offline (they clocked in
     * before the row existed, or before auto-availability was switched on — the row is only synced at the moment of a punch) is put back online.
     * Only offline rows are touched: "away" / "busy" are deliberate states, and a person on a break is not in $online.
     * @param int[] $online
     */
    public function healFromAttendance(int $companyId, array $online): void
    {
        if (!$online) { return; }
        try {
            foreach ($online as $id) { \App\Models\StaffAvailability::ensureExists($companyId, (int) $id); }
            \App\Models\StaffAvailability::where('company_id', $companyId)->whereIn('staff_id', $online)->where('status', 'offline')
                ->update(['status' => 'online', 'is_online' => true, 'is_available' => true, 'last_seen_at' => now()]);
        } catch (\Throwable) {}
    }

    /** Employees who are on the clock right now. @return int[] */
    public function onlineIds(int $companyId): array
    {
        if (!Schema::hasTable('hr_attendance')) {
            return [];
        }
        $q = DB::table('hr_attendance')
            ->where('company_id', $companyId)
            ->whereDate('work_date', now()->toDateString())
            ->whereNotNull('clock_in_at')
            ->whereNull('clock_out_at');

        if (Schema::hasTable('hr_break_sessions')) {
            $q->whereNotExists(fn ($b) => $b->select(DB::raw(1))->from('hr_break_sessions')
                ->whereColumn('hr_break_sessions.attendance_id', 'hr_attendance.id')->whereNull('hr_break_sessions.end_at'));
        }

        return $q->pluck('user_id')->map(fn ($i) => (int) $i)->all();
    }
}
