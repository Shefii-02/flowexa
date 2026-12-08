<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CrmDeal;
use App\Modules\Hr\Models\HrIncentive;
use App\Modules\Hr\Models\HrIncentiveRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DealController extends Controller
{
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
        $this->awardIncentiveIfWon($deal, false);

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
        $this->syncIncentive($deal->fresh(), $wasWon);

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
        if ($data['stage'] === 'lost' && trim((string) ($data['lost_reason'] ?? $deal->lost_reason)) === '') {
            throw \Illuminate\Validation\ValidationException::withMessages(['lost_reason' => 'Say why the deal was lost.']);
        }

        $wasWon = $deal->status === 'won';
        $status = CrmDeal::statusForStage($data['stage']);
        $deal->update([
            'stage'       => $data['stage'],
            'status'      => $status,
            'lost_reason' => $data['stage'] === 'lost' ? ($data['lost_reason'] ?? $deal->lost_reason) : null,
            'closed_at'   => in_array($status, ['won', 'lost'], true) ? ($deal->closed_at ?? now()) : null,
        ]);
        $this->syncIncentive($deal->fresh(), $wasWon);

        return response()->json(['data' => $deal->fresh()->load('contact:id,name,phone', 'owner:id,name')]);
    }

    public function destroy(int $id): JsonResponse
    {
        $deal = $this->scoped()->findOrFail($id);
        $this->pendingIncentives($deal)->delete();   // an incentive nobody has approved yet must not outlive its deal
        $deal->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** The deal's incentive rows that have not been approved or paid yet. */
    private function pendingIncentives(CrmDeal $deal)
    {
        return HrIncentive::where('company_id', $deal->company_id)->where('source_type', 'deal')->where('source_id', $deal->id)->where('status', 'pending');
    }

    /**
     * Keep the HR incentive in step with the deal: won → award it; no longer won (reopened or lost) → withdraw it while it is
     * still pending; still won but the value / owner / rule changed → refresh the pending amount. Approved or paid incentives are
     * never touched — that money is already committed.
     */
    private function syncIncentive(CrmDeal $deal, bool $wasWon): void
    {
        if ($wasWon && $deal->status !== 'won') {
            $this->pendingIncentives($deal)->delete();
            return;
        }
        if ($wasWon && $deal->status === 'won') {
            $pending = $this->pendingIncentives($deal)->first();
            $rule = $deal->incentive_rule_id ? HrIncentiveRule::where('company_id', $deal->company_id)->find($deal->incentive_rule_id) : null;
            if ($pending && $rule && $deal->owner_id && (float) $deal->value > 0) {
                $pending->update(['user_id' => $deal->owner_id, 'incentive_rule_id' => $rule->id, 'base_amount' => (float) $deal->value, 'amount' => $rule->amountFor((float) $deal->value), 'title' => "{$deal->title} — {$rule->name}"]);
            } elseif ($pending) {
                $pending->delete();   // owner, rule or value was removed — nothing left to pay on
            }
            return;
        }
        $this->awardIncentiveIfWon($deal, $wasWon);
    }

    /**
     * When a deal first becomes "won" and carries an incentive rule + owner +
     * value, drop a pending incentive into the HR ledger for that staff member.
     */
    private function awardIncentiveIfWon(CrmDeal $deal, bool $wasWon): void
    {
        if ($wasWon || $deal->status !== 'won' || !$deal->incentive_rule_id || !$deal->owner_id || (float) $deal->value <= 0) {
            return;
        }
        if (HrIncentive::where('source_type', 'deal')->where('source_id', $deal->id)->exists()) {
            return;
        }

        $rule = HrIncentiveRule::where('company_id', $deal->company_id)->find($deal->incentive_rule_id);
        if (!$rule) {
            return;
        }

        HrIncentive::create([
            'company_id'        => $deal->company_id,
            'user_id'           => $deal->owner_id,
            'incentive_rule_id' => $rule->id,
            'source_type'       => 'deal',
            'source_id'         => $deal->id,
            'title'             => "{$deal->title} — {$rule->name}",
            'base_amount'       => (float) $deal->value,
            'amount'            => $rule->amountFor((float) $deal->value),
            'earned_on'         => now()->toDateString(),
            'status'            => 'pending',
        ]);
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
