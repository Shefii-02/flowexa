<?php

namespace App\Modules\Hr\Models;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrSetting extends Model
{
    protected $table = 'hr_settings';

    protected $fillable = [
        'company_id', 'office_lat', 'office_lng', 'geofence_radius_m', 'geofence_mandatory',
        'office_start', 'office_end', 'early_window_minutes', 'grace_minutes',
        'clock_out_early_window_minutes', 'clock_out_grace_minutes',
        'require_late_note', 'late_note_mode', 'require_early_leave_note', 'overtime_needs_approval',
        'overtime_multiplier', 'post_payroll_to_accounts', 'auto_clock_out_enabled', 'auto_clock_out_after_minutes', 'auto_handover_on_leave', 'overtime_min_minutes', 'payday_dom', 'probation_months', 'late_penalty_amount', 'payroll_working_days', 'deduct_unpaid_leave', 'deduct_absent_days', 'auto_availability', 'leave_auto_approve', 'reopen_auto_approve', 'timezone',
        'selfie_required_clock_in', 'selfie_required_clock_out',
        'selfie_required_break_start', 'selfie_required_break_end', 'selfie_storage', 'attendance_sheet_enabled', 'attendance_sheet_id', 'attendance_sheet_url',
        'late_clockin_notify_user_ids', 'late_clockout_notify_user_ids',
        'break_overrun_notify_user_ids', 'leave_request_notify_user_ids',
        'day_start_screen_enabled', 'day_start_sections', 'day_start_message',
        'clockin_gate_web', 'clockin_gate_app', 'wfh_days_per_month',
    ];

    protected $casts = [
        'day_start_screen_enabled' => 'boolean',
        'clockin_gate_web' => 'boolean',
        'wfh_days_per_month' => 'integer',
        'clockin_gate_app' => 'boolean',
        'day_start_sections' => 'array',
        'post_payroll_to_accounts' => 'boolean',
        'auto_clock_out_enabled' => 'boolean',
        'auto_handover_on_leave' => 'boolean',
        'office_lat'              => 'float',
        'office_lng'              => 'float',
        'geofence_radius_m'       => 'integer',
        'geofence_mandatory'      => 'boolean',
        'attendance_sheet_enabled' => 'boolean',
        'early_window_minutes'    => 'integer',
        'grace_minutes'           => 'integer',
        'clock_out_early_window_minutes' => 'integer',
        'clock_out_grace_minutes'        => 'integer',
        'require_late_note'       => 'boolean',
        'require_early_leave_note' => 'boolean',
        'overtime_needs_approval' => 'boolean',
        'overtime_multiplier'     => 'float',
        'late_penalty_amount'     => 'float',
        'payroll_working_days'    => 'integer',
        'deduct_unpaid_leave'     => 'boolean',
        'deduct_absent_days'      => 'boolean',
        'auto_availability'       => 'boolean',
        'leave_auto_approve'      => 'boolean',
        'reopen_auto_approve'     => 'boolean',
        'selfie_required_clock_in'    => 'boolean',
        'selfie_required_clock_out'   => 'boolean',
        'selfie_required_break_start' => 'boolean',
        'selfie_required_break_end'   => 'boolean',
        'late_clockin_notify_user_ids'   => 'array',
        'late_clockout_notify_user_ids'  => 'array',
        'break_overrun_notify_user_ids'  => 'array',
        'leave_request_notify_user_ids'  => 'array',
    ];

    public const LATE_NOTE_MODES = ['required', 'optional', 'off'];

    /** Keep the legacy boolean and the new mode in step, whichever one a client saves. */
    protected static function booted(): void
    {
        static::saving(function (self $s) {
            if ($s->isDirty('late_note_mode') && in_array($s->late_note_mode, self::LATE_NOTE_MODES, true)) {
                $s->require_late_note = $s->late_note_mode === 'required';
            } elseif ($s->isDirty('require_late_note')) {
                $s->late_note_mode = $s->require_late_note ? 'required' : ($s->late_note_mode === 'optional' ? 'optional' : 'off');
            }
        });
    }

    /** required | optional | off — what to do when a staff member clocks in late. */
    public function lateNoteMode(): string
    {
        return in_array($this->late_note_mode, self::LATE_NOTE_MODES, true) ? $this->late_note_mode : ($this->require_late_note ? 'required' : 'off');
    }

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }

    public static function forCompany(int $companyId): self
    {
        return static::firstOrCreate(['company_id' => $companyId]);
    }

    public function hasGeofence(): bool
    {
        return $this->office_lat !== null && $this->office_lng !== null;
    }
}
