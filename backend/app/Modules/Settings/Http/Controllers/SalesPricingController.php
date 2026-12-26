<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The superadmin price list: services with their feature lines, the combos, the add-ons table and the "included in every plan" list. Every save is a new version (nothing is overwritten), so a change
 * can be undone. No saved version = the built-in list in the frontend (`salesPricing.ts`). The Pricing Calculator and Pricing Deck read this.
 */
class SalesPricingController extends Controller
{
    private function current(): ?object { return DB::table('sales_pricing_versions')->orderByDesc('id')->first(); }

    public function show(): JsonResponse
    {
        $v = $this->current();
        return response()->json(['data' => $v ? json_decode($v->data ?? 'null', true) : null, 'version' => (int) ($v->id ?? 0), 'note' => $v->note ?? null, 'updated_at' => $v->created_at ?? null,
            'updated_by' => $v && $v->created_by ? DB::table('users')->where('id', $v->created_by)->value('name') : null]);
    }

    public function history(): JsonResponse
    {
        $names = DB::table('users')->pluck('name', 'id');
        return response()->json(['versions' => DB::table('sales_pricing_versions')->orderByDesc('id')->limit(100)->get()->map(fn ($v) => [
            'id' => (int) $v->id, 'note' => $v->note, 'by' => $names[$v->created_by] ?? null, 'at' => $v->created_at, 'built_in' => $v->data === null,
            'services' => $v->data ? count(json_decode($v->data, true)['services'] ?? []) : null, 'combos' => $v->data ? count(json_decode($v->data, true)['combos'] ?? []) : null])->values()]);
    }

    public function update(Request $request): JsonResponse
    {
        $d = $request->validate(['data' => 'required|array', 'note' => 'nullable|string|max:255']);
        $clean = $this->validated($d['data']);
        return $this->save($clean, $d['note'] ?? null);
    }

    public function restore(int $id): JsonResponse
    {
        $v = DB::table('sales_pricing_versions')->find($id) ?? abort(404);
        return $this->save($v->data === null ? null : json_decode($v->data, true), 'Restored version ' . $id);
    }

    public function reset(): JsonResponse
    {
        return $this->save(null, 'Back to the built-in price list');
    }

    private function save(?array $data, ?string $note): JsonResponse
    {
        $id = DB::table('sales_pricing_versions')->insertGetId(['data' => $data === null ? null : json_encode($data), 'note' => $note, 'created_by' => auth()->id(), 'created_at' => now()]);
        return response()->json(['version' => $id], 201);
    }

    /** @throws ValidationException */
    private function validated(array $in): array
    {
        $v = \Illuminate\Support\Facades\Validator::make($in, [
            'services' => 'required|array|min:1|max:60', 'services.*.id' => ['required', 'string', 'regex:/^[a-z0-9_]{2,30}$/'], 'services.*.name' => 'required|string|max:80',
            'services.*.list' => 'required|numeric|min:0|max:10000000', 'services.*.yearly' => 'required|numeric|min:0|max:10000000', 'services.*.included' => 'nullable|string|max:200', 'services.*.addon' => 'nullable|string|max:200',
            'services.*.features' => 'present|array|max:80', 'services.*.features.*.name' => 'required|string|max:120', 'services.*.features.*.desc' => 'nullable|string|max:500',
            'add_ons' => 'nullable|array|max:60', 'add_ons.*.name' => 'required|string|max:120', 'add_ons.*.price' => 'required|string|max:80',
            'included' => 'nullable|array|max:80', 'included.*.name' => 'required|string|max:120', 'included.*.desc' => 'nullable|string|max:300',
            'combos' => 'present|array|max:60', 'combos.*.id' => ['required', 'string', 'regex:/^[a-z0-9_]{2,40}$/'], 'combos.*.name' => 'required|string|max:80', 'combos.*.bestFor' => 'nullable|string|max:200', 'combos.*.yearly' => 'required|numeric|min:0|max:10000000',
            'combos.*.services' => 'required|array|min:1', 'combos.*.services.*' => 'string',
        ]);
        $v->after(function ($v) use ($in) {
            $ids = array_column($in['services'] ?? [], 'id');
            if (count($ids) !== count(array_unique($ids))) { $v->errors()->add('services', 'Two services have the same id.'); }
            $cids = array_column($in['combos'] ?? [], 'id');
            if (count($cids) !== count(array_unique($cids))) { $v->errors()->add('combos', 'Two combos have the same id.'); }
            foreach ($in['combos'] ?? [] as $c) { foreach ((array) ($c['services'] ?? []) as $sid) { if (!in_array($sid, $ids, true)) { $v->errors()->add('combos', "Combo “" . ($c['name'] ?? '?') . "” uses a service that does not exist ({$sid}). Remove it from the combo first."); } } }
        });
        $v->validate();
        return ['services' => array_values($in['services']), 'combos' => array_values($in['combos']), 'add_ons' => array_values($in['add_ons'] ?? []), 'included' => array_values($in['included'] ?? [])];
    }
}
