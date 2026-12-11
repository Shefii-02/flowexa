<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HrPayrollRun extends Model
{
    protected $table = 'hr_payroll_runs';

    protected $fillable = ['company_id', 'period', 'seq', 'label', 'status', 'totals', 'notes', 'generated_by', 'released_by', 'released_at', 'accounting_voucher_id', 'reviewed_at', 'reviewed_by'];

    protected $casts = ['totals' => 'array', 'released_at' => 'datetime'];

    public function items(): HasMany { return $this->hasMany(HrPayrollItem::class, 'payroll_run_id'); }

    public function generator(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(\App\Models\User::class, 'generated_by'); }
    public function releaser(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(\App\Models\User::class, 'released_by'); }

    public function isReleased(): bool { return $this->status === 'released'; }
}
