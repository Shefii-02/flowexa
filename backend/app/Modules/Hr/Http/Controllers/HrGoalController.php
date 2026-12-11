<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Http\Controllers\TeamMembersController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Goals and reviews: anyone keeps their own goals and progress; managers set goals for their people and add a 1–5 review. */
class HrGoalController extends Controller
{
    private function ctx(): array
    {
        $u = auth()->user()->loadMissing('role');
        $manager = TeamMembersController::canSeeTeam($u);
        return [(int) $u->company_id, $u, $manager, $manager ? $u->hrScopeIds() : [(int) $u->id]];
    }

    public function index(Request $r): JsonResponse
    {
        [$cid, $u, $manager, $scope] = $this->ctx();
        $rows = DB::table('hr_goals as g')->join('users as p', 'p.id', '=', 'g.user_id')->where('g.company_id', $cid)->when($scope !== null, fn ($q) => $q->whereIn('g.user_id', $scope))
            ->when($r->filled('user_id'), fn ($q) => $q->where('g.user_id', $r->integer('user_id')))->orderByRaw("g.status = 'open' desc")->orderByDesc('g.id')->get(['g.*', 'p.name']);
        return response()->json(['data' => $rows, 'can_manage' => $manager]);
    }

    public function store(Request $r): JsonResponse
    {
        [$cid, $u, $manager, $scope] = $this->ctx();
        $d = $r->validate(['user_id' => 'nullable|integer', 'title' => 'required|string|max:160', 'description' => 'nullable|string|max:2000', 'period' => 'nullable|string|max:30']);
        $for = $manager && !empty($d['user_id']) ? (int) $d['user_id'] : (int) $u->id;
        abort_if($scope !== null && !in_array($for, $scope, true), 403, 'Not one of your people.');
        abort_unless(DB::table('users')->where('company_id', $cid)->where('id', $for)->exists(), 422, 'Unknown employee.');
        $id = DB::table('hr_goals')->insertGetId(['company_id' => $cid, 'user_id' => $for, 'title' => $d['title'], 'description' => $d['description'] ?? null, 'period' => $d['period'] ?? null,
            'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['data' => DB::table('hr_goals')->find($id)], 201);
    }

    /** Owner: progress / status. Manager: also the review (rating + note). */
    public function update(Request $r, int $id): JsonResponse
    {
        [$cid, $u, $manager, $scope] = $this->ctx();
        $g = DB::table('hr_goals')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($g && ($scope === null || in_array((int) $g->user_id, $scope, true)), 404);
        $d = $r->validate(['progress' => 'nullable|integer|min:0|max:100', 'status' => 'nullable|in:open,done,dropped', 'title' => 'nullable|string|max:160',
            'rating' => 'nullable|integer|min:1|max:5', 'review_note' => 'nullable|string|max:2000']);
        $review = array_intersect_key($d, ['rating' => 1, 'review_note' => 1]);
        abort_if($review && !$manager, 403, 'Only a manager can review a goal.');
        $set = array_filter($d, fn ($v) => $v !== null);
        if ($review) { $set += ['reviewed_by' => $u->id, 'reviewed_at' => now()]; }
        if (($set['status'] ?? null) === 'done') { $set['progress'] = 100; }
        DB::table('hr_goals')->where('id', $id)->update($set + ['updated_at' => now()]);
        return response()->json(['data' => DB::table('hr_goals')->find($id)]);
    }

    public function destroy(int $id): JsonResponse
    {
        [$cid, $u, $manager, $scope] = $this->ctx();
        abort_unless($manager, 403, 'Only a manager can delete a goal.');
        DB::table('hr_goals')->where('company_id', $cid)->where('id', $id)->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope))->delete();
        return response()->json(['message' => 'Deleted.']);
    }
}
