<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HrAttendance extends Model
{
    protected $table = 'hr_attendance';

    protected $fillable = [
        'clockin_prompt_dismissed_for',
        'company_id', 'user_id', 'work_date', 'is_test',
        'clock_in_at', 'clock_out_at',
        'clock_in_lat', 'clock_in_lng', 'clock_out_lat', 'clock_out_lng',
        'clock_in_distance_m', 'clock_out_distance_m', 'clock_in_out_of_geofence',
        'clock_in_photo_url', 'clock_out_photo_url',
        'clock_in_radius_reason', 'clock_out_radius_reason',
        'clock_in_status', 'work_mode', 'source',
        'late_minutes', 'early_leave_minutes', 'overtime_minutes', 'break_minutes', 'worked_minutes',
        'late_note', 'early_leave_note', 'overtime_note', 'overtime_status',
        'overtime_approved_by', 'overtime_reviewed_at',
        'reopen_status', 'reopen_reason', 'reopen_requested_at',
        'reopen_reviewed_by', 'reopen_reviewed_at',
        'status', 'note_color', 'note_message', 'clock_out_auto',
    ];

    protected $appends = ['missing_punch'];

    protected $casts = [
        'work_date'                => 'date:Y-m-d',
        'clock_in_at'              => 'datetime',
        'clock_out_at'             => 'datetime',
        'clockin_prompt_dismissed_for' => 'datetime',
        'overtime_reviewed_at'     => 'datetime',
        'reopen_requested_at'      => 'datetime',
        'reopen_reviewed_at'       => 'datetime',
        'clock_in_out_of_geofence' => 'boolean',
        'clock_out_auto'           => 'boolean',
        'clock_in_lat'  => 'float', 'clock_in_lng'  => 'float',
        'clock_out_lat' => 'float', 'clock_out_lng' => 'float',
        'late_minutes' => 'integer', 'early_leave_minutes' => 'integer',
        'overtime_minutes' => 'integer', 'break_minutes' => 'integer', 'worked_minutes' => 'integer',
    ];

    /** A day with a clock-in but no clock-out once the day is over — or one the system had to close itself. Needs a correction. */
    public function getMissingPunchAttribute(): bool
    {
        if ($this->clock_out_auto) { return true; }
        return (bool) ($this->clock_in_at && !$this->clock_out_at && $this->work_date && $this->work_date->lt(today()));
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function breaks(): HasMany { return $this->hasMany(HrBreakSession::class, 'attendance_id'); }

    public function sessions(): HasMany { return $this->hasMany(HrAttendanceSession::class, 'attendance_id')->orderBy('clock_in_at'); }

    /** The clock-in with no clock-out yet, if the staff member is currently on the clock. */
    public function openSession(): ?HrAttendanceSession
    {
        return $this->sessions()->whereNull('clock_out_at')->latest('clock_in_at')->first();
    }

    public function openBreak(): ?HrBreakSession
    {
        return $this->breaks()->whereNull('end_at')->latest('id')->first();
    }
}
