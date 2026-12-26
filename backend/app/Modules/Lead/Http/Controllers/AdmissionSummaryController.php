<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ListingSale;
use App\Models\User;
use App\Modules\Hr\Support\StaffCompensation;
use App\Modules\Lead\Services\AdmissionApprovalService;
use App\Modules\Lead\Services\LeadRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Team lead / admin view: each person's admissions (approved / awaiting / rejected) next to their target. */
class AdmissionSummaryController extends Controller
{
    /** Admins and anyone with "view all leads" see the whole company. */
    protected function canViewAll(): bool
    {
        return auth()->user()->hasPermission('leads.view_all');
    }

    /** Everyone else sees themselves and the people they manage ("Accessible users"). */
    protected function teamIds(): array
    {
        return array_map('intval', auth()->user()->leadOwnerIds());
    }

    /** GET /leads/admissions/team?month=YYYY-MM */
    public function team(Request $request, AdmissionApprovalService $approvals, StaffCompensation $comp): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? (string) $request->query('month') : now()->format('Y-m');
        $from = Carbon::parse($month . '-01')->startOfMonth(); $to = $from->copy()->endOfMonth();

        $users = User::where('company_id', $cid)->where('is_active', true)->when(!$this->canViewAll(), fn ($q) => $q->whereIn('id', $this->teamIds()))->orderBy('name')->get(['id', 'name']);
        $stats = $approvals->forUsers($cid, $users->pluck('id')->all(), $from, $to);
        $sold = ListingSale::counted($cid)->whereBetween('sold_at', [$from->toDateString(), $to->toDateString()])->selectRaw('staff_id, SUM(amount) s')->groupBy('staff_id')->pluck('s', 'staff_id');

        $rows = $users->map(function ($u) use ($stats, $sold, $comp, $cid, $month) {
            $s = $stats[$u->id]; $target = round($comp->monthlyTarget($cid, (int) $u->id, $month), 2); $achieved = round((float) ($sold[$u->id] ?? 0), 2);
            return ['user_id' => $u->id, 'name' => $u->name] + $s + ['target' => $target, 'achieved' => $achieved, 'progress' => $target > 0 ? round($achieved / $target * 100, 1) : null];
        })->filter(fn ($r) => $r['approved'] || $r['awaiting'] || $r['rejected'] || $r['target'] > 0 || $r['achieved'] > 0)->values();

        return response()->json([
            'month' => $month, 'counting_approved_only' => LeadRules::countApprovedOnly($cid), 'rows' => $rows,
            'totals' => ['approved' => (int) $rows->sum('approved'), 'awaiting' => (int) $rows->sum('awaiting'), 'rejected' => (int) $rows->sum('rejected'), 'incentive_waiting' => round((float) $rows->sum('incentive_waiting'), 2)],
        ]);
    }
}
