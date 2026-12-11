<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use App\Modules\Hr\Models\HrStaffProfile;
use App\Modules\Hr\Support\StaffCompensation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * GET /hr/employees/{id} — one person's HR profile: job details, reporting manager, emergency contact, bank (account number masked to the last 4),
 * documents and, for HR managers only, salary and its revision history. A person can open their own; managers open the people in their scope.
 * PATCH — managers set bank details, reporting manager and probation end.
 */
class EmployeeProfileController extends Controller
{
    private function access(int $id): array
    {
        $u = auth()->user()->loadMissing('role');
        $cid = (int) $u->company_id;
        $manager = $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('hr.manage');
        $scope = $u->hrScopeIds();
        abort_unless($id === (int) $u->id || (TeamMembersController::canSeeTeam($u) && ($scope === null || in_array($id, $scope, true))), 403, 'Not your record to open.');
        $user = User::where('company_id', $cid)->findOrFail($id);
        return [$cid, $user, $manager];
    }

    /** Company default probation (HR settings): joining date + N months, only while that date is still ahead; null when none is set. */
    private function defaultProbationEnd(int $cid, User $user): ?string
    {
        $months = (int) (\App\Modules\Hr\Models\HrSetting::forCompany($cid)->probation_months ?? 0);
        $joined = $user->joined_on ?? null;
        if ($months <= 0 || !$joined) { return null; }
        $end = \Illuminate\Support\Carbon::parse($joined)->addMonthsNoOverflow($months);
        return $end->isFuture() || $end->isToday() ? $end->toDateString() : null;
    }

    public function show(int $id): JsonResponse
    {
        [$cid, $user, $manager] = $this->access($id);
        $profile = HrStaffProfile::where('company_id', $cid)->where('user_id', $id)->first();
        $p = (array) (DB::table('staff_personal_details')->where('company_id', $cid)->where('user_id', $id)->first() ?? []);
        $acct = '';
        try { $acct = !empty($p['bank_account']) ? Crypt::decryptString($p['bank_account']) : ''; } catch (\Throwable) { $acct = ''; }

        return response()->json(['data' => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'designation' => $user->designation, 'department' => $user->department ?? null,
            'joined_on' => optional($user->joined_on)->toDateString(), 'is_active' => (bool) $user->is_active,
            'manager' => $profile?->reporting_manager_id ? User::where('id', $profile->reporting_manager_id)->first(['id', 'name']) : null,
            'probation_ends_on' => $profile?->probation_ends_on ?? $this->defaultProbationEnd($cid, $user),
            'probation_is_default' => !$profile?->probation_ends_on && $this->defaultProbationEnd($cid, $user) !== null,
            'work_location' => $profile?->work_location,
            'uan' => $manager ? $profile?->uan : null, 'esi_ip_number' => $manager ? $profile?->esi_ip_number : null,
            'work' => $profile ? ['work_mode' => $profile->work_mode, 'duty_start' => $profile->duty_start, 'duty_end' => $profile->duty_end, 'weekly_off' => $profile->weekly_off] : null,
            'personal' => ['dob' => $p['dob'] ?? null, 'address' => $p['address'] ?? null, 'city' => $p['city'] ?? null, 'state' => $p['state'] ?? null,
                'emergency_name' => $p['emergency_name'] ?? null, 'emergency_phone' => $p['emergency_phone'] ?? null, 'emergency_relation' => $p['emergency_relation'] ?? null],
            'bank' => ['name' => $p['bank_name'] ?? null, 'account_masked' => $acct !== '' ? str_repeat('•', max(0, strlen($acct) - 4)) . substr($acct, -4) : null, 'ifsc' => $p['bank_ifsc'] ?? null],
            'documents' => DB::table('hr_staff_documents')->where('company_id', $cid)->where('user_id', $id)->orderBy('category')->get(['id', 'title', 'category', 'expires_on']),
            'salary' => $manager && $profile ? ['monthly' => $profile->monthly_salary, 'history' => app(StaffCompensation::class)->salaryHistory($cid, $id)] : null,
            'can_edit' => $manager,
        ]]);
    }

    public function update(Request $r, int $id): JsonResponse
    {
        [$cid, $user, $manager] = $this->access($id);
        abort_unless($manager, 403, 'No HR permission.');
        $d = $r->validate(['bank_name' => 'nullable|string|max:80', 'bank_account' => 'nullable|string|max:40', 'bank_ifsc' => 'nullable|string|max:20',
            'reporting_manager_id' => 'nullable|integer', 'probation_ends_on' => 'nullable|date', 'work_location' => 'nullable|string|max:80', 'uan' => 'nullable|string|max:20', 'esi_ip_number' => 'nullable|string|max:20']);

        if (array_intersect(['bank_name', 'bank_account', 'bank_ifsc'], array_keys($d))) {
            $set = array_intersect_key($d, ['bank_name' => 1, 'bank_ifsc' => 1]);
            if (!empty($d['bank_account'])) { $set['bank_account'] = Crypt::encryptString(preg_replace('/\s+/', '', $d['bank_account'])); }   // an empty box keeps the saved number
            DB::table('staff_personal_details')->updateOrInsert(['company_id' => $cid, 'user_id' => $id], $set + ['updated_at' => now()]);
        }
        if (array_key_exists('reporting_manager_id', $d) || array_key_exists('probation_ends_on', $d) || array_key_exists('work_location', $d) || array_key_exists('uan', $d) || array_key_exists('esi_ip_number', $d)) {
            if (!empty($d['reporting_manager_id'])) { abort_unless(User::where('company_id', $cid)->where('id', $d['reporting_manager_id'])->exists() && (int) $d['reporting_manager_id'] !== $id, 422, 'Pick another person as the manager.'); }
            HrStaffProfile::forUser($cid, $id)->update(array_intersect_key($d, ['reporting_manager_id' => 1, 'probation_ends_on' => 1, 'work_location' => 1, 'uan' => 1, 'esi_ip_number' => 1]));
        }
        return $this->show($id);
    }
}
