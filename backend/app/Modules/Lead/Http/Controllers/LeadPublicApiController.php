<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadApiToken;
use App\Modules\Catalog\LeadIntake;
use App\Modules\Lead\DTOs\CreateNoteDTO;
use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use App\Modules\Lead\Exceptions\LeadException;
use App\Modules\Lead\Http\Requests\LeadFilterRequest;
use App\Modules\Lead\Services\LeadPriorityService;
use App\Modules\Lead\Services\LeadService;
use App\Modules\Lead\Services\LeadStageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The public Lead API — what another system calls with `Authorization: Bearer <token>` (middleware `lead.api`).
 *   GET    /api/v1/public/leads/meta          stages, priorities, categories and sources a call may use
 *   GET    /api/v1/public/leads               list (filters + paging)                       leads:read
 *   GET    /api/v1/public/leads/{id}          one lead                                       leads:read
 *   POST   /api/v1/public/leads               create (or return the open lead of that phone) leads:write
 *   PATCH  /api/v1/public/leads/{id}          change stage / priority / category / notes / owner   leads:write
 *   POST   /api/v1/public/leads/{id}/notes    add a note                                     leads:write
 * Every call is limited to the token's own company.
 */
class LeadPublicApiController extends Controller
{
    public function __construct(private readonly LeadService $leads, private readonly LeadIntake $intake) {}

    private function token(Request $r): LeadApiToken { return $r->attributes->get('lead_api_token'); }

    private function cid(Request $r): int { return (int) $this->token($r)->company_id; }

    private function note(Request $r, string $text): void { $r->attributes->set('lead_api_note', $text); }

    /** The lead as the API shows it. */
    private function shape(Lead $l): array
    {
        $l->loadMissing('contact:id,name,phone,email', 'assignedTo:id,name');

        return [
            'id' => $l->id, 'name' => $l->contact?->name, 'phone' => $l->contact?->phone, 'email' => $l->contact?->email,
            'stage' => $l->stage, 'priority' => $l->priority, 'category' => $l->category, 'categories' => $l->categoryNames(),
            'source' => $l->source, 'origin' => $l->origin_label, 'notes' => $l->notes,
            'assigned_to' => $l->assignedTo ? ['id' => $l->assignedTo->id, 'name' => $l->assignedTo->name] : null,
            'sale_value' => $l->sale_value !== null ? (float) $l->sale_value : null,
            'created_at' => $l->created_at?->toIso8601String(), 'enrolled_at' => $l->enrolled_at?->toIso8601String(), 'lost_at' => $l->lost_at?->toIso8601String(),
        ];
    }

    public function meta(Request $r): JsonResponse
    {
        $cid = $this->cid($r); $t = $this->token($r);

        return response()->json(['data' => [
            'stages' => LeadStageService::all($cid)->map(fn ($s) => ['key' => $s->key, 'label' => $s->label, 'type' => $s->type])->values(),
            'priorities' => LeadPriorityService::all($cid)->map(fn ($p) => ['key' => $p->key, 'label' => $p->label])->values(),
            'categories' => DB::table('lead_categories')->where('company_id', $cid)->where('is_active', true)->orderBy('name')->pluck('name')->values(),
            'sources' => array_keys(config('lead_sources', [])),
            'token' => ['name' => $t->name, 'scopes' => $t->scopes, 'default_source' => $t->default_source, 'expires_at' => $t->expires_at?->toIso8601String()],
        ]]);
    }

