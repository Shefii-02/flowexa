<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Onboarding (joining) and exit (leaving) checklists per employee. HR managers only. */
class HrChecklistController extends Controller
{
    private const DEFAULTS = [
        'onboarding' => ['Offer letter signed', 'ID proof collected (Aadhaar / PAN)', 'Address proof collected', 'Education and experience documents collected', 'Bank details collected',
            'Emergency contact recorded', 'Laptop / phone / SIM issued', 'Company email and tool accounts created', 'PF / ESI registration (UAN) completed', 'Added to attendance and payroll', 'Team intro and tools training'],
        'exit' => ['Resignation accepted', 'Notice period and last working day confirmed', 'Handover completed', 'Laptop, phone and ID card returned', 'Email and tool access closed',
            'Pending leave encashment and loans checked', 'Full and final settlement prepared', 'PF exit / transfer initiated', 'Experience and relieving letter issued'],
    ];

    private function guard(): array
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless($u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('hr.manage'), 403, 'No HR permission.');
        return [(int) $u->company_id, $u->hrScopeIds(), $u];
    }

    public function index(Request $r): JsonResponse
    {
        [$cid, $scope] = $this->guard();
        $rows = DB::table('hr_checklists as c')->join('users as u', 'u.id', '=', 'c.user_id')->where('c.company_id', $cid)->when($scope !== null, fn ($q) => $q->whereIn('c.user_id', $scope))
            ->when($r->filled('kind'), fn ($q) => $q->where('c.kind', $r->query('kind')))->orderByRaw("c.status = 'open' desc")->orderByDesc('c.id')->get(['c.*', 'u.name'])
            ->map(function ($c) { $c->items = json_decode($c->items, true) ?: []; return $c; });
        return response()->json(['data' => $rows]);
    }

    public function store(Request $r): JsonResponse
    {
        [$cid, $scope, $u] = $this->guard();
        $d = $r->validate(['user_id' => 'required|integer', 'kind' => 'required|in:onboarding,exit', 'due_on' => 'nullable|date', 'items' => 'nullable|array', 'items.*' => 'string|max:160']);
        abort_unless(DB::table('users')->where('company_id', $cid)->where('id', $d['user_id'])->exists(), 422, 'Unknown employee.');
        abort_if($scope !== null && !in_array((int) $d['user_id'], $scope, true), 403, 'Not one of your people.');
        $labels = $d['items'] ?? self::DEFAULTS[$d['kind']];
        $id = DB::table('hr_checklists')->insertGetId(['company_id' => $cid, 'user_id' => $d['user_id'], 'kind' => $d['kind'], 'due_on' => $d['due_on'] ?? null,
            'items' => json_encode(array_map(fn ($l) => ['label' => $l, 'done' => false], $labels)), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['data' => DB::table('hr_checklists')->find($id)], 201);
    }

    /** Tick / untick items: { items: [{label, done}] } — the checklist closes itself when every item is done. */
    public function update(Request $r, int $id): JsonResponse
    {
        [$cid, $scope] = $this->guard();
        $row = DB::table('hr_checklists')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($row && ($scope === null || in_array((int) $row->user_id, $scope, true)), 404);
        $d = $r->validate(['items' => 'required|array|min:1', 'items.*.label' => 'required|string|max:160', 'items.*.done' => 'required|boolean']);
        $items = array_map(fn ($i) => ['label' => $i['label'], 'done' => (bool) $i['done']], $d['items']);
        DB::table('hr_checklists')->where('id', $id)->update(['items' => json_encode($items), 'status' => collect($items)->every(fn ($i) => $i['done']) ? 'done' : 'open', 'updated_at' => now()]);
        return response()->json(['data' => DB::table('hr_checklists')->find($id)]);
    }

    /**
     * POST /hr/checklists/{id}/settlement — prepare the person's full-and-final pay as a draft payroll run for their last working day (the checklist's date).
     * It is reviewed and released under Payroll like any run; the "settlement prepared" item on the checklist is ticked for you.
     */
    public function settlement(int $id, \App\Modules\Hr\Support\PayrollService $payroll): JsonResponse
    {
        [$cid, $scope, $u] = $this->guard();
        abort_if($scope !== null, 403, 'Payroll is company-wide; your role is set to “my team only”.');
        $row = DB::table('hr_checklists')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($row && $row->kind === 'exit', 404);
        abort_if(empty($row->due_on), 422, 'Set the last working day on this exit first.');

        $run = $payroll->generateFinalSettlement($cid, (int) $row->user_id, \Illuminate\Support\Carbon::parse($row->due_on), (int) $u->id);

        $items = collect(json_decode($row->items, true) ?: [])->map(fn ($i) => str_contains(mb_strtolower($i['label']), 'full and final') ? ['label' => $i['label'], 'done' => true] : $i)->all();
        DB::table('hr_checklists')->where('id', $id)->update(['items' => json_encode($items), 'status' => collect($items)->every(fn ($i) => $i['done']) ? 'done' : 'open', 'updated_at' => now()]);

        $net = (float) ($run->items->first()->net_pay ?? 0);
        return response()->json(['run_id' => $run->id, 'period' => $run->period, 'net_pay' => $net, 'message' => 'Full and final prepared as a draft payroll run — review and release it under Payroll.']);
    }

    public function destroy(int $id): JsonResponse
    {
        [$cid, $scope] = $this->guard();
        DB::table('hr_checklists')->where('company_id', $cid)->where('id', $id)->when($scope !== null, fn ($q) => $q->whereIn('user_id', $scope))->delete();
        return response()->json(['message' => 'Deleted.']);
    }
}
