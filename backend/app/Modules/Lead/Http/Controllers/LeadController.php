<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Lead\DTOs\AssignLeadDTO;
use App\Modules\Lead\DTOs\BulkAssignDTO;
use App\Modules\Lead\DTOs\CreateLeadDTO;
use App\Modules\Lead\DTOs\CreateNoteDTO;
use App\Modules\Lead\DTOs\ImportLeadDTO;
use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use App\Modules\Lead\Http\Requests\AssignLeadRequest;
use App\Modules\Lead\Http\Requests\BulkAssignRequest;
use App\Modules\Lead\Http\Requests\CreateLeadRequest;
use App\Modules\Lead\Http\Requests\CreateNoteRequest;
use App\Modules\Lead\Http\Requests\ImportLeadRequest;
use App\Modules\Lead\Http\Requests\LeadFilterRequest;
use App\Modules\Lead\Http\Requests\UpdateLeadRequest;
use App\Modules\Lead\Http\Resources\LeadCollection;
use App\Modules\Lead\Http\Resources\LeadResource;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadController extends Controller
{
    public function __construct(private readonly LeadService $leadService) {}

    private function canViewAll(): bool
    {
        return auth()->user()->hasPermission('leads.view_all');
    }

    public function index(LeadFilterRequest $request): JsonResponse
    {
        $paginator = $this->leadService->list(
            auth()->user()->company_id, auth()->id(), $this->canViewAll(),
            LeadFilterDTO::fromRequest($request->validated())
        );
        return (new LeadCollection($paginator))->response();
    }

    // Unpaginated leads (id/name/phone) matching the filters — feeds the wa-chat
    // message-sender "Lead" recipient tab, which resolves a from/to date range
    // straight to a phone list rather than picking leads one by one.
    public function recipients(LeadFilterRequest $request): JsonResponse
    {
        $leads = $this->leadService->recipients(
            auth()->user()->company_id, auth()->id(), $this->canViewAll(),
            LeadFilterDTO::fromRequest($request->validated())
        );

        return response()->json(['data' => $leads->map(fn($l) => [
            'id'    => $l->id,
            'name'  => $l->contact?->name,
            'phone' => $l->contact?->phone,
        ])->filter(fn($r) => $r['phone'])->values()]);
    }

    public function show(int $lead): JsonResponse
    {
        $l = $this->leadService->show($lead, auth()->user()->company_id, auth()->id(), $this->canViewAll());
        return response()->json(['lead' => new LeadResource($l), 'purchase_amount' => $l->stage === 'enrolled' ? $l->purchaseAmount() : null]);   // what the customer paid at purchase (first payment for installments)
    }

    public function store(CreateLeadRequest $request): JsonResponse
    {
        $data = $request->validated();
        $company = auth()->user()->company;
        // a chosen number / account / campaign: it must be one of THIS company's (and one this person may use); the source and label follow from it
        if (!empty($data['origin_type'])) {
            $hit = $this->originOptions($company)->first(fn ($o) => $o['type'] === $data['origin_type'] && $o['id'] === (int) $data['origin_id']);
            abort_unless($hit, 422, 'That lead origin was not found.');
            $data['source'] = $hit['source'];
            $data['origin_label'] = $hit['label'];
        }
        // someone who only sees their own leads must own the lead they add — otherwise it would vanish from their own list
        if (empty($data['assigned_to']) && !$this->canViewAll()) { $data['assigned_to'] = auth()->id(); }
        // several categories: the first is the primary one (leads.category); the rest are linked after the lead exists
        $cats = array_values(array_filter($data['categories'] ?? [], 'strlen'));
        if ($cats) { $data['category'] = $cats[0]; }
        // labels picked on the form join the customer's own — even when the number already existed, and even when it then turns out they already have this lead
        if (!empty($data['label_ids'])) {
            \App\Models\Contact::where('company_id', $company->id)->whereKey($data['contact_id'])->first()?->labels()->syncWithoutDetaching($data['label_ids']);
        }
        try {
            $lead = $this->leadService->create($company->id, CreateLeadDTO::fromRequest($data));
        } catch (\App\Modules\Lead\Exceptions\LeadException $e) {
            // The customer already has an open lead: say WHICH one, who owns it and whether this user may open it, so the app can offer
            // "open that lead?" and warn when it is somebody else's — instead of just refusing.
            if ($e->getErrorCode() === 'duplicate_lead') {
                $existing = $this->existingLeadInfo($company->id, (int) $data['contact_id'], isset($data['listing_id']) ? (int) $data['listing_id'] : null);
                return response()->json(['message' => $e->getMessage(), 'error_code' => 'duplicate_lead', 'existing_lead' => $existing], 422);
            }
            throw $e;
        }
        if (count($cats) > 0) { app(\App\Services\LeadCategorizer::class)->replace($lead, $cats); }
        return response()->json(['message' => 'Lead created.', 'assign_note' => $lead->getAttribute('assign_note'), 'lead' => new LeadResource($lead)], 201);
    }

    /** The contact's open lead as the duplicate warning needs it: id, stage, owner, whether it is this user's, and whether this user may open it. */
    private function existingLeadInfo(int $companyId, int $contactId, ?int $listingId): ?array
    {
        $existing = app(\App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface::class)->findOpenForItem($contactId, $companyId, $listingId);
        if (!$existing) { return null; }
        $me = auth()->user();
        $unowned = $existing->assigned_to === null;   // nobody owns it yet: the user may take it (claim) and open it
        $canView = true;
        try { $this->leadService->show($existing->id, $companyId, $me->id, $this->canViewAll()); } catch (\Throwable $e) { $canView = $unowned; }
        $owner = $existing->assigned_to ? \App\Models\User::find($existing->assigned_to, ['id', 'name']) : null;

        return [
            'id' => $existing->id, 'stage' => $existing->stage, 'category' => $existing->category, 'item' => $existing->listing_id ? \App\Models\Listing::where('id', $existing->listing_id)->value('title') : null, 'created_at' => $existing->created_at?->toIso8601String(),
            'assigned_to' => $owner ? ['id' => $owner->id, 'name' => $owner->name] : null,
            'mine' => $existing->assigned_to !== null && in_array((int) $existing->assigned_to, array_map('intval', $me->leadOwnerIds()), true),
            'can_view' => $canView,
            'claimable' => $unowned,
        ];
    }

    /**
     * POST /leads/{lead}/claim — take an UNASSIGNED open lead for the signed-in user (used when "Add lead" finds the customer already has one
     * that nobody owns: opening it assigns it to whoever is adding the enquiry). Refused if someone got it first.
     */
    public function claim(int $lead): JsonResponse
    {
        $u = auth()->user();
        $l = \Illuminate\Support\Facades\DB::transaction(function () use ($lead, $u) {
            $row = \App\Models\Lead::where('company_id', $u->company_id)->where('id', $lead)->lockForUpdate()->first();
            abort_unless($row, 404, 'Lead not found.');
            abort_if(in_array($row->stage, ['enrolled', 'lost'], true), 422, 'This lead is already closed.');
            abort_if($row->assigned_to !== null && (int) $row->assigned_to !== (int) $u->id, 409, 'Someone else has already taken this lead.');
            return $row;
        });
        if ($l->assigned_to === null) {
            $l = $this->leadService->assign($l->id, $u->company_id, new \App\Modules\Lead\DTOs\AssignLeadDTO($u->id));   // events, CRM outbox, capacity rules like any assignment
        }
        return response()->json(['message' => 'Lead assigned to you.', 'lead' => new LeadResource($l)]);
    }

    /** PUT /leads/{lead}/star { starred: true|false } — star or unstar a lead for the signed-in user only. */
    public function star(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate(['starred' => ['required', 'boolean']]);
        $u = auth()->user();
        $l = $this->leadService->show($lead, $u->company_id, $u->id, $this->canViewAll());   // you can only star a lead you may open
        if ($d['starred']) {
            \App\Models\LeadStar::firstOrCreate(['user_id' => $u->id, 'lead_id' => $l->id], ['company_id' => $u->company_id]);
        } else {
            \App\Models\LeadStar::where('user_id', $u->id)->where('lead_id', $l->id)->delete();
        }
        return response()->json(['starred' => (bool) $d['starred']]);
    }

    public function update(UpdateLeadRequest $request, int $lead): JsonResponse
    {
        $l = $this->leadService->update($lead, auth()->user()->company_id, auth()->id(), $this->canViewAll(), UpdateLeadDTO::fromRequest($request->validated()));
        return response()->json(['message' => 'Lead updated.', 'lead' => new LeadResource($l)]);
    }

    public function assign(AssignLeadRequest $request, int $lead): JsonResponse
    {
        $l = $this->leadService->assign($lead, auth()->user()->company_id, AssignLeadDTO::fromRequest($request->validated()));
        return response()->json(['message' => 'Lead assigned.', 'lead' => new LeadResource($l)]);
    }

    public function bulkAssign(BulkAssignRequest $request): JsonResponse
    {
        $count = $this->leadService->bulkAssign(auth()->user()->company_id, BulkAssignDTO::fromRequest($request->validated()));
        return response()->json(['message' => "{$count} leads assigned (round-robin)."]);
    }

    /** POST /leads/auto-assign — { strategy: algorithm|round_robin, lead_ids?: [] (none = all unassigned) } */
    public function autoAssign(Request $request): JsonResponse
    {
        $d = $request->validate([
            'strategy'   => ['required', 'in:algorithm,round_robin'],
            'lead_ids'   => ['nullable', 'array'],
            'lead_ids.*' => ['integer'],
            'staff_scope' => ['nullable', 'in:all,online,selected,selected_online,selected_any'],   // omitted = follow the routing rules
            'staff_ids'   => ['nullable', 'array'],
            'staff_ids.*' => ['integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('company_id', auth()->user()->company_id)],
            'notify'      => ['nullable', 'boolean'],   // false = give the leads without telling the staff; omitted = follow the company's notification mode
        ]);
        if (in_array($d['staff_scope'] ?? null, ['selected', 'selected_online', 'selected_any'], true) && empty($d['staff_ids'])) {
            return response()->json(['message' => 'Pick at least one employee.', 'errors' => ['staff_ids' => ['Pick at least one employee.']]], 422);
        }
        if (in_array($d['staff_scope'] ?? null, \App\Services\LeadAssignment\StaffPoolResolver::ATTENDANCE_SCOPES, true)
            && !app(\App\Services\LeadAssignment\StaffPoolResolver::class)->attendanceAvailable((int) auth()->user()->company_id)) {
            return response()->json(['message' => 'Attendance-based assignment needs the HR section, which is not available on your plan.', 'error_code' => 'hr_not_available'], 422);
        }
        $company = auth()->user()->company;
        if (!in_array($d['strategy'], \App\Support\Entitlements::forCompany($company)['assign_methods'], true)) {
            return response()->json(['message' => '"' . \App\Support\Modules::ASSIGN_METHODS[$d['strategy']] . '" assignment is not part of your plan.', 'error_code' => 'plan_feature_disabled'], 403);
        }
        $r = $this->leadService->autoAssign($company->id, $d['lead_ids'] ?? [], $d['strategy'], $d['staff_scope'] ?? null, $d['staff_ids'] ?? null, array_key_exists('notify', $d) ? $d['notify'] : null);
        \App\Models\LeadAssignRun::record((int) $company->id, (int) auth()->id(), 'button', $d['strategy'], (int) $r['assigned'], (int) $r['skipped'], $r['reasons']);
        $why = $r['reasons'] ? ' Why: ' . implode('; ', $r['reasons']) : '';   // also when some were assigned: the rest usually ran into lead limits
        return response()->json(['message' => "{$r['assigned']} lead(s) auto-assigned" . ($r['skipped'] ? ", {$r['skipped']} left unassigned (no staff could take them)." : '.') . $why, ...$r]);
    }

    /** POST /leads/recall — take assigned-but-pending leads back (many at once). preview=true only counts. */
    public function recall(Request $request): JsonResponse
    {
        $d = $request->validate([
            'lead_ids'         => ['nullable', 'array'],
            'lead_ids.*'       => ['integer'],
            'only_untouched'   => ['nullable', 'boolean'],   // default: true when recalling by filter, false for hand-picked leads
            'staff_id'         => ['nullable', 'integer'],
            'older_than_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'preview'          => ['nullable', 'boolean'],
            'confirm_all'      => ['nullable', 'boolean'],   // recalling every untouched assigned lead in the company must be said out loud
        ]);
        $ids = $d['lead_ids'] ?? [];
        // an unscoped recall takes back EVERY untouched assigned lead — never by accident: pick leads / a person / an age, or confirm_all (preview only counts, so it is always fine)
        if (! ($d['preview'] ?? false) && ! $ids && empty($d['staff_id']) && empty($d['older_than_hours']) && ! ($d['confirm_all'] ?? false)) {
            return response()->json(['message' => 'Choose which leads to recall — pick leads, a staff member or an age — or send confirm_all=true to recall every untouched assigned lead. Use preview=true to see the count first.', 'error_code' => 'recall_scope_required'], 422);
        }
        $r = $this->leadService->recall(
            auth()->user()->company_id, $ids, (bool) ($d['only_untouched'] ?? !$ids),
            $d['staff_id'] ?? null, $d['older_than_hours'] ?? null, (bool) ($d['preview'] ?? false),
        );
        return response()->json($r + ['message' => ($d['preview'] ?? false) ? "{$r['count']} lead(s) would be recalled." : "{$r['count']} lead(s) recalled — they are unassigned again."]);
    }

    public function bulkReassign(\App\Modules\Lead\Http\Requests\BulkReassignRequest $request): JsonResponse
    {
        $r = $this->leadService->bulkReassign(
            auth()->user()->company_id,
            \App\Modules\Lead\DTOs\BulkReassignDTO::fromRequest($request->validated()),
        );
        $msg = "{$r['moved']} lead(s) moved." . ($r['left'] ? " {$r['left']} stayed where they were — the new owner is at their limit of {$r['limit']} open leads." : '');
        return response()->json(['message' => $msg, 'count' => $r['moved'], 'left' => $r['left']]);
    }

    public function destroy(\Illuminate\Http\Request $request, int $lead): JsonResponse
    {
        // the reason is asked for on the lead page; it is kept on the lead (and shown under Deleted Leads) so a delete is never a mystery
        $reason = trim((string) $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'A reason is required to delete a lead.']
        )['reason']);
        $companyId = auth()->user()->company_id;
        if ($blocked = $this->unpaidWarning($companyId, [$lead], $request->boolean('confirm_unpaid'))) { return $blocked; }
        $row = \App\Models\Lead::where('company_id', $companyId)->find($lead);
        if ($row) {
            $row->update(['delete_reason' => $reason, 'deleted_by' => auth()->id(), 'deleted_verified_at' => null, 'deleted_verified_by' => null]);
            \App\Models\LeadEvent::create(['lead_id' => $row->id, 'company_id' => $companyId, 'user_id' => auth()->id(), 'event' => 'lead_deleted', 'payload' => array_filter(['reason' => $reason])]);
        }
        $this->leadService->delete($lead, $companyId);
        return response()->json(['message' => 'Lead deleted.']);
    }

    /** Deleting a lead hides its instalments from follow-ups, so money still owed needs an explicit "yes" (confirm_unpaid). Null = go ahead. */
    private function unpaidWarning(int $companyId, array $leadIds, bool $confirmed): ?JsonResponse
    {
        if ($confirmed) { return null; }
        $u = app(\App\Modules\Lead\Services\InstallmentService::class)->unpaidFor($companyId, array_map('intval', $leadIds));
        if ($u['count'] === 0) { return null; }
        return response()->json([
            'message' => '₹' . number_format($u['amount']) . " is still unpaid across {$u['count']} installment" . ($u['count'] === 1 ? '' : 's') . ' on ' . (count($leadIds) === 1 ? 'this lead' : 'the selected leads') . '. Deleting removes ' . ($u['count'] === 1 ? 'it' : 'them') . ' from follow-ups. Delete anyway?',
            'error_code' => 'unpaid_installments', 'unpaid_amount' => $u['amount'], 'unpaid_count' => $u['count'],
        ], 409);
    }

    public function bulkDelete(\App\Modules\Lead\Http\Requests\BulkDeleteRequest $request): JsonResponse
    {
        if ($blocked = $this->unpaidWarning(auth()->user()->company_id, (array) $request->input('lead_ids', []), $request->boolean('confirm_unpaid'))) { return $blocked; }
        $count = $this->leadService->bulkDelete(
            auth()->user()->company_id,
            \App\Modules\Lead\DTOs\BulkDeleteDTO::fromRequest($request->validated()),
        );
        return response()->json(['message' => "{$count} lead(s) deleted.", 'count' => $count]);
    }

    /** POST /leads/bulk-status — change stage, priority and/or category (or clear it) of the selected leads. */
    public function bulkStatus(\App\Modules\Lead\Http\Requests\BulkStatusRequest $request): JsonResponse
    {
        $d = $request->validated();
        // the older single-category form maps onto the new one: category → replace with it, clear_category → remove them all
        $cats = $d['categories'] ?? (isset($d['category']) ? [$d['category']] : []);
        $mode = !empty($d['clear_category']) ? 'clear' : (isset($d['category']) && empty($d['categories']) ? 'replace' : ($d['category_mode'] ?? 'add'));
        $count = $this->leadService->bulkStatus(auth()->user()->company_id, $d['lead_ids'], $d['stage'] ?? null, $d['priority'] ?? null, $cats, $mode, isset($d['reason']) ? trim($d['reason']) : null);
        return response()->json(['message' => "{$count} lead(s) updated.", 'count' => $count]);
    }

    /** PUT /leads/{lead}/categories { categories: [names] } — set every category of one lead (the first becomes the primary). */
    public function setCategories(Request $request, int $lead): JsonResponse
    {
        $d = $request->validate([
            'categories'   => ['present', 'array', 'max:30'],
            'categories.*' => ['string', 'max:120', \Illuminate\Validation\Rule::exists('lead_categories', 'name')->where('company_id', auth()->user()->company_id)],
        ]);
        $l = $this->leadService->show($lead, auth()->user()->company_id, auth()->id(), $this->canViewAll());
        [$before, $after] = app(\App\Services\LeadCategorizer::class)->replace($l, $d['categories']);
        if ($before !== $after) {
            app(\App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface::class)->logEvent($l, 'category_changed', ['from' => $before, 'to' => $after]);
        }
        return response()->json(['message' => 'Categories saved.', 'category' => $l->fresh()->category, 'categories' => $after]);
    }

    public function crmSync(int $lead): JsonResponse
    {
        $this->leadService->crmSync($lead, auth()->user()->company_id);
        return response()->json(['message' => 'Lead queued for CRM sync.']);
    }

    public function analytics(\Illuminate\Http\Request $request): JsonResponse
    {
        $staff = ($this->canViewAll() || $request->integer('staff_id') === (int) auth()->id()) && $request->filled('staff_id')
            ? (\Illuminate\Support\Facades\DB::table('users')->where('company_id', auth()->user()->company_id)->where('id', $request->integer('staff_id'))->value('id') ?: null) : null;

        return response()->json(['analytics' => $this->leadService->analytics(auth()->user()->company_id, auth()->id(), $this->canViewAll(), $staff ? (int) $staff : null)]);
    }

    /** GET /leads/sidebar-counts — the sidebar's Leads badges (unassigned · new assigned today · follow-ups today). Cached 30 s per person; runs in the background. */
    public function sidebarCounts(): JsonResponse
    {
        $u = auth()->user(); $all = $this->canViewAll();
        return response()->json(\Illuminate\Support\Facades\Cache::remember("lead_sidebar:{$u->company_id}:{$u->id}", 30, fn () => $this->leadService->sidebarCounts((int) $u->company_id, (int) $u->id, $all)));
    }

    /** GET /leads/staff-overview — every active employee's pipeline, workload and routing stats. */
    public function staffOverview(\App\Modules\Lead\Services\StaffLeadInsights $insights): JsonResponse
    {
        return response()->json(['staff' => $insights->overview(auth()->user()->company_id)]);
    }

    /** GET /leads/staff-overview/{staff} — one employee in full, with recent assignments and activity. */
    public function staffDetail(\App\Modules\Lead\Services\StaffLeadInsights $insights, int $staff): JsonResponse
    {
        $d = $insights->detail(auth()->user()->company_id, $staff);
        abort_unless($d, 404, 'Employee not found.');
        return response()->json(['staff' => $d]);
    }

    /** @return \Illuminate\Support\Collection<int,array{source:string,source_label:string,icon:string,type:string,id:int,label:string,sub:?string}> */
    private function originOptions(\App\Models\Company $company)
    {
        $user = auth()->user();
        $meta = config('lead_sources', []);
        $out = collect();
        foreach (app(\App\Modules\Lead\Http\Controllers\LeadSourceController::class)->accountsFor($company) as $source => $accounts) {
            foreach ($accounts as $a) {
                $allowed = $user->allowedAccountIds($a['type']);   // null = every account of that kind
                if ($allowed !== null && !in_array($a['id'], $allowed, true)) { continue; }
                $out->push(['source' => $source, 'source_label' => $meta[$source]['label'] ?? $source, 'icon' => $meta[$source]['icon'] ?? '', 'type' => $a['type'], 'id' => (int) $a['id'], 'label' => $a['label'], 'sub' => $a['sub'] ?? null]);
            }
        }
        return $out->values();
    }

    /** GET /leads/origins — the numbers / accounts / widgets / ad accounts a lead can be tagged with (for the Add-lead form). */
    public function origins(): JsonResponse
    {
        return response()->json(['data' => $this->originOptions(auth()->user()->company)]);
    }

    /** GET /leads/sources — the canonical "Lead Source" list (config/lead_sources.php), for filter/create dropdowns. */
    public function sources(): JsonResponse
    {
        // Only the sources this company has selected: an incoming channel (WA Chat, WhatsApp Cloud, Instagram, Website, Meta Ads, Flow)
        // shows only while it is switched ON under Assignment Rules → Lead sources (and its plan feature is there). The hand-entered ones
        // (manual, import, referral, walk-in, API, organic) always show; any other source shows only if the company really has leads from it.
        $company = auth()->user()->company;
        $cid = (int) $company->id;
        $used = \Illuminate\Support\Facades\DB::table('leads')->where('company_id', $cid)->whereNotNull('source')->distinct()->pluck('source')->all();
        $always = ['manual', 'import', 'referral', 'walk_in', 'api', 'organic'];

        $out = array_filter(config('lead_sources', []), function ($meta, $key) use ($company, $cid, $used, $always) {
            if (in_array($key, \App\Services\LeadSourceGate::ALIAS_KEYS, true)) { return false; }   // one entry per source — the older spellings are found through it
            $gated = \App\Services\LeadSourceGate::canonical($key);
            if ($gated !== null) {
                return \App\Services\LeadSourceGate::available($company, $gated) && \App\Services\LeadSourceGate::isOn($cid, $gated);
            }

            return in_array($key, $always, true) || in_array($key, $used, true);
        }, ARRAY_FILTER_USE_BOTH);

        return response()->json(['sources' => $out]);
    }

    /** GET /leads/logs — company-wide feed of lead activity (assigned, accepted, declined, timed out & reassigned, stage changes, notes, AI hand-off…), newest first. */
    public function logs(Request $request): JsonResponse
    {
        $filter = $request->validate([
            'event'    => ['nullable', 'string', 'max:60'],
            'from'     => ['nullable', 'date'],
            'to'       => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page'     => ['nullable', 'integer', 'min:1'],
        ]);

        $page = $this->leadService->logs(auth()->user()->company_id, auth()->id(), $this->canViewAll(), $filter);

        $page->getCollection()->transform(fn ($e) => [
            'id'         => $e->id,
            'event'      => $e->event,
            'payload'    => $e->payload,
            'user'       => $e->user?->name,
            'created_at' => $e->created_at->toIso8601String(),
            'lead'       => $e->lead ? [
                'id'          => $e->lead->id,
                'stage'       => $e->lead->stage,
                'source'      => $e->lead->source,
                'category'    => $e->lead->category,
                'origin'      => $e->lead->origin_label,
                'contact'     => $e->lead->contact ? ['name' => $e->lead->contact->name, 'phone' => $e->lead->contact->phone] : null,
                'assigned_to' => $e->lead->assignedTo?->name,
            ] : null,
        ]);

        return response()->json($page);
    }

    public function import(ImportLeadRequest $request): JsonResponse
    {
        $import = $this->leadService->import(
            companyId: auth()->user()->company_id,
            userId: auth()->id(),
            dto: ImportLeadDTO::fromRequest($request->validated()),
        );

        return response()->json(['message' => 'Lead import started.', 'import' => $import], 202);
    }



    /** GET /leads/import/sample?with_country_code=1 — a ready-to-fill CSV with the columns the importer understands. */
    public function importSample(\Illuminate\Http\Request $request): StreamedResponse
    {
        $with = $request->boolean('with_country_code');

        return response()->streamDownload(function () use ($with) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['client name', 'contact number', 'email', 'address', 'pincode', 'state', 'district', 'category', 'priority', 'remarks']);
            fputcsv($out, ['Anita Nair', $with ? '919812345678' : '9812345678', 'anita@example.com', '12 Lake Road', '682001', 'Kerala', 'Ernakulam', 'Admissions', 'high', 'Asked about the 2027 batch']);
            fclose($out);
        }, $with ? 'leads_sample_with_country_code.csv' : 'leads_sample.csv', ['Content-Type' => 'text/csv']);
    }

    /** GET /leads/deleted — soft-deleted leads (search, staff, category, deleted-between). */
    public function deleted(\Illuminate\Http\Request $request): JsonResponse
    {
        $q = \App\Models\Lead::onlyTrashed()->with(['contact:id,name,phone', 'assignedTo:id,name'])->where('company_id', auth()->user()->company_id)
            ->when($request->filled('search'), function ($w) use ($request) {
                $t = '%' . addcslashes((string) $request->query('search'), '%_\\') . '%';
                $w->whereHas('contact', fn ($c) => $c->where('name', 'like', $t)->orWhere('phone', 'like', $t));
            })
            ->when($request->filled('staff_id'), fn ($w) => $w->where('assigned_to', $request->integer('staff_id')))
            ->when($request->filled('category'), fn ($w) => $w->where('category', $request->query('category')))
            ->when($request->filled('from'), fn ($w) => $w->whereDate('deleted_at', '>=', $request->query('from')))
            ->when($request->filled('to'), fn ($w) => $w->whereDate('deleted_at', '<=', $request->query('to')))
            ->orderByDesc('deleted_at');

        $page = $q->paginate(max(5, min(100, $request->integer('per_page', 20))));
        $by = \Illuminate\Support\Facades\DB::table('users')->whereIn('id', $page->getCollection()->pluck('deleted_by')->filter()->unique())->pluck('name', 'id');
        $page->getCollection()->transform(fn ($l) => [
            'id' => $l->id, 'name' => $l->contact?->name, 'phone' => $l->contact?->phone, 'category' => $l->category, 'stage' => $l->stage, 'source' => $l->source,
            'staff' => $l->assignedTo?->name, 'created_at' => $l->created_at, 'deleted_at' => $l->deleted_at,
            'delete_reason' => $l->delete_reason, 'deleted_by' => $l->deleted_by ? ($by[$l->deleted_by] ?? null) : null,
            'verified_at' => $l->deleted_verified_at?->toIso8601String(),
        ]);

        return response()->json(array_merge($page->toArray(), ['verify_needed' => \App\Modules\Lead\Services\LeadRules::get((int) auth()->user()->company_id)['verify_deleted']]));
    }

    /** GET /leads/deleted/{id} — one deleted lead in full (for the View drawer): contact, owner, why it was deleted, and its history. */
    public function deletedShow(int $id): JsonResponse
    {
        $l = \App\Models\Lead::onlyTrashed()->with(['contact:id,name,phone,email', 'assignedTo:id,name'])->where('company_id', auth()->user()->company_id)->findOrFail($id);
        $events = \App\Models\LeadEvent::where('lead_id', $l->id)->with('user:id,name')->latest()->limit(40)->get()
            ->map(fn ($e) => ['id' => $e->id, 'event' => $e->event, 'payload' => $e->payload, 'by' => $e->user?->name, 'at' => $e->created_at?->toIso8601String()]);

        return response()->json(['data' => [
            'id' => $l->id, 'name' => $l->contact?->name, 'phone' => $l->contact?->phone, 'email' => $l->contact?->email, 'category' => $l->category, 'stage' => $l->stage,
            'priority' => $l->priority, 'source' => $l->source, 'staff' => $l->assignedTo?->name, 'notes' => $l->notes, 'sale_value' => $l->sale_value,
            'created_at' => $l->created_at?->toIso8601String(), 'deleted_at' => $l->deleted_at?->toIso8601String(),
            'delete_reason' => $l->delete_reason, 'deleted_by' => $l->deleted_by ? \Illuminate\Support\Facades\DB::table('users')->where('id', $l->deleted_by)->value('name') : null,
            'events' => $events,
        ]]);
    }

    /** POST /leads/deleted/restore {ids:[…]} */
    public function restoreDeleted(\Illuminate\Http\Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $n = 0;
        foreach (\App\Models\Lead::onlyTrashed()->where('company_id', auth()->user()->company_id)->whereIn('id', $ids)->get() as $lead) {
            $lead->restore();
            $lead->update(['delete_reason' => null, 'deleted_by' => null, 'deleted_verified_at' => null, 'deleted_verified_by' => null]);
            \App\Models\LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => auth()->id(), 'event' => 'lead_restored', 'payload' => []]);
            $n++;
        }

        return response()->json(['message' => "{$n} lead(s) restored.", 'count' => $n]);
    }

    /** POST /leads/deleted/purge {ids:[…]} — permanently removes already-deleted leads. */
    public function purgeDeleted(\Illuminate\Http\Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $n = 0; $skipped = 0;
        $needs = \App\Modules\Lead\Services\LeadRules::get((int) auth()->user()->company_id)['verify_deleted'];
        foreach (\App\Models\Lead::onlyTrashed()->where('company_id', auth()->user()->company_id)->whereIn('id', $ids)->get() as $lead) {
            if ($needs && !$lead->deleted_verified_at) { $skipped++; continue; }   // verification is on: only a verified delete can be made permanent
            $lead->forceDelete();
            $n++;
        }

        return response()->json(['message' => "{$n} lead(s) permanently deleted." . ($skipped ? " {$skipped} skipped — verify the delete first." : ''), 'count' => $n]);
    }

    /** POST /leads/deleted/verify {ids:[…]} — leads.verify: confirms the delete was right. */
    public function verifyDeleted(\Illuminate\Http\Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $n = \App\Models\Lead::onlyTrashed()->where('company_id', auth()->user()->company_id)->whereIn('id', $ids)->whereNull('deleted_verified_at')
            ->update(['deleted_verified_at' => now(), 'deleted_verified_by' => auth()->id()]);
        return response()->json(['message' => "{$n} deleted lead(s) verified.", 'count' => $n]);
    }

    public function export(LeadFilterRequest $request): StreamedResponse
    {
        $path = $this->leadService->export(
            companyId: auth()->user()->company_id,
            filter:    LeadFilterDTO::fromRequest($request->validated()),
        );

        return Storage::download($path, 'leads.csv');
    }
}
