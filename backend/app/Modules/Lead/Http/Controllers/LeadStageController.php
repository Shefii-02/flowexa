<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Lead\Services\LeadStageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Manage the company's lead stages (built-ins are prefilled). GET needs leads.view, changes need leads.manage. */
class LeadStageController extends Controller
{
    private function cid(): int
    {
        return (int) auth()->user()->company_id;
    }

    public function index(): JsonResponse
    {
        $cid = $this->cid();
        $counts = DB::table('leads')->where('company_id', $cid)->whereNull('deleted_at')->selectRaw('stage, COUNT(*) n')->groupBy('stage')->pluck('n', 'stage');

        return response()->json(['data' => LeadStageService::all($cid)->map(fn ($s) => [
            'id' => $s->id, 'key' => $s->key, 'label' => $s->label, 'color' => $s->color, 'type' => $s->type,
            'sort' => $s->sort, 'is_default' => (bool) $s->is_default, 'leads' => (int) ($counts[$s->key] ?? 0),
        ])->values()]);
    }

    /** Two stages with the same name (ignoring case and spaces) would be indistinguishable in every dropdown and report. */
    private function assertLabelFree($stages, string $label, ?int $exceptId = null): void
    {
        $norm = fn ($x) => mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $x)));
        if ($stages->contains(fn ($s) => (int) $s->id !== (int) $exceptId && $norm($s->label) === $norm($label))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['label' => 'A stage with this name already exists.']);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['label' => ['required', 'string', 'max:40'], 'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        $cid = $this->cid();
        $all = LeadStageService::all($cid);
        $this->assertLabelFree($all, $d['label']);

        $base = Str::limit(Str::slug($d['label'], '_'), 20, '') ?: 'stage';
        $key = $base;
        for ($i = 2; $all->contains('key', $key); $i++) {
            $key = Str::limit($base, 17, '') . '_' . $i;
        }
        // a new working stage belongs BEFORE the closing ones (Enrolled / Lost): it takes the first closing stage's place and they shift down
        $id = DB::transaction(function () use ($cid, $key, $d, $all) {
            $firstClosing = $all->first(fn ($s) => in_array($s->type, ['won', 'lost'], true));
            $sort = $firstClosing ? (int) $firstClosing->sort : (int) $all->max('sort') + 1;
            if ($firstClosing) {
                DB::table('lead_stages')->where('company_id', $cid)->where('sort', '>=', $sort)->increment('sort');
            }
            return DB::table('lead_stages')->insertGetId([
                'company_id' => $cid, 'key' => $key, 'label' => $d['label'], 'color' => $d['color'] ?? '#6366f1', 'type' => 'open',
                'sort' => $sort, 'is_default' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Stage added.', 'id' => $id], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['label' => ['sometimes', 'string', 'max:40'], 'color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/']]);
        if (isset($d['label'])) { $this->assertLabelFree(LeadStageService::all($this->cid()), $d['label'], $id); }
        $n = DB::table('lead_stages')->where('company_id', $this->cid())->where('id', $id)->update($d + ['updated_at' => now()]);
        abort_unless($n || DB::table('lead_stages')->where('company_id', $this->cid())->where('id', $id)->exists(), 404);

        return response()->json(['message' => 'Stage saved.']);
    }

    /** PUT /leads/stages/order  { ids: [..] } */
    public function reorder(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];
        foreach (array_values($ids) as $i => $id) {
            DB::table('lead_stages')->where('company_id', $this->cid())->where('id', $id)->update(['sort' => $i + 1]);
        }

        return response()->json(['message' => 'Order saved.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $cid = $this->cid();
        $s = DB::table('lead_stages')->where('company_id', $cid)->where('id', $id)->first();
        abort_unless($s, 404);
        if ($s->is_default) {
            return response()->json(['message' => 'Built-in stages can be renamed but not deleted.'], 422);
        }
        if (DB::table('leads')->where('company_id', $cid)->where('stage', $s->key)->exists()) {
            return response()->json(['message' => 'Move the leads in this stage to another stage first.'], 422);
        }
        DB::table('lead_stages')->where('id', $id)->delete();

        return response()->json(['message' => 'Stage deleted.']);
    }
}
