<?php

namespace App\Modules\Hr\Support;

use App\Models\User;
use App\Modules\Hr\Models\HrCompOff;
use App\Modules\Hr\Models\HrLeaveEncashment;
use App\Modules\Hr\Models\HrLeaveRequest;
use App\Modules\Hr\Models\HrLeaveType;
use Illuminate\Support\Carbon;

/**
 * What a person can still take of a leave type.
 *   entitlement  — the yearly allowance, all at once ("yearly") or 1/12 each month, counted to the date asked about ("monthly");
 *   carry-forward — unused days roll into the next year, up to the type's carry-forward limit, year after year;
 *   encashment   — days paid out are gone from the balance;
 *   comp-off     — the "Comp Off" type has no allowance: its balance is the approved, unexpired credits less what was taken.
 * A request counts in the year it starts.
 */
class LeaveBalanceService
{
    /**
     * @return array{unlimited: bool, entitled: float, carried: float, used: float, pending: float, encashed: float, available: ?float, year: int}
     */
    public function balance(int $companyId, int $userId, HrLeaveType $type, ?Carbon $asOf = null, ?int $exceptRequestId = null): array
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();
        if ($type->is_comp_off) { return $this->compOff($companyId, $userId, $type, $asOf, $exceptRequestId); }

        $year = (int) $asOf->year;
        $cap = $type->max_days_per_year;
        if ($cap === null) {   // no allowance set: unlimited, just report what was taken
            $u = $this->taken($companyId, $userId, $type->id, $year, $exceptRequestId);
            return ['unlimited' => true, 'entitled' => 0.0, 'carried' => 0.0, 'used' => $u['approved'], 'pending' => $u['pending'], 'encashed' => 0.0, 'available' => null, 'year' => $year];
        }

        $user = User::find($userId);
        $joined = ($user?->joined_on ?? $user?->created_at) ?: now();
        $first = max((int) $joined->year, $year - 5);   // carry-forward is followed back at most five years
        $carried = 0.0;
        for ($y = $first; $y <= $year; $y++) {
            $entitled = $this->entitled($type, $y, $joined, $y === $year ? $asOf : null);
            $u = $this->taken($companyId, $userId, $type->id, $y, $y === $year ? $exceptRequestId : null);
            $enc = $this->encashed($companyId, $userId, $type->id, $y);
            if ($y === $year) {
                return ['unlimited' => false, 'entitled' => $entitled, 'carried' => $carried, 'used' => $u['approved'], 'pending' => $u['pending'], 'encashed' => $enc,
                        'available' => max(0.0, round($carried + $entitled - $u['approved'] - $u['pending'] - $enc, 1)), 'year' => $year];
            }
            $closing = max(0.0, $carried + $entitled - $u['approved'] - $u['pending'] - $enc);
            $carried = min((float) $type->carry_forward_days, $closing);
        }
        return ['unlimited' => false, 'entitled' => 0.0, 'carried' => 0.0, 'used' => 0.0, 'pending' => 0.0, 'encashed' => 0.0, 'available' => 0.0, 'year' => $year];
    }

    /** Why this person may not take this leave type (a maternity / paternity type is for one gender), or null when they may. */
    public function ineligibleReason(HrLeaveType $type, int $userId): ?string
    {
        $g = mb_strtolower(trim((string) $type->eligible_gender));
        if ($g === '') { return null; }
        $have = mb_strtolower(trim((string) \Illuminate\Support\Facades\DB::table('staff_personal_details')->where('user_id', $userId)->value('gender')));
        if ($have === '') { return "{$type->name} is for " . ($g === 'female' ? 'women' : 'men') . " — set the gender in the staff profile first."; }
        return str_starts_with($have, $g === 'female' ? 'f' : 'm') ? null : "{$type->name} is only for " . ($g === 'female' ? 'women' : 'men') . '.';
    }

    /** The year's allowance: all of it for "yearly"; 1/12 per month elapsed for "monthly" (from the joining month in the joining year). */
    private function entitled(HrLeaveType $type, int $year, Carbon $joined, ?Carbon $asOf): float
    {
        $cap = (float) $type->max_days_per_year;
        if ($type->accrual !== 'monthly') {
            // someone who joined mid-year gets the part of the allowance for the months left (joining month included) — not the whole year's
            if ($type->prorate_joiners && (int) $joined->year === $year && (int) $joined->month > 1) {
                return round($cap * (13 - (int) $joined->month) / 12 * 2) / 2;
            }
            return $cap;
        }
        $fromMonth = ((int) $joined->year === $year) ? (int) $joined->month : 1;
        $toMonth = $asOf ? (int) $asOf->month : 12;
        $months = max(0, $toMonth - $fromMonth + 1);
        return round($cap * $months / 12 * 2) / 2;   // to the nearest half day
    }

    /** @return array{approved: float, pending: float} days taken / waiting, by the year the leave starts in */
    private function taken(int $companyId, int $userId, int $typeId, int $year, ?int $exceptId): array
    {
        $q = HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)->where('leave_type_id', $typeId)->whereYear('start_date', $year)
            ->when($exceptId, fn ($x) => $x->where('id', '!=', $exceptId))->whereIn('status', ['approved', 'pending'])->get(['status', 'days']);
        return ['approved' => (float) $q->where('status', 'approved')->sum('days'), 'pending' => (float) $q->where('status', 'pending')->sum('days')];
    }

    private function encashed(int $companyId, int $userId, int $typeId, int $year): float
    {
        return (float) HrLeaveEncashment::where('company_id', $companyId)->where('user_id', $userId)->where('leave_type_id', $typeId)->where('year', $year)
            ->whereIn('status', ['pending', 'approved', 'paid'])->sum('days');   // a request counts the moment it is made, so the same day cannot be encashed twice
    }

    private function compOff(int $companyId, int $userId, HrLeaveType $type, Carbon $asOf, ?int $exceptId): array
    {
        $earned = (float) HrCompOff::where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')->whereDate('expires_on', '>=', $asOf)->sum('days');
        $q = HrLeaveRequest::where('company_id', $companyId)->where('user_id', $userId)->where('leave_type_id', $type->id)->whereIn('status', ['approved', 'pending'])
            ->when($exceptId, fn ($x) => $x->where('id', '!=', $exceptId))->get(['status', 'days']);
        $used = (float) $q->where('status', 'approved')->sum('days'); $pending = (float) $q->where('status', 'pending')->sum('days');
        return ['unlimited' => false, 'entitled' => $earned, 'carried' => 0.0, 'used' => $used, 'pending' => $pending, 'encashed' => 0.0,
                'available' => max(0.0, round($earned - $used - $pending, 1)), 'year' => (int) $asOf->year];
    }

    /** The "Comp Off" leave type for the company, created the first time it is needed. */
    public function compOffType(int $companyId): HrLeaveType
    {
        return HrLeaveType::firstOrCreate(['company_id' => $companyId, 'is_comp_off' => true],
            ['name' => 'Comp Off', 'is_paid' => true, 'requires_approval' => true, 'color' => 'success', 'sort_order' => 90, 'is_active' => true]);
    }
}
