<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CrmDeal;
use App\Modules\Crm\Services\DealService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DealController extends Controller
{
    public function __construct(private readonly DealService $deals) {}

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function scoped()
    {
        return CrmDeal::where('company_id', $this->companyId());
    }

    public function index(Request $request): JsonResponse
    {
        $deals = $this->scoped()
            ->with(['contact:id,name,phone', 'owner:id,name'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('stage'), fn ($q) => $q->where('stage', $request->string('stage')))
            ->when($request->filled('owner_id'), fn ($q) => $q->where('owner_id', $request->integer('owner_id')))
            ->when($request->filled('q'), fn ($q) => $q->where('title', 'like', '%' . $request->string('q') . '%'))
            ->orderBy('sort_order')->orderByDesc('id')
            ->get();

        return response()->json(['data' => $deals]);
    }

    /** Kanban: deals grouped by stage + per-stage totals. */
    public function board(): JsonResponse
    {
        $deals = $this->scoped()->with(['contact:id,name,phone', 'owner:id,name'])
            ->orderBy('sort_order')->orderByDesc('id')->get()->groupBy('stage');

        $columns = collect(CrmDeal::STAGES)->map(fn ($stage) => [
            'stage' => $stage,
            'count' => $deals->get($stage)?->count() ?? 0,
            'value' => (float) ($deals->get($stage)?->sum('value') ?? 0),
            'deals' => $deals->get($stage)?->values() ?? [],
        ]);

        return response()->json(['data' => $columns]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['company_id'] = $this->companyId();
        $data['owner_id'] ??= auth()->id();   // whoever creates a deal owns it unless someone else is picked
        $data['status'] = CrmDeal::statusForStage($data['stage'] ?? 'new');
        if (in_array($data['status'], ['won', 'lost'], true)) {
            $data['closed_at'] = now();
        }

        $deal = CrmDeal::create($data);
        $this->deals->awardIncentiveIfWon($deal, false);

        return response()->json(['data' => $deal->load('contact:id,name,phone', 'owner:id,name')], 201);
    }

    /** POST /crm/deals/sample — add a few example deals across the pipeline (once). */
    public function addSample(): JsonResponse
    {
        $n = \App\Modules\Crm\Support\SampleData::addDeals($this->companyId());
        return response()->json(['added' => $n, 'message' => $n ? "Added {$n} sample deals — edit or delete them freely, or use \"Remove sample data\"." : 'Sample deals are already added.']);
    }

    /** DELETE /crm/deals/sample — remove only the sample deals (never a real one). */
    public function removeSample(): JsonResponse
    {
        $n = \App\Modules\Crm\Support\SampleData::removeDeals($this->companyId());
        return response()->json(['removed' => $n, 'message' => $n ? "Removed {$n} sample deals." : 'There are no sample deals to remove.']);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => $this->scoped()->with('contact', 'owner:id,name', 'tasks')->findOrFail($id)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $deal = $this->scoped()->findOrFail($id);
        $data = $this->validated($request, isUpdate: true);

        $wasWon = $deal->status === 'won';

        if (array_key_exists('stage', $data) && $data['stage'] === null) {
            unset($data['stage']);   // a null stage means "unchanged", never "no stage"
        }
        if (array_key_exists('stage', $data)) {
            $data['status'] = CrmDeal::statusForStage($data['stage']);
            $data['closed_at'] = in_array($data['status'], ['won', 'lost'], true) ? ($deal->closed_at ?? now()) : null;
        }

        $deal->update($data);
        $this->deals->syncIncentive($deal->fresh(), $wasWon);

        return response()->json(['data' => $deal->fresh()->load('contact:id,name,phone', 'owner:id,name')]);
    }

    /** PATCH /crm/deals/{id}/stage — used by the Kanban move. */
    public function moveStage(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'stage'       => ['required', Rule::in(CrmDeal::STAGES)],
            'lost_reason' => ['nullable', 'string', 'max:200'],
        ]);
        $deal = $this->scoped()->findOrFail($id);
        $deal = $this->deals->moveStage($deal, $data['stage'], $data['lost_reason'] ?? null);

        return response()->json(['data' => $deal->load('contact:id,name,phone', 'owner:id,name')]);
    }

    public function destroy(int $id): JsonResponse
    {
        $deal = $this->scoped()->findOrFail($id);
        $this->deals->dropPendingIncentives($deal);   // an incentive nobody has approved yet must not outlive its deal
        $deal->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $isUpdate = false): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        $lost = $request->input('stage') === 'lost';
        return $request->validate([
            'title'               => [$req, 'string', 'max:200'],
            'incentive_rule_id'   => ['nullable', 'integer', Rule::exists('hr_incentive_rules', 'id')->where('company_id', $this->companyId())],
            'contact_id'          => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $this->companyId())],
            'owner_id'            => ['nullable', 'integer', Rule::exists('users', 'id')->where('company_id', $this->companyId())],
            'value'               => ['nullable', 'numeric', 'min:0'],
            'currency'            => ['nullable', 'string', 'size:3'],
            'stage'               => ['nullable', Rule::in(CrmDeal::STAGES)],
            'expected_close_date' => ['nullable', 'date'],
            'source'              => ['nullable', 'string', 'max:60'],
            'lost_reason'         => [$lost ? 'required' : 'nullable', 'string', 'max:200'],   // a lost deal says why (used by the lost-reasons breakdown)
            'notes'               => ['nullable', 'string'],
        ]);
    }
}
