<?php

namespace App\Modules\Contact\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\Lead;
use App\Modules\Contact\DTOs\ContactFilterDTO;
use App\Modules\Contact\DTOs\CreateContactDTO;
use App\Modules\Contact\DTOs\ImportContactDTO;
use App\Modules\Contact\DTOs\UpdateContactDTO;
use App\Modules\Contact\Http\Requests\ContactFilterRequest;
use App\Modules\Contact\Http\Requests\CreateContactRequest;
use App\Modules\Contact\Http\Requests\ImportContactRequest;
use App\Modules\Contact\Http\Requests\SyncLabelsRequest;
use App\Modules\Contact\Http\Requests\UpdateContactRequest;
use App\Modules\Contact\Http\Resources\ContactCollection;
use App\Modules\Contact\Http\Resources\ContactResource;
use App\Modules\Contact\Http\Resources\ImportResultResource;
use App\Modules\Contact\Services\ContactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContactController extends Controller
{
    public function __construct(
        private readonly ContactService $contactService,
    ) {}

    // ─── GET /contacts ────────────────────────────────────────────────────────
    public function index(ContactFilterRequest $request): JsonResponse
    {
        $paginator = $this->contactService->list(
            companyId: auth()->user()->company_id,
            filter: ContactFilterDTO::fromRequest($request->validated()),
        );

        $this->markBlocked($paginator->getCollection(), (int) auth()->user()->company_id);
        return (new ContactCollection($paginator))->response();
    }

    /** Sets blocked_entry_id on contacts whose number is on the blacklist (one query for the page) so the list can show a Blocked badge. */
    private function markBlocked($contacts, int $companyId): void
    {
        $digits = $contacts->mapWithKeys(fn ($c) => [$c->id => preg_replace('/\D/', '', (string) $c->phone)])->filter();
        if ($digits->isEmpty()) { return; }
        $hit = \App\Models\MessageBlacklist::where('company_id', $companyId)->whereIn('phone', $digits->unique()->values())->pluck('id', 'phone');
        foreach ($contacts as $c) { $d = $digits[$c->id] ?? null; $c->setAttribute('blocked_entry_id', $d ? ($hit[$d] ?? null) : null); }
    }

    // ─── POST /contacts/{id}/block  ·  POST /contacts/{id}/unblock — one click, no retyping the number ───
    public function block(int $contact): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $c = Contact::where('company_id', $cid)->findOrFail($contact);
        $digits = preg_replace('/\D/', '', (string) $c->phone);
        if (strlen($digits) < 7) { return response()->json(['message' => 'This contact has no real phone number to block.'], 422); }
        \App\Models\MessageBlacklist::firstOrCreate(['company_id' => $cid, 'phone' => $digits], ['reason' => 'Blocked from contact view', 'created_by' => auth()->id()]);
        return response()->json(['message' => 'Blocked — messages from this number are ignored.']);
    }

    public function unblock(int $contact): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        $c = Contact::where('company_id', $cid)->findOrFail($contact);
        \App\Models\MessageBlacklist::where('company_id', $cid)->where('phone', preg_replace('/\D/', '', (string) $c->phone))->delete();
        return response()->json(['message' => 'Unblocked.']);
    }

    // ─── GET /contacts/{id} ───────────────────────────────────────────────────
    public function show(int $contact): JsonResponse
    {
        $c = $this->contactService->show($contact, auth()->user()->company_id);
        $this->markBlocked(collect([$c]), (int) auth()->user()->company_id);

        return response()->json(['contact' => new ContactResource($c)]);
    }

    // ─── POST /contacts ───────────────────────────────────────────────────────
    public function store(CreateContactRequest $request): JsonResponse
    {
        $contact = $this->contactService->create(
            companyId: auth()->user()->company_id,
            dto: CreateContactDTO::fromRequest($request->validated()),
        );

        \App\Models\Contact::whereKey($contact->id)->update(['created_by' => auth()->id()]);   // so the person who added it keeps seeing it
        return response()->json([
            'message' => 'Contact created.',
            'contact' => new ContactResource($contact),
        ], 201);
    }

    // ─── PUT /contacts/{id} ───────────────────────────────────────────────────
    public function update(UpdateContactRequest $request, int $contact): JsonResponse
    {

        Log::info('Updating contact with data: ' . json_encode($request->validated()));
        $c = $this->contactService->update(
            id: $contact,
            companyId: auth()->user()->company_id,
            dto: UpdateContactDTO::fromRequest($request->validated()),
        );

        return response()->json([
            'message' => 'Contact updated.',
            'contact' => new ContactResource($c),
        ]);
    }

    // ─── POST /contacts/{id}/labels ───────────────────────────────────────────
    public function syncLabels(SyncLabelsRequest $request, int $contact): JsonResponse
    {
        $c = $this->contactService->syncLabels(
            id: $contact,
            companyId: auth()->user()->company_id,
            labelIds: $request->validated('label_ids'),
        );

        return response()->json([
            'message' => 'Labels synced.',
            'contact' => new ContactResource($c),
        ]);
    }

    // ─── DELETE /contacts/{id}/labels/{label} ─────────────────────────────────
    public function removeLabel(int $contact, int $label): JsonResponse
    {
        $c = $this->contactService->removeLabel(
            contactId: $contact,
            companyId: auth()->user()->company_id,
            labelId: $label
        );

        return response()->json([
            'message' => 'Label removed.',
            'contact' => new ContactResource($c),
        ]);
    }

    // ─── PATCH /contacts/{id}/opt-out ─────────────────────────────────────────
    public function optOut(int $contact): JsonResponse
    {
        $c = $this->contactService->optOut($contact, auth()->user()->company_id);

        return response()->json([
            'message'  => 'Contact opted out.',
            'opted_in' => false,
        ]);
    }

    // ─── PATCH /contacts/{id}/opt-in ──────────────────────────────────────────
    public function optIn(int $contact): JsonResponse
    {
        $c = $this->contactService->optIn($contact, auth()->user()->company_id);

        return response()->json([
            'message'  => 'Contact opted in.',
            'opted_in' => true,
        ]);
    }

    // ─── GET /contacts/{id}/leads ────────────────────────────────────────────
    // Leads for this contact, each with its recent activity timeline (lead_events).
    public function leads(int $contact): JsonResponse
    {
        $companyId = auth()->user()->company_id;
        $this->contactService->show($contact, $companyId); // 404s if not this company's contact

        $leads = Lead::where('company_id', $companyId)
            ->where('contact_id', $contact)
            ->with(['assignedTo:id,name', 'events' => fn ($q) => $q->with('user:id,name')->latest()->limit(20)])
            ->latest()
            ->get()
            ->map(fn (Lead $l) => [
                'id'          => $l->id,
                'stage'       => $l->stage,
                'priority'    => $l->priority,
                'category'    => $l->category,
                'source'      => $l->source,
                'notes'       => $l->notes,
                'assigned_to' => $l->assignedTo?->name,
                'created_at'  => $l->created_at?->toIso8601String(),
                'activities'  => $l->events->map(fn ($e) => [
                    'id'         => $e->id,
                    'event'      => $e->event,
                    'payload'    => $e->payload,
                    'by'         => $e->user?->name,
                    'created_at' => $e->created_at?->toIso8601String(),
                ]),
            ]);

        return response()->json(['leads' => $leads]);
    }

    // ─── GET /contacts/{id}/campaigns ────────────────────────────────────────
    // Broadcast campaigns this contact was included in + their per-recipient status.
    public function campaigns(int $contact): JsonResponse
    {
        $companyId = auth()->user()->company_id;
        $this->contactService->show($contact, $companyId);

        $rows = CampaignContact::where('contact_id', $contact)
            ->whereHas('campaign', fn ($q) => $q->where('company_id', $companyId))
            ->with('campaign:id,name,created_at')
            ->latest()
            ->get()
            ->map(fn (CampaignContact $cc) => [
                'campaign_id'   => $cc->campaign_id,
                'campaign_name' => $cc->campaign?->name ?? "Campaign #{$cc->campaign_id}",
                'status'        => $cc->status,
                'failed_reason' => $cc->failed_reason,
                'sent_at'       => $cc->sent_at?->toIso8601String(),
                'delivered_at'  => $cc->delivered_at?->toIso8601String(),
                'read_at'       => $cc->read_at?->toIso8601String(),
            ]);

        return response()->json(['campaigns' => $rows]);
    }

    // ─── DELETE /contacts/{id} ────────────────────────────────────────────────
    public function destroy(Request $request, int $contact): JsonResponse
    {
        $cid = (int) auth()->user()->company_id;
        // deleting a contact leaves its deals pointing at nobody and hides its leads — say so first; only an explicit yes (confirm_linked) goes ahead
        if (!$request->boolean('confirm_linked')) {
            $deals = \App\Models\CrmDeal::where('company_id', $cid)->where('contact_id', $contact)->where('status', 'open')->count();
            $leads = Lead::where('company_id', $cid)->where('contact_id', $contact)->whereNotIn('stage', ['enrolled', 'lost'])->count();
            if ($deals || $leads) {
                return response()->json(['message' => 'This contact has ' . implode(' and ', array_filter([$deals ? "{$deals} open deal(s)" : null, $leads ? "{$leads} open lead(s)" : null])) . '. Deleting the contact leaves them without a person. Delete anyway?',
                    'error_code' => 'contact_has_open_work', 'open_deals' => $deals, 'open_leads' => $leads], 409);
            }
        }
        $this->contactService->delete($contact, $cid);

        return response()->json(['message' => 'Contact deleted.']);
    }

    // ─── POST /contacts/bulk-delete ───────────────────────────────────────────
    // { ids: [..] } deletes those contacts; { all_matching: true, ...list filters } deletes every contact the filters match.
    public function bulkDestroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids'          => ['required_without:all_matching', 'array', 'max:1000'],
            'ids.*'        => ['integer'],
            'all_matching' => ['sometimes', 'boolean'],
        ]);

        $companyId = auth()->user()->company_id;
        $filter = $request->boolean('all_matching')
            ? ContactFilterDTO::fromRequest(\Illuminate\Support\Facades\Validator::make($request->except(['ids', 'all_matching']), (new ContactFilterRequest())->rules())->validate())
            : null;

        $count = $this->contactService->bulkDelete($companyId, $filter ? null : array_map('intval', $data['ids']), $filter);

        $skipped = $this->contactService->skippedWithDeals();
        return response()->json(['message' => "{$count} contact(s) deleted." . ($skipped ? " {$skipped} skipped — they have open deals." : ''), 'deleted' => $count, 'skipped' => $skipped]);
    }

    // ─── POST /contacts/import ────────────────────────────────────────────────
    public function import(ImportContactRequest $request): JsonResponse
    {
        $file    = $request->file('file');
        $path    = $file->store('imports/' . auth()->user()->company_id, 'local');

        $result  = $this->contactService->import(
            companyId: auth()->user()->company_id,
            dto: ImportContactDTO::fromRequest($request->validated(), $path),
        );

        return response()->json([
            'message' => "Import complete: {$result->imported} imported, {$result->skipped} skipped.",
            'result'  => ImportResultResource::toArray($result),
        ]);
    }

    // ─── POST /contacts/by-labels ─────────────────────────────────────────────
    // Returns contacts that have ANY of the given label IDs, with their phone numbers.
    // Used by Message Sender to expand label recipients into individual contacts.
    public function byLabels(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label_ids' => 'required|array',
            'label_ids.*' => 'integer',
        ]);

        $companyId = auth()->user()->company_id;
        $labelIds  = $data['label_ids'];

        // Contacts → labels is a many-to-many through contact_label_pivot.
        $contacts = Contact::where('company_id', $companyId)
            ->whereHas('labels', fn($q) => $q->whereIn('contact_labels.id', $labelIds))
            ->select('id', 'name', 'phone')
            ->get();

        return response()->json(['data' => $contacts]);
    }

    // ─── GET /contacts/export ─────────────────────────────────────────────────
    public function export(ContactFilterRequest $request): StreamedResponse
    {
        $path = $this->contactService->export(
            companyId: auth()->user()->company_id,
            filter: ContactFilterDTO::fromRequest($request->validated()),
        );

        return Storage::download($path, 'contacts.csv');
    }

    // ─── GET /contacts/{contact}/compare/{other} — both contacts side by side ──
    public function compare(int $contact, int $other): JsonResponse
    {
        $cid = auth()->user()->company_id;
        $a = \App\Models\Contact::withTrashed()->where('company_id', $cid)->findOrFail($contact);
        $b = \App\Models\Contact::withTrashed()->where('company_id', $cid)->findOrFail($other);
        $svc = app(\App\Modules\Contact\Services\ContactMergeService::class);
        return response()->json(['this' => $svc->summary($a), 'other' => $svc->summary($b)]);
    }

    // ─── POST /contacts/{contact}/merge { into_contact_id } — fold this contact into another ──
    public function merge(\Illuminate\Http\Request $request, int $contact): JsonResponse
    {
        $d = $request->validate(['into_contact_id' => ['required', 'integer']]);
        $cid = auth()->user()->company_id;
        $from = \App\Models\Contact::where('company_id', $cid)->findOrFail($contact);
        $into = \App\Models\Contact::where('company_id', $cid)->findOrFail($d['into_contact_id']);
        $r = app(\App\Modules\Contact\Services\ContactMergeService::class)->merge($from, $into, $cid);
        return response()->json(['message' => "Merged into {$into->name}. Everything they had now sits on the other contact.", 'moved' => $r['moved'], 'into_contact_id' => $into->id]);
    }
}
