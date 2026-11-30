<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Lead\Services\LeadPriorityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Manage the company's lead priorities (Low / Medium / High prefilled). GET needs leads.view, changes need leads.manage. */
class LeadPriorityController extends Controller
{
    private function cid(): int
    {
        return (int) auth()->user()->company_id;
    }

    public function index(): JsonResponse
    {
        $cid = $this->cid();
        $counts = DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->selectRaw('priority, COUNT(*) n')->groupBy('priority')->pluck('n', 'priority');

        return response()->json(['data' => LeadPriorityService::all($cid)->map(fn ($p) => [
            'id' => $p->id, 'key' => $p->key, 'label' => $p->label, 'color' => $p->color, 'sort' => $p->sort,
            'is_default' => (bool) $p->is_default, 'leads' => (int) ($counts[$p->key] ?? 0),
        ])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['label' => ['required', 'string', 'max:30'], 'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        $cid = $this->cid();
        $all = LeadPriorityService::all($cid);

        $base = Str::limit(Str::slug($d['label'], '_'), 10, '') ?: 'priority';
        $key = $base;
        for ($i = 2; $all->contains('key', $key); $i++) {
            $key = Str::limit($base, 8, '') . '_' . $i;
        }
        $id = DB::table('lead_priorities')->insertGetId([
            'company_id' => $cid, 'key' => $key, 'label' => $d['label'], 'color' => $d['color'] ?? '#f59e0b',
            'sort' => (int) $all->max('sort') + 1, 'is_default' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Priority added.', 'id' => $id], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['label' => ['sometimes', 'string', 'max:30'], 'color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        $q = DB::table('lead_priorities')->where('company_id', $this->cid())->where('id', $id);
        abort_unless((clone $q)->exists(), 404);
        $q->update($d + ['updated_at' => now()]);

        return response()->json(['message' => 'Priority saved.']);
    }

    /** PUT /leads/priorities/order  { ids: [..] } */
    public function reorder(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];
        foreach (array_values($ids) as $i => $id) {
            DB::table('lead_priorities')->where('company_id', $this->cid())->where('id', $id)->update(['sort' => $i + 1]);
        }

        return response()->json(['message' => 'Order saved.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $cid = $this->cid();
        $p = DB::table('lead_priorities')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($p, 404);
        if ($p->is_default) {
            return response()->json(['message' => 'Built-in priorities can be renamed but not deleted.'], 422);
        }
        if (DB::table('leads')->where('company_id', $cid)->where('priority', $p->key)->exists()) {
            return response()->json(['message' => 'Move the leads with this priority to another priority first.'], 422);
        }
        DB::table('lead_priorities')->where('id', $id)->delete();

        return response()->json(['message' => 'Priority deleted.']);
    }
}