    public function index(LeadFilterRequest $request): JsonResponse
    {
        $page = $this->leads->list($this->cid($request), (int) auth()->id(), true, LeadFilterDTO::fromRequest($request->validated()));
        $this->note($request, $page->total() . ' lead(s)');

        return response()->json(['data' => $page->getCollection()->map(fn ($l) => $this->shape($l))->values(), 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $lead = $this->leads->show($id, $this->cid($request), (int) auth()->id(), true);
        $this->note($request, "lead {$id}");

        return response()->json(['data' => $this->shape($lead)]);
    }

    public function store(Request $request): JsonResponse
    {
        $t = $this->token($request); $cid = $this->cid($request);
        $d = $request->validate([
            'phone' => ['required', 'string', 'max:30'], 'name' => ['nullable', 'string', 'max:150'], 'email' => ['nullable', 'email', 'max:150'],
            'source' => ['nullable', 'string', 'max:30'], 'origin' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:100'], 'priority' => ['nullable', 'string', 'max:10'], 'notes' => ['nullable', 'string', 'max:1000'],
            'assigned_to' => ['nullable', 'integer'], 'reference' => ['nullable', 'string', 'max:100'],
        ]);

        // the number: digits only; a plain 10-digit number gets the token's country code
        $digits = preg_replace('/\D+/', '', $d['phone']);
        if ($t->default_country_code && strlen($digits) === 10) { $digits = $t->default_country_code . $digits; }
        if (strlen($digits) < 8) { return response()->json(['message' => 'Validation failed', 'errors' => ['phone' => ['Enter a valid phone number with country code.']]], 422); }

        $category = $d['category'] ?? $t->default_category;
        if ($category && ! DB::table('lead_categories')->where('company_id', $cid)->where('name', $category)->exists()) {
            return response()->json(['message' => 'Validation failed', 'errors' => ['category' => ["Unknown category “{$category}”. Use GET /public/leads/meta for the list."]]], 422);
        }
        $priority = $d['priority'] ?? $t->default_priority;
        if ($priority && ! in_array($priority, LeadPriorityService::keys($cid), true)) {
            return response()->json(['message' => 'Validation failed', 'errors' => ['priority' => ['Unknown priority. Use GET /public/leads/meta for the list.']]], 422);
        }
        $owner = $d['assigned_to'] ?? $t->default_assign_to;
        if ($owner && ! DB::table('users')->where('company_id', $cid)->where('id', $owner)->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Validation failed', 'errors' => ['assigned_to' => ['That user does not exist in this company.']]], 422);
        }

        $company = \App\Models\Company::findOrFail($cid);
        $existed = ($c = Contact::where('company_id', $cid)->where('phone', $digits)->first())
            ? Lead::where('company_id', $cid)->where('contact_id', $c->id)->whereNotIn('stage', ['enrolled', 'lost'])->exists() : false;

        $notes = trim(($d['notes'] ?? '') . (isset($d['reference']) ? "\nRef: {$d['reference']}" : ''));
        $res = $this->intake->capture($company, ['phone' => $digits, 'name' => $d['name'] ?? null, 'email' => $d['email'] ?? null] + ($notes !== '' ? ['notes' => $notes] : []),
            $d['source'] ?? $t->default_source ?: 'api', null, 'api_token', $t->id, $d['origin'] ?? $t->name);

        if (! empty($res['held'])) {
            $this->note($request, 'held: source switched off');
            return response()->json(['message' => 'Received, but this lead source is switched off for the company — the contact is held for review.', 'held' => true], 202);
        }
        $lead = $res['lead'];
        if (! $lead) { return response()->json(['message' => 'The lead could not be created.'], 422); }

        if (! $existed) {   // a new lead: apply what the caller (or the token) asked for
            $patch = array_filter(['priority' => $priority, 'notes' => $notes !== '' ? $notes : null]);
            if ($patch) { $lead->update($patch); }
            if ($category) { app(\App\Services\LeadCategorizer::class)->replace($lead, [$category]); }
            if ($owner) { $lead = app(\App\Modules\Lead\Repositories\LeadRepository::class)->assign($lead, (int) $owner, (int) auth()->id()); }
        }
        $this->note($request, ($existed ? 'existing lead ' : 'created lead ') . $lead->id);

        return response()->json(['message' => $existed ? 'This phone number already has an open lead — it was returned unchanged.' : 'Lead created.', 'duplicate' => $existed, 'data' => $this->shape($lead->fresh())], $existed ? 200 : 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $cid = $this->cid($request);
        $d = $request->validate([
            'stage' => ['nullable', Rule::in(LeadStageService::keys($cid))], 'priority' => ['nullable', Rule::in(LeadPriorityService::keys($cid))],
            'category' => ['nullable', 'string', 'max:100'], 'notes' => ['nullable', 'string', 'max:1000'], 'reason' => ['nullable', 'string', 'max:500'],
            'sale_value' => ['nullable', 'numeric', 'min:0'], 'assigned_to' => ['nullable', 'integer'],
        ]);
        if (! empty($d['category']) && ! DB::table('lead_categories')->where('company_id', $cid)->where('name', $d['category'])->exists()) {
            return response()->json(['message' => 'Validation failed', 'errors' => ['category' => ['Unknown category.']]], 422);
        }
        try {
            $lead = $this->leads->update($id, $cid, (int) auth()->id(), true, UpdateLeadDTO::fromRequest($d));
            if (! empty($d['assigned_to'])) {
                abort_unless(DB::table('users')->where('company_id', $cid)->where('id', $d['assigned_to'])->where('is_active', true)->exists(), 422, 'That user does not exist in this company.');
                $lead = app(\App\Modules\Lead\Repositories\LeadRepository::class)->assign($lead, (int) $d['assigned_to'], (int) auth()->id());
            }
        } catch (LeadException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->getErrorCode()], 422);   // e.g. a reason is needed to close a lead
        }
        $this->note($request, "updated lead {$id}");

        return response()->json(['message' => 'Lead updated.', 'data' => $this->shape($lead->fresh())]);
    }

    public function addNote(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['content' => ['required', 'string', 'max:2000']]);
        $this->leads->addNote($id, $this->cid($request), (int) auth()->id(), true, CreateNoteDTO::fromRequest($d));
        $this->note($request, "note on lead {$id}");

        return response()->json(['message' => 'Note added.'], 201);
    }
}
