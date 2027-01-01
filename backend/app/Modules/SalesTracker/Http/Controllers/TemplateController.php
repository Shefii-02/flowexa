<?php

namespace App\Modules\SalesTracker\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\SalesTracker\Models\TrackerTemplate;
use App\Modules\SalesTracker\Support\ColumnCatalogue;
use App\Modules\SalesTracker\Support\TemplateService;
use App\Modules\SalesTracker\Support\TrackerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TemplateController extends Controller
{
    public function __construct(private readonly TemplateService $templates) {}

    private function cid(): int { TrackerAccess::require(auth()->user(), TrackerAccess::TEMPLATES); return (int) auth()->user()->company_id; }

    private function rules(): array
    {
        return ['name' => ['required', 'string', 'max:120'], 'industry' => ['nullable', 'string', 'max:40'], 'columns' => ['required', 'array', 'min:1', 'max:80'],
            'columns.*.key' => ['required', 'string', 'max:60'], 'columns.*.label' => ['nullable', 'string', 'max:60'], 'columns.*.total' => ['nullable', 'string', 'max:10'],
            'columns.*.dup_key' => ['nullable', 'boolean'], 'custom' => ['nullable', 'array', 'max:30'], 'custom.*.label' => ['required', 'string', 'max:60'],
            'custom.*.type' => ['nullable', 'string', 'max:10'], 'custom.*.total' => ['nullable', 'string', 'max:10'], 'custom.*.options' => ['nullable', 'array']];
    }

    /** GET sales-tracker/catalogue — the preset columns and the industry packs to build a template from. */
    public function catalogue(): JsonResponse
    {
        $this->cid();
        return response()->json(['presets' => ColumnCatalogue::presets(), 'industries' => ColumnCatalogue::industries()]);
    }

    public function index(): JsonResponse
    {
        $cid = $this->cid();
        $this->templates->default($cid);
        return response()->json(['templates' => TrackerTemplate::where('company_id', $cid)->orderByDesc('is_default')->orderBy('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $cid = $this->cid();
        $d = $request->validate($this->rules());
        $t = $this->templates->create($cid, $d['name'], $d['columns'], $d['industry'] ?? null, $d['custom'] ?? [], (int) auth()->id());
        return response()->json(['template' => $t], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $cid = $this->cid();
        $t = TrackerTemplate::where('company_id', $cid)->findOrFail($id);
        $d = $request->validate($this->rules());
        return response()->json(['template' => $this->templates->update($t, $d['name'], $d['columns'], $d['industry'] ?? null, $d['custom'] ?? [])]);
    }

    public function destroy(int $id): JsonResponse
    {
        $cid = $this->cid();
        $t = TrackerTemplate::where('company_id', $cid)->findOrFail($id);
        abort_if($t->is_default, 422, 'The default template can not be deleted — make another one the default first.');
        abort_if($this->templates->inUse($t), 422, 'This template is used by a month’s sheet, so it can not be deleted.');
        $t->delete();
        return response()->json(['deleted' => true]);
    }

    public function makeDefault(int $id): JsonResponse
    {
        $cid = $this->cid();
        $t = TrackerTemplate::where('company_id', $cid)->findOrFail($id);
        $this->templates->makeDefault($t);
        return response()->json(['template' => $t->fresh()]);
    }
}
