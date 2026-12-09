<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\CrmSegment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Saved contact segments — a named, reusable dynamic filter over the company's
 * contacts (the "smart list" every CRM has).
 */
class SegmentController extends Controller
{
    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    private function scoped()
    {
        return CrmSegment::where('company_id', $this->companyId());
    }

    public function index(): JsonResponse
    {
        $segments = $this->scoped()
            ->where(fn ($q) => $q->where('is_shared', true)->orWhere('created_by', auth()->id()))
            ->orderBy('name')->get();

        // annotate with a live count
        $segments->each(fn ($s) => $s->contact_count = $this->query($s->filters ?? [])->count());

        return response()->json(['data' => $segments]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data['company_id'] = $this->companyId();
        $data['created_by'] = auth()->id();

        return response()->json(['data' => CrmSegment::create($data)], 201);
    }

    /** POST /crm/segments/sample — add a few example smart lists. */
    public function addSample(): JsonResponse
    {
        $n = \App\Modules\Crm\Support\SampleData::addSegments($this->companyId(), auth()->id());
        return response()->json(['added' => $n, 'message' => $n ? "Added {$n} sample segments — edit or delete them freely, or use \"Remove sample data\"." : 'Sample segments are already added.']);
    }

    /** DELETE /crm/segments/sample — remove only the sample segments. */
    public function removeSample(): JsonResponse
    {
        $n = \App\Modules\Crm\Support\SampleData::removeSegments($this->companyId());
        return response()->json(['removed' => $n, 'message' => $n ? "Removed {$n} sample segments." : 'There are no sample segments to remove.']);
    }

    /** A segment the caller may change: any shared one in the company, or their own private one. Someone else's private segment is "not found". */
    private function writable(int $id): CrmSegment
    {
        return $this->scoped()->where(fn ($q) => $q->where('is_shared', true)->orWhere('created_by', auth()->id()))->findOrFail($id);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $seg = $this->writable($id);
        $seg->update($this->validated($request, isUpdate: true, ignoreId: $seg->id));

        return response()->json(['data' => $seg->fresh()]);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->writable($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /**
     * POST /crm/segments/preview — run an ad-hoc (or saved) filter and return
     * the match count plus a sample.
     */
    public function preview(Request $request): JsonResponse
    {
        $request->validate($this->filterRules());
        $q = $this->query($this->cleanFilters($request->input('filters', [])));

        return response()->json([
            'count'  => (clone $q)->count(),
            'sample' => $q->latest('contacts.id')->limit(20)
                ->get(['contacts.id', 'contacts.name', 'contacts.phone', 'contacts.lead_stage', 'contacts.lead_score']),
        ]);
    }

    /**
     * Build the contact query for a filter set.
     *
     * @param array<string, mixed> $f
     */
    private function query(array $f): Builder
    {
        $f = $this->cleanFilters($f);   // saved and unsaved filters are read the same way, so equal filters always count the same
        $q = Contact::query()->where('contacts.company_id', $this->companyId())->whereNull('contacts.deleted_at');

        if (!empty($f['lead_stage'])) {
            $q->where('contacts.lead_stage', $f['lead_stage']);
        }
        if (isset($f['score_min']) && $f['score_min'] !== '') {
            $q->where('contacts.lead_score', '>=', (int) $f['score_min']);
        }
        if (array_key_exists('opted_in', $f) && $f['opted_in'] !== '' && $f['opted_in'] !== null) {
            $q->where('contacts.opted_in', filter_var($f['opted_in'], FILTER_VALIDATE_BOOL));
        }
        if (!empty($f['has_leads'])) {
            $q->where('contacts.total_leads_count', '>', 0);
        }
        if (!empty($f['last_message_days'])) {
            $q->where('contacts.last_message_at', '>=', now()->subDays((int) $f['last_message_days']));
        }
        if (!empty($f['label_ids']) && is_array($f['label_ids'])) {
            $ids = array_values(array_unique(array_map('intval', $f['label_ids'])));
            if (($f['label_match'] ?? 'any') === 'all') {   // every chosen label
                foreach ($ids as $lid) {
                    $q->whereIn('contacts.id', DB::table('contact_label_pivot')->where('contact_label_id', $lid)->select('contact_id'));
                }
            } else {                                         // any of the chosen labels
                $q->whereIn('contacts.id', DB::table('contact_label_pivot')->whereIn('contact_label_id', $ids)->select('contact_id'));
            }
        }
        if (!empty($f['source'])) {   // contacts that have a lead from this source
            $q->whereIn('contacts.id', DB::table('leads')->where('company_id', $this->companyId())->whereNull('deleted_at')->where('source', $f['source'])->select('contact_id'));
        }
        if (!empty($f['created_from'])) { $q->where('contacts.created_at', '>=', \Illuminate\Support\Carbon::parse($f['created_from'])->startOfDay()); }
        if (!empty($f['created_to']))   { $q->where('contacts.created_at', '<=', \Illuminate\Support\Carbon::parse($f['created_to'])->endOfDay()); }
        if (!empty($f['label_id'])) {
            $q->whereIn('contacts.id', DB::table('contact_label_pivot')->where('contact_label_id', (int) $f['label_id'])->select('contact_id'));   // sub-select, not a plucked list
        }

        return $q;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $isUpdate = false, ?int $ignoreId = null): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        $data = $request->validate([
            'name'        => [$req, 'string', 'max:120', \Illuminate\Validation\Rule::unique('crm_segments', 'name')->where('company_id', $this->companyId())->ignore($ignoreId)],
            'description' => ['nullable', 'string', 'max:255'],
            'is_shared'   => ['boolean'],
        ] + $this->filterRules($req), ['name.unique' => 'A segment with this name already exists.']);
        // read the filters from the request itself (validated() can leave an empty list out, and the column is NOT NULL → a raw database error)
        if (!$isUpdate || $request->has('filters')) {
            $data['filters'] = $this->cleanFilters($request->input('filters', []));   // only the known filters are stored
            // a segment with no filters would match everyone — ask for at least one instead of a database error
            if ($data['filters'] === []) {
                throw \Illuminate\Validation\ValidationException::withMessages(['filters' => 'Add at least one filter to save a segment.']);
            }
        }
        return $data;
    }

    /** What a segment filter may contain — anything else (or the wrong type, e.g. a list where a number belongs) is rejected, never run. */
    private function filterRules(string $req = 'sometimes'): array
    {
        return [
            'filters'                   => [$req === 'required' ? 'present' : 'nullable', 'array'],   // 'present': an empty list reaches the clear "add a filter" message below
            'filters.lead_stage'        => ['nullable', 'string', 'max:40'],
            'filters.score_min'         => ['nullable', 'integer', 'min:0', 'max:1000'],
            'filters.label_id'          => ['nullable', 'integer'],
            'filters.opted_in'          => ['nullable', 'boolean'],
            'filters.has_leads'         => ['nullable', 'boolean'],
            'filters.last_message_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'filters.label_ids'         => ['nullable', 'array', 'max:30'],
            'filters.label_ids.*'       => ['integer'],
            'filters.label_match'       => ['nullable', 'in:any,all'],
            'filters.source'            => ['nullable', 'string', 'max:40'],
            'filters.created_from'      => ['nullable', 'date'],
            'filters.created_to'        => ['nullable', 'date', 'after_or_equal:filters.created_from'],
        ];
    }

    /** @return array<string, mixed> only the known keys, with empty values dropped */
    private function cleanFilters(mixed $f): array
    {
        $f = is_array($f) ? \Illuminate\Support\Arr::only($f, ['lead_stage', 'score_min', 'label_id', 'label_ids', 'label_match', 'source', 'created_from', 'created_to', 'opted_in', 'has_leads', 'last_message_days']) : [];
        // drop blanks — but keep an explicit `false` for opted_in, otherwise an "Opted-out" segment loses its filter and matches everyone
        return array_filter($f, fn ($v, $k) => $v !== null && $v !== '' && $v !== [] && ($v !== false || $k === 'opted_in'), ARRAY_FILTER_USE_BOTH);
    }
}
