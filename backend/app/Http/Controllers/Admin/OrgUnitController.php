<?php

namespace App\Http\Controllers\Admin;

use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Departments and branches as real lists. Staff are assigned a department on their profile; a branch is a person's work location. */
class OrgUnitController extends AdminController
{
    public function index(): JsonResponse
    {
        $this->admin(); $cid = $this->cid();
        $rows = DB::table('company_org_units')->where('company_id', $cid)->orderBy('kind')->orderBy('name')->get();
        $deptUse = DB::table('users')->where('company_id', $cid)->whereNotNull('department')->selectRaw('department d, COUNT(*) n')->groupBy('department')->pluck('n', 'd');
        $branchUse = DB::table('hr_staff_profiles')->where('company_id', $cid)->whereNotNull('work_location')->selectRaw('work_location d, COUNT(*) n')->groupBy('work_location')->pluck('n', 'd');
        return response()->json(['data' => $rows->map(fn ($x) => (array) $x + ['people' => (int) (($x->kind === 'department' ? $deptUse : $branchUse)[$x->name] ?? 0)])->values()]);
    }

    public function store(Request $r): JsonResponse
    {
        $this->admin(); $cid = $this->cid();
        $d = $r->validate(['kind' => 'required|in:department,branch', 'name' => 'required|string|max:80']);
        $name = trim($d['name']);
        abort_if(DB::table('company_org_units')->where('company_id', $cid)->where('kind', $d['kind'])->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists(), 422, "That {$d['kind']} already exists.");
        $id = DB::table('company_org_units')->insertGetId(['company_id' => $cid, 'kind' => $d['kind'], 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        AuditLog::record('org', 'created', "Added {$d['kind']} “{$name}”");
        return response()->json(['data' => DB::table('company_org_units')->find($id)], 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->admin(); $cid = $this->cid();
        $u = DB::table('company_org_units')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($u, 404);
        $inUse = $u->kind === 'department' ? DB::table('users')->where('company_id', $cid)->where('department', $u->name)->count() : DB::table('hr_staff_profiles')->where('company_id', $cid)->where('work_location', $u->name)->count();
        abort_if($inUse > 0, 422, "{$inUse} " . ($inUse === 1 ? 'person is' : 'people are') . " still in this {$u->kind} — move them first.");
        DB::table('company_org_units')->where('id', $id)->delete();
        AuditLog::record('org', 'deleted', "Removed {$u->kind} “{$u->name}”");
        return response()->json(['message' => 'Removed.']);
    }
}
