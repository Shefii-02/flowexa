<?php

namespace App\Modules\Contact\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ContactLabel;
use App\Modules\Contact\DTOs\CreateLabelDTO;
use App\Modules\Contact\DTOs\UpdateLabelDTO;
use App\Modules\Contact\Http\Requests\CreateLabelRequest;
use App\Modules\Contact\Http\Requests\UpdateLabelRequest;
use App\Modules\Contact\Http\Resources\LabelResource;
use App\Modules\Contact\Services\LabelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LabelController extends Controller
{
    public function index(): JsonResponse
    {
        $labels = ContactLabel::where('company_id', auth()->user()->company_id)
            ->withCount('contacts')
            ->orderBy('name')
            ->get();
        return response()->json(['labels' => $labels]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            // the column is 50 chars and (company, name) is unique — say so here instead of letting the database throw a 500
            'name'  => ['required', 'string', 'max:50', Rule::unique('contact_labels', 'name')->where('company_id', auth()->user()->company_id)],
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], ['name.unique' => 'A label with this name already exists.']);
        // check plan limit
        $limit = auth()->user()->company->plan?->max_labels;
        if ($limit !== null) {
            $count = ContactLabel::where('company_id', auth()->user()->company_id)->count();
            if ($count >= $limit) {
                return response()->json(['message' => "Label limit ({$limit}) reached on your plan."], 422);
            }
        }
        $label = ContactLabel::create([
            'company_id' => auth()->user()->company_id,
            'name'       => $d['name'],
            'color'      => $d['color'],
        ]);
        return response()->json(['label' => $label], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $label = ContactLabel::where('id', $id)
            ->where('company_id', auth()->user()->company_id)
            ->firstOrFail();
        $d = $request->validate([
            'name'  => ['sometimes', 'string', 'max:50', Rule::unique('contact_labels', 'name')->where('company_id', auth()->user()->company_id)->ignore($label->id)],
            'color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], ['name.unique' => 'A label with this name already exists.']);
        $label->update($d);
        return response()->json(['label' => $label->fresh()]);
    }

    /** Add contacts to a label (only this company's contacts; already-labelled ones are left alone). */
    public function addContacts(Request $request, int $id): JsonResponse
    {
        $label = $this->ownedLabel($id);
        $ids   = $this->ownedContactIds($request);
        $label->contacts()->syncWithoutDetaching($ids);
        return response()->json(['message' => count($ids) . ' contact(s) added to the label.', 'count' => $label->contacts()->count()]);
    }

    public function removeContacts(Request $request, int $id): JsonResponse
    {
        $label = $this->ownedLabel($id);
        $ids   = $this->ownedContactIds($request);
        $label->contacts()->detach($ids);
        return response()->json(['message' => count($ids) . ' contact(s) removed from the label.', 'count' => $label->contacts()->count()]);
    }

    private function ownedLabel(int $id): ContactLabel
    {
        return ContactLabel::where('id', $id)->where('company_id', auth()->user()->company_id)->firstOrFail();
    }

    private function ownedContactIds(Request $request): array
    {
        $d = $request->validate(['contact_ids' => ['required', 'array', 'min:1'], 'contact_ids.*' => ['integer']]);
        return \App\Models\Contact::where('company_id', auth()->user()->company_id)->whereIn('id', $d['contact_ids'])->pluck('id')->all();
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $label = ContactLabel::where('id', $id)
            ->where('company_id', auth()->user()->company_id)
            ->firstOrFail();
        $deleted = 0;
        if ($request->boolean('delete_contacts')) {
            // opt-in: also delete the contacts that carry this label (soft delete, this company's only)
            $label->contacts()->select('contacts.id')->chunkById(500, function ($chunk) use (&$deleted) {
                $deleted += \App\Models\Contact::whereIn('id', $chunk->pluck('id'))->delete();
            }, 'contacts.id', 'id');
        }
        // detach from all contacts first
        $label->contacts()->detach();
        $label->delete();
        return response()->json(['message' => $deleted ? "Label and {$deleted} contact(s) deleted." : 'Label deleted.', 'deleted_contacts' => $deleted]);
    }
}

// class LabelController extends Controller
// {
//     public function __construct(
//         private readonly LabelService $labelService,
//     ) {}

//     // ─── GET /labels ──────────────────────────────────────────────────────────
//     public function index(): JsonResponse
//     {
//         $labels = $this->labelService->list(auth()->user()->company_id);

//         return response()->json([
//             'labels' => LabelResource::collection($labels),
//         ]);
//     }

//     // ─── GET /labels/{id} ────────────────────────────────────────────────────
//     public function show(int $label): JsonResponse
//     {
//         $l = $this->labelService->show($label, auth()->user()->company_id);

//         return response()->json(['label' => new LabelResource($l)]);
//     }

//     // ─── POST /labels ─────────────────────────────────────────────────────────
//     public function store(CreateLabelRequest $request): JsonResponse
//     {
//         $label = $this->labelService->create(
//             companyId: auth()->user()->company_id,
//             dto:       CreateLabelDTO::fromRequest($request->validated()),
//         );

//         return response()->json([
//             'message' => 'Label created.',
//             'label'   => new LabelResource($label),
//         ], 201);
//     }

//     // ─── PUT /labels/{id} ────────────────────────────────────────────────────
//     public function update(UpdateLabelRequest $request, int $label): JsonResponse
//     {
//         $l = $this->labelService->update(
//             id:        $label,
//             companyId: auth()->user()->company_id,
//             dto:       UpdateLabelDTO::fromRequest($request->validated()),
//         );

//         return response()->json([
//             'message' => 'Label updated.',
//             'label'   => new LabelResource($l),
//         ]);
//     }

//     // ─── DELETE /labels/{id} ─────────────────────────────────────────────────
//     public function destroy(int $label): JsonResponse
//     {
//         $this->labelService->delete($label, auth()->user()->company_id);

//         return response()->json(['message' => 'Label deleted.']);
//     }
// }
