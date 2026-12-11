<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrStaffProfile extends Model
{
    protected $table = 'hr_staff_profiles';

    protected $fillable = [
        'company_id', 'user_id', 'attendance_type', 'work_mode',
        'duty_start', 'duty_end', 'shift_id', 'weekly_off',
        'monthly_salary', 'hourly_rate', 'monthly_target', 'is_active', 'pf_applicable', 'pf_cap_wage', 'esi_applicable', 'professional_tax', 'basic_percent',
        'reporting_manager_id', 'probation_ends_on', 'work_location', 'uan', 'esi_ip_number',
    ];

    protected $casts = [
        'pf_applicable' => 'boolean', 'pf_cap_wage' => 'boolean', 'esi_applicable' => 'boolean', 'professional_tax' => 'float',
        'weekly_off'     => 'array',
        'monthly_salary' => 'float',
        'hourly_rate'    => 'float',
        'monthly_target' => 'float',
        'is_active'      => 'boolean',
    ];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function shift(): BelongsTo { return $this->belongsTo(HrShift::class, 'shift_id'); }

    public static function forUser(int $companyId, int $userId): self
    {
        return static::firstOrCreate(
            ['user_id' => $userId],
            ['company_id' => $companyId],
        );
    }

    public function isGps(): bool
    {
        return $this->attendance_type === 'gps';
    }
}
