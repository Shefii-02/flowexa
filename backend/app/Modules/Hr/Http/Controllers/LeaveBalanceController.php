<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use App\Modules\Hr\Models\HrLeaveType;
use App\Modules\Hr\Support\LeaveBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /hr/leave-balances?year= — per person and leave type, from the same LeaveBalanceService the leave requests use (accrual, carry-forward up to each
 * type's limit, encashment). HR managers see their people (all, or just their team for a "my team only" role); everyone else only themselves.
 */
class LeaveBalanceController extends Controller
{
    public function __construct(private readonly LeaveBalanceService $balances) {}

    public function show(Request $request): JsonResponse
    {
        $u = auth()->user()->loadMissing('role');
        $cid = (int) $u->company_id;
        $year = (int) ($request->query('year') ?: now()->year);
        $asOf = $year < now()->year ? Carbon::create($year, 12, 31) : now();   // a past year is read at its close
        $scope = TeamMembersController::canSeeTeam($u) ? $u->hrScopeIds() : [(int) $u->id];

        $types = HrLeaveType::where('company_id', $cid)->where('is_active', true)->orderBy('sort_order')->get();
        $ownerRoleIds = DB::table('roles')->where('company_id', $cid)->where('name', 'owner')->pluck('id')->all();   // the owner is the account holder, not an employee
        $people = DB::table('users')->where('company_id', $cid)->where('is_active', true)
            ->when($ownerRoleIds, fn ($q) => $q->where(fn ($w) => $w->whereNull('role_id')->orWhereNotIn('role_id', $ownerRoleIds)))->when($scope !== null, fn ($q) => $q->whereIn('id', $scope))->orderBy('name')->get(['id', 'name']);

        $rows = $people->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'types' => $types->filter(fn ($t) => $this->balances->ineligibleReason($t, (int) $p->id) === null)->map(function ($t) use ($cid, $p, $asOf) {
            $b = $this->balances->balance($cid, (int) $p->id, $t, $asOf);
            return ['type_id' => $t->id, 'unlimited' => $b['unlimited'], 'entitled' => $b['entitled'], 'carried' => $b['carried'], 'used' => $b['used'], 'pending' => $b['pending'], 'encashed' => $b['encashed'], 'left' => $b['available']];
        })->values()])->values();

        return response()->json(['year' => $year, 'types' => $types->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->values(), 'rows' => $rows]);
    }
}
