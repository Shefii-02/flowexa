<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\HrBreakType;
use App\Modules\Hr\Models\HrLeaveType;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\AttendancePhotoStorage;
use App\Modules\Hr\Support\AttendanceSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HrConfigController extends Controller
{
    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function guard(): void
    {
        $u = auth()->user();
        abort_unless(
            $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['hr.manage', 'staff.manage']),
            403, 'No HR management permission.',
        );
    }

    // ── Settings ───────────────────────────────────────────────────────────

    public function showSettings(): JsonResponse
    {
        $company = auth()->user()->company;
        return response()->json([
            'data'    => HrSetting::forCompany($this->companyId()),
            // what the "Selfie storage" choice can use for this company — the screen greys out Drive with the reason
            'storage' => app(AttendancePhotoStorage::class)->options($company) + ['google_sheet' => app(AttendanceSheet::class)->options($company)],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->guard();
        $data = $request->validate([
            'office_lat'              => 'nullable|numeric|between:-90,90',
            'office_lng'              => 'nullable|numeric|between:-180,180',
            'geofence_radius_m'       => 'nullable|integer|min:20|max:5000',
            'geofence_mandatory'      => 'boolean',
            'office_start'            => 'nullable|date_format:H:i,H:i:s',   // the loaded settings come back as "09:00:00" — saving them back must work
            'office_end'              => 'nullable|date_format:H:i,H:i:s',
            'early_window_minutes'    => 'nullable|integer|min:0|max:120',
            'grace_minutes'           => 'nullable|integer|min:0|max:120',
            'clock_out_early_window_minutes' => 'nullable|integer|min:0|max:120',
            'clock_out_grace_minutes'        => 'nullable|integer|min:0|max:120',
            'require_late_note'       => 'boolean',
            'late_note_mode'          => 'nullable|in:required,optional,off',
            'require_early_leave_note' => 'boolean',
            'overtime_needs_approval' => 'boolean',
            'overtime_multiplier'     => 'nullable|numeric|min:1|max:5',
            // these four were missing, so they were silently dropped on save (the form said "saved" and the value went back to 0)
            'late_penalty_amount'     => 'nullable|numeric|min:0|max:100000',
            'payroll_working_days'    => 'nullable|integer|min:1|max:31',
            'deduct_unpaid_leave'     => 'boolean',
            'deduct_absent_days'      => 'boolean',
            'post_payroll_to_accounts' => 'boolean',
            'auto_clock_out_enabled'  => 'boolean',
            'auto_handover_on_leave'  => 'boolean',
            'overtime_min_minutes'    => 'nullable|integer|min:0|max:480',
            'payday_dom'              => 'nullable|integer|min:1|max:31',
            'probation_months'        => 'nullable|integer|min:0|max:24',
            'auto_clock_out_after_minutes' => 'nullable|integer|min:15|max:720',
            'auto_availability'       => 'boolean',
            'leave_auto_approve'      => 'boolean',
            'reopen_auto_approve'     => 'boolean',
            'timezone'                => 'nullable|string|max:64',
            'selfie_required_clock_in'    => 'boolean',
            'selfie_required_clock_out'   => 'boolean',
            'selfie_required_break_start' => 'boolean',
            'selfie_required_break_end'   => 'boolean',
            'selfie_storage'              => 'nullable|in:media_library,google_drive',
            'wfh_days_per_month'          => 'nullable|integer|min:0|max:31',   // null = no limit, 0 = work from home is not offered
            'clockin_gate_web'            => 'boolean',
            'clockin_gate_app'            => 'boolean',
            'day_start_screen_enabled'    => 'boolean',
            'day_start_sections'          => 'nullable|array',
            'day_start_sections.*'        => 'string|in:' . implode(',', \App\Modules\Hr\Support\DayStartScreen::SECTIONS),
            'day_start_message'           => 'nullable|string|max:500',
            'attendance_sheet_enabled'    => 'boolean',
            'late_clockin_notify_user_ids'   => 'nullable|array',
            'late_clockin_notify_user_ids.*' => 'integer',
            'late_clockout_notify_user_ids'  => 'nullable|array',
            'late_clockout_notify_user_ids.*' => 'integer',
            'break_overrun_notify_user_ids'  => 'nullable|array',
            'break_overrun_notify_user_ids.*' => 'integer',
            'leave_request_notify_user_ids'  => 'nullable|array',
            'leave_request_notify_user_ids.*' => 'integer',
        ]);

        // Google Drive can only be chosen when the plan includes it AND a Google account is connected — say which one is missing.
        if (($data['selfie_storage'] ?? null) === 'google_drive') {
            $drive = app(AttendancePhotoStorage::class)->options(auth()->user()->company)['google_drive'];
            if (!$drive['available']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['selfie_storage' => $drive['reason']]);
            }
        }
        if (array_key_exists('selfie_storage', $data) && $data['selfie_storage'] === null) { unset($data['selfie_storage']); }

        // Also keep attendance in a Google Sheet: needs Google Sheets in the plan + a connected account. The sheet is created right away so its link can be shown.
        $sheetIntegration = null;
        if (!empty($data['attendance_sheet_enabled'])) {
            $opt = app(AttendanceSheet::class)->options(auth()->user()->company);
            if (!$opt['available']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['attendance_sheet_enabled' => $opt['reason']]);
            }
            $sheetIntegration = \App\Models\GoogleIntegration::where('company_id', $this->companyId())->where('is_active', true)->first();
        }

        foreach (['office_start', 'office_end'] as $k) { if (!empty($data[$k])) { $data[$k] = substr($data[$k], 0, 5); } }   // one stored form: HH:MM
        $settings = HrSetting::forCompany($this->companyId());
        $wasAuto = (bool) $settings->auto_clock_out_enabled;
        $settings->update($data);
        // a minimum overtime that is raised also clears what is already waiting under it (it was filling the approval queue with 5-minute entries)
        if ((int) ($data['overtime_min_minutes'] ?? 0) > 0) {
            \App\Modules\Hr\Models\HrAttendance::where('company_id', $this->companyId())->where('overtime_status', 'pending')->where('overtime_minutes', '<', (int) $data['overtime_min_minutes'])->update(['overtime_status' => 'none']);
        }
        // just switched on: close the days still open from before right away instead of waiting for the next 15-minute run
        if (!$wasAuto && $settings->fresh()->auto_clock_out_enabled) { try { \Illuminate\Support\Facades\Artisan::call('attendance:auto-clock-out'); } catch (\Throwable) {} }
        if ($sheetIntegration) {
            try { app(AttendanceSheet::class)->ensureSheet($settings->fresh(), $sheetIntegration); }
            catch (\Throwable $e) {
                $settings->update(['attendance_sheet_enabled' => false]);
                throw \Illuminate\Validation\ValidationException::withMessages(['attendance_sheet_enabled' => 'Could not create the Google Sheet: ' . $e->getMessage()]);
            }
        }

        return response()->json(['data' => $settings->fresh()]);
    }

    // ── Shifts ────────────────────────────────────────────────────────────

    public function shifts(): JsonResponse
    {
        $cid = $this->companyId();
        $counts = HrStaffProfile::where('company_id', $cid)->whereNotNull('shift_id')->selectRaw('shift_id, COUNT(*) c')->groupBy('shift_id')->pluck('c', 'shift_id');
        $rows = \App\Modules\Hr\Models\HrShift::where('company_id', $cid)->orderBy('start_time')->orderBy('name')->get()
            ->map(fn ($s) => $s->toArray() + ['staff_count' => (int) ($counts[$s->id] ?? 0)]);

        return response()->json(['data' => $rows]);
    }

    public function storeShift(Request $request): JsonResponse
    {
        $this->guard();
        $data = $this->validateShift($request);
        $data['company_id'] = $this->companyId();

        return response()->json(['data' => \App\Modules\Hr\Models\HrShift::create($data)], 201);
    }

    public function updateShift(Request $request, int $id): JsonResponse
    {
        $this->guard();
        $s = \App\Modules\Hr\Models\HrShift::where('company_id', $this->companyId())->findOrFail($id);
        $s->update($this->validateShift($request, true, $s->id));

        return response()->json(['data' => $s->fresh()]);
    }

    public function destroyShift(int $id): JsonResponse
    {
        $this->guard();
        \App\Modules\Hr\Models\HrShift::where('company_id', $this->companyId())->findOrFail($id)->delete();   // staff on it fall back to their own / company hours

        return response()->json(['message' => 'Deleted.']);
    }

    private function validateShift(Request $request, bool $isUpdate = false, ?int $ignoreId = null): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        return $request->validate([
            'name'          => [$req, 'string', 'max:60', $this->uniqueName('hr_shifts', $ignoreId)],
            'start_time'    => [$req, 'date_format:H:i,H:i:s'],
            'end_time'      => [$req, 'date_format:H:i,H:i:s'],
            'grace_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'color'         => ['nullable', 'string', 'max:9'],
            'is_active'     => ['boolean'],
        ]);
    }

    // ── Break types ───────────────────────────────────────────────────────

    public function breakTypes(): JsonResponse
    {
        return response()->json(['data' => HrBreakType::where('company_id', $this->companyId())
            ->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function storeBreakType(Request $request): JsonResponse
    {
        $this->guard();
        $data = $this->validateBreakType($request);
        $data['company_id'] = $this->companyId();

        return response()->json(['data' => HrBreakType::create($data)], 201);
    }

    public function updateBreakType(Request $request, int $id): JsonResponse
    {
        $this->guard();
        $bt = HrBreakType::where('company_id', $this->companyId())->findOrFail($id);
        $bt->update($this->validateBreakType($request, true, $bt->id));

        return response()->json(['data' => $bt->fresh()]);
    }

    public function destroyBreakType(int $id): JsonResponse
    {
        $this->guard();
        HrBreakType::where('company_id', $this->companyId())->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function validateBreakType(Request $request, bool $isUpdate = false, ?int $ignoreId = null): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        $data = $request->validate([
            'name'         => [$req, 'string', 'max:60', $this->uniqueName('hr_break_types', $ignoreId)],
            'max_minutes'  => ['nullable', 'integer', 'min:1', 'max:480'],
            'daily_limit'  => ['nullable', 'integer', 'min:1', 'max:20'],
            'is_paid'      => ['boolean'],
            'requires_gps' => ['boolean'],
            'sort_order'   => ['integer'],
            'is_active'    => ['boolean'],
        ]);

        // A day only has so many minutes: the break allowance (minutes × times) must fit in a shift.
        $minutes = $data['max_minutes'] ?? $request->input('max_minutes');
        $perDay  = $data['daily_limit'] ?? $request->input('daily_limit');
        if ($minutes && $perDay && $minutes * $perDay > 480) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'daily_limit' => "{$perDay} breaks × {$minutes} min is " . ($minutes * $perDay) . ' min — more than an 8-hour day allows.',
            ]);
        }

        return $data;
    }

    private function uniqueName(string $table, ?int $ignoreId): \Illuminate\Validation\Rules\Unique
    {
        return \Illuminate\Validation\Rule::unique($table, 'name')
            ->where('company_id', $this->companyId())
            ->ignore($ignoreId);
    }

    // ── Leave types ───────────────────────────────────────────────────────

    public function leaveTypes(): JsonResponse
    {
        return response()->json(['data' => HrLeaveType::where('company_id', $this->companyId())
            ->orderBy('sort_order')->orderBy('name')->get()]);
    }

    public function storeLeaveType(Request $request): JsonResponse
    {
        $this->guard();
        $data = $this->validateLeaveType($request);
        $data['company_id'] = $this->companyId();

        return response()->json(['data' => HrLeaveType::create($data)], 201);
    }

    public function updateLeaveType(Request $request, int $id): JsonResponse
    {
        $this->guard();
        $lt = HrLeaveType::where('company_id', $this->companyId())->findOrFail($id);
        $lt->update($this->validateLeaveType($request, true, $lt->id));

        return response()->json(['data' => $lt->fresh()]);
    }

    public function destroyLeaveType(int $id): JsonResponse
    {
        $this->guard();
        HrLeaveType::where('company_id', $this->companyId())->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function validateLeaveType(Request $request, bool $isUpdate = false, ?int $ignoreId = null): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        $data = $request->validate([
            'name'              => [$req, 'string', 'max:60', $this->uniqueName('hr_leave_types', $ignoreId)],
            'is_paid'           => ['boolean'],
            'max_days_per_year' => ['nullable', 'integer', 'min:1', 'max:365'],
            'accrual'           => ['nullable', 'in:yearly,monthly'],
            'carry_forward_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'prorate_joiners'   => ['boolean'],
            'eligible_gender'   => ['nullable', 'in:male,female'],
            'encashable'        => ['boolean'],
            'comp_off_valid_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'requires_approval' => ['boolean'],
            'color'             => ['nullable', 'in:danger,warning,success,info,primary'],
            'sort_order'        => ['integer'],
            'is_active'         => ['boolean'],
        ]);
        // these columns are not nullable — a blank form field means "the default", not null
        if (array_key_exists('accrual', $data) && $data['accrual'] === null) { unset($data['accrual']); }
        foreach (['carry_forward_days', 'comp_off_valid_days'] as $k) { if (array_key_exists($k, $data) && $data[$k] === null) { unset($data[$k]); } }
        return $data;
    }

    // ── Per-staff attendance profiles ─────────────────────────────────────

    public function staffProfiles(): JsonResponse
    {
        $this->guard();

        $scope = auth()->user()->hrScopeIds();   // "my team only" managers see their own people (and their salaries) only
        $profiles = HrStaffProfile::where('company_id', $this->companyId())->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope))
            ->with('user:id,name,email,department,avatar,is_active')->get()->keyBy('user_id');

        // include staff who don't have a profile row yet
        $staff = \App\Models\User::where('company_id', $this->companyId())->when($scope !== null, fn ($q) => $q->whereIn('id', $scope))
            ->get(['id', 'name', 'email', 'department', 'avatar', 'is_active']);

        $rows = $staff->map(function ($u) use ($profiles) {
            $p = $profiles->get($u->id);
            return [
                'user'            => $u,
                'attendance_type' => $p?->attendance_type ?? 'manual',
                'work_mode'       => $p?->work_mode ?? 'wfo',
                'duty_start'      => $p?->duty_start,
                'duty_end'        => $p?->duty_end,
                'shift_id'        => $p?->shift_id,
                'weekly_off'      => $p?->weekly_off ?? [],
                'monthly_salary'  => $p?->monthly_salary,
                'hourly_rate'     => $p?->hourly_rate,
                'monthly_target'  => $p?->monthly_target,
                'is_active'       => $p?->is_active ?? true,
            ];
        });

        return response()->json(['data' => $rows]);
    }

    public function updateStaffProfile(Request $request, int $userId): JsonResponse
    {
        $this->guard();

        $data = $request->validate([
            'attendance_type' => ['nullable', 'in:gps,manual'],
            'work_mode'       => ['nullable', 'in:wfo,wfh,hybrid'],
            'duty_start'      => ['nullable', 'date_format:H:i,H:i:s'],
            'duty_end'        => ['nullable', 'date_format:H:i,H:i:s'],
            'shift_id'        => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('hr_shifts', 'id')->where('company_id', $this->companyId())],
            'weekly_off'      => ['nullable', 'array'],
            'weekly_off.*'    => ['integer', 'between:0,6'],
            'monthly_salary'  => ['nullable', 'numeric', 'min:0'],
            'hourly_rate'     => ['nullable', 'numeric', 'min:0'],
            'monthly_target'  => ['nullable', 'numeric', 'min:0'],
            'is_active'       => ['boolean'],
        ]);

        \App\Models\User::where('company_id', $this->companyId())->findOrFail($userId);

        $profile = HrStaffProfile::forUser($this->companyId(), $userId);
        $comp = app(\App\Modules\Hr\Support\StaffCompensation::class);
        // Salary and target edits go through the compensation service so they are logged (salary history) and month-aware.
        if (array_key_exists('monthly_salary', $data) || array_key_exists('hourly_rate', $data)) {
            $comp->setSalary($this->companyId(), $userId,
                array_key_exists('monthly_salary', $data) ? ($data['monthly_salary'] !== null ? (float) $data['monthly_salary'] : null) : $profile->monthly_salary,
                array_key_exists('hourly_rate', $data) ? ($data['hourly_rate'] !== null ? (float) $data['hourly_rate'] : null) : $profile->hourly_rate,
                null, auth()->id(), 'Changed in HR Staff Setup', 'setup');
        }
        if (array_key_exists('monthly_target', $data)) {
            $comp->setMonthlyTarget($this->companyId(), $userId, null, (float) ($data['monthly_target'] ?? 0));
        }
        unset($data['monthly_salary'], $data['hourly_rate'], $data['monthly_target']);
        $profile = $profile->fresh();
        if ($data) { $profile->update($data); }

        return response()->json(['data' => $profile->fresh()]);
    }
}
