<?php

namespace App\Modules\Lead\Repositories;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use App\Models\Contact;
use App\Models\LeadImport;
use App\Modules\Lead\DTOs\CreateLeadDTO;
use App\Modules\Lead\DTOs\ImportLeadDTO;
use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Collection;

class LeadRepository implements LeadRepositoryInterface
{
    public function paginate(int $companyId, int $userId, bool $viewAll, LeadFilterDTO $filter): LengthAwarePaginator
    {
        // Restricted users also see leads sourced from a WA session / WA Cloud number /
        // Instagram account they've been explicitly granted access to — not just leads
        // assigned to them — so a shared-session queue works for a team, not just 1:1.
        $scopedOrigin = $viewAll ? [] : (($user = User::find($userId)) ? Lead::scopedOriginAccessFor($user) : []);
        $owners = ($user ?? null) ? $user->leadOwnerIds() : [$userId];

        return $this->applyFilters(
            Lead::with(['contact:id,name,phone,email,wa_id', 'assignedTo:id,name,email,department', 'originalOwner:id,name', 'listing:id,title,price', 'categoryLinks'])   // listing = the Product / service column
                ->when(Lead::rolesAvailable(), fn ($q) => $q->with('activeRoles.user'))
                ->withMax('events as last_event_at', 'created_at')   // last activity = the latest thing logged on the lead
                ->addSelect([   // for the list's Stage cell: when it was last contacted, and its next follow-up date
                    'last_contact_at'   => DB::table('lead_activities')->select('happened_at')->whereColumn('lead_activities.lead_id', 'leads.id')->orderByDesc('happened_at')->limit(1),
                    // who holds the lead's live follow-up (its open task) — can be someone other than the lead's current owner, and is who the staff filter on a follow-up card matches
                    'follow_up_user_id'   => DB::table('crm_tasks')->select('assigned_to')->whereColumn('crm_tasks.lead_id', 'leads.id')->where('type', 'followup')->where('status', 'open')->orderBy('due_at')->limit(1),
                    'follow_up_user_name' => DB::table('crm_tasks')->join('users as fu', 'fu.id', '=', 'crm_tasks.assigned_to')->select('fu.name')->whereColumn('crm_tasks.lead_id', 'leads.id')->where('crm_tasks.type', 'followup')->where('crm_tasks.status', 'open')->orderBy('crm_tasks.due_at')->limit(1),
                    'next_follow_up_at' => DB::table('crm_tasks')->select('due_at')->whereColumn('crm_tasks.lead_id', 'leads.id')->where('type', 'followup')->where('status', 'open')->orderBy('due_at')->limit(1),
                ])
                ->withCount('siblings as contact_leads_count')
                ->withExists(['stars as starred' => fn ($s) => $s->where('user_id', $userId)])   // this user's own star
                ->when($filter->starred, fn ($q) => $q->whereHas('stars', fn ($s) => $s->where('user_id', $userId)))
                ->where('company_id', $companyId)
                ->when(!$viewAll, fn($q) => $q->where(function ($qq) use ($userId, $scopedOrigin, $owners) {
                    $qq->whereIn('assigned_to', $owners);   // their own leads + those of the staff listed under "Accessible users"
                    foreach ($scopedOrigin as $originType => $ids) {
                        $qq->orWhere(fn ($o) => $o->where('origin_type', $originType)->whereIn('origin_id', $ids));
                    }
                })),
            $filter,
        )
            ->latest()
            ->paginate($filter->perPage, ['*'], 'page', $filter->page);
    }

    // Unpaginated, capped list of leads (with contact phone) matching the same
    // scoping/filters as paginate() — feeds the wa-chat message-sender "Lead"
    // recipient tab, which needs every match at once rather than a page of 20.
    public function recipients(int $companyId, int $userId, bool $viewAll, LeadFilterDTO $filter): Collection
    {
        $scopedOrigin = $viewAll ? [] : (($user = User::find($userId)) ? Lead::scopedOriginAccessFor($user) : []);
        $owners = ($user ?? null) ? $user->leadOwnerIds() : [$userId];

        return $this->applyFilters(
            Lead::with('contact:id,name,phone')
                ->where('company_id', $companyId)
                ->when(!$viewAll, fn($q) => $q->where(function ($qq) use ($userId, $scopedOrigin, $owners) {
                    $qq->whereIn('assigned_to', $owners);   // their own leads + those of the staff listed under "Accessible users"
                    foreach ($scopedOrigin as $originType => $ids) {
                        $qq->orWhere(fn ($o) => $o->where('origin_type', $originType)->whereIn('origin_id', $ids));
                    }
                })),
            $filter,
        )
            ->latest()
            ->limit(2000)
            ->get();
    }

    /** One person's OWN leads (assigned to them) narrowed by the same filters the Leads page uses, so a list here always equals the matching Leads-page card. */
    public function mine(int $companyId, int $userId, LeadFilterDTO $filter)
    {
        return $this->applyFilters(Lead::query()->where('company_id', $companyId)->where('assigned_to', $userId), $filter);
    }

    /** Shared WHERE chain for both the listing and the export queries. */
    private function applyFilters($query, LeadFilterDTO $filter)
    {
        return $query
            ->when($filter->stage,      fn($q) => $q->where('stage', $filter->stage))
            ->when($filter->stages,     fn($q) => $q->whereIn('stage', array_values(array_filter(array_map('trim', explode(',', $filter->stages))))))
            ->when($filter->priority,   fn($q) => $q->where('priority', $filter->priority))
            ->when($filter->category,   fn($q) => $q->where(fn ($w) => $w->where('leads.category', $filter->category)->orWhere(fn ($x) => $x->inCategory($filter->category))))   // any of its categories, not just the primary
            ->when($filter->assignedTo && !$filter->followup && !$filter->contactFrom && !$filter->contactTo && !$filter->dueFrom && !$filter->dueTo, fn($q) => $q->where('assigned_to', $filter->assignedTo))
            ->when($filter->open, fn($q) => $q->whereNotIn('stage', array_merge(\App\Modules\Lead\Services\LeadStageService::keysOfType((int) auth()->user()->company_id, 'won'), \App\Modules\Lead\Services\LeadStageService::keysOfType((int) auth()->user()->company_id, 'lost'))))
            ->when($filter->contactFrom || $filter->contactTo, fn($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('lead_activities as la')->whereColumn('la.lead_id', 'leads.id')
                ->when($filter->contactFrom, fn ($x) => $x->whereDate('la.happened_at', '>=', $filter->contactFrom))->when($filter->contactTo, fn ($x) => $x->whereDate('la.happened_at', '<=', $filter->contactTo))
                ->when($filter->assignedTo, fn ($x) => $x->where('la.user_id', $filter->assignedTo))))
            ->when($filter->dueFrom || $filter->dueTo, fn($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('crm_tasks as t')->whereColumn('t.lead_id', 'leads.id')->where('t.type', 'followup')->where('t.status', 'open')
                ->when($filter->dueFrom, fn ($x) => $x->whereDate('t.due_at', '>=', $filter->dueFrom))->when($filter->dueTo, fn ($x) => $x->whereDate('t.due_at', '<=', $filter->dueTo))
                ->when($filter->assignedTo, fn ($x) => $x->where('t.assigned_to', $filter->assignedTo))))
            ->when($filter->unassigned && !$filter->assignedTo, fn($q) => $q->whereNull('assigned_to')->where('stage', '!=', 'lost'))   // a lost lead is closed — it is not "waiting for an owner"
            ->when($filter->noOwner && !$filter->assignedTo, fn($q) => $q->whereNull('assigned_to'))   // no owner at all, closed leads included
            ->when($filter->ids, fn($q) => $q->whereIn('leads.id', $filter->ids))
            ->when($filter->assigned && !$filter->assignedTo && !$filter->unassigned, fn($q) => $q->whereNotNull('assigned_to'))
            // contacted = something was logged on it, or it has moved past New
            ->when($filter->contacted === true, fn($q) => $q->where(fn ($w) => $w->where('stage', '!=', 'new')->orWhereExists(fn ($e) => $e->selectRaw('1')->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id'))))
            ->when($filter->contacted === false, fn($q) => $q->where('stage', 'new')->whereNotExists(fn ($e) => $e->selectRaw('1')->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id')))
            ->when($filter->followup, fn($q) => $q->whereExists(fn ($e) => \App\Modules\Lead\Services\LeadFollowUpService::scopeTasks($e->selectRaw('1')->from('crm_tasks as t')->whereColumn('t.lead_id', 'leads.id'), $filter->followup, $filter->assignedTo)))
            ->when($filter->source,     fn($q) => $q->whereIn('source', \App\Services\LeadSourceGate::aliases($filter->source)))   // website = website + website_widget …, instagram = instagram + instagram_dm
            ->when($filter->transferred, fn($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('lead_events')
                ->whereColumn('lead_events.lead_id', 'leads.id')->where('lead_events.event', 'assigned')
                ->whereNotNull('lead_events.payload->from')))
            ->when($filter->search,     fn($q) =>
                $q->whereHas('contact', fn($c) =>
                    $c->where('name',  'like', "%{$filter->search}%")
                      ->orWhere('phone','like', "%{$filter->search}%")
                )
            )
            ->when($filter->createdFrom, fn($q) => $q->whereDate('created_at', '>=', $filter->createdFrom))
            ->when($filter->createdTo,   fn($q) => $q->whereDate('created_at', '<=', $filter->createdTo))
            // "Closed" = whichever terminal stage the lead reached (enrolled or lost).
            ->when($filter->closedFrom || $filter->closedTo, fn($q) => $q->where(fn($w) =>
                $w->whereNotNull('enrolled_at')->orWhereNotNull('lost_at')
            ))
            ->when($filter->closedFrom, fn($q) => $q->where(fn($w) =>
                $w->whereDate('enrolled_at', '>=', $filter->closedFrom)->orWhereDate('lost_at', '>=', $filter->closedFrom)
            ))
            ->when($filter->closedTo, fn($q) => $q->where(fn($w) =>
                $w->whereDate('enrolled_at', '<=', $filter->closedTo)->orWhereDate('lost_at', '<=', $filter->closedTo)
            ));
    }

    public function findById(int $id, int $companyId): ?Lead
    {
        return Lead::with([
            'categoryLinks',
            'contact.labels',
            'referrer:id,name,phone,wa_id',
            'assignedTo:id,name,email,department',
            'assignedBy:id,name',
            'flowNode:id,title,type',
            'campaign:id,name',
            'listing:id,title,price',
            'sale',
            'events' => fn($q) => $q->latest()->with('user:id,name'),
        ])->where('id', $id)->where('company_id', $companyId)->first();
    }

    public function findByContact(int $contactId, int $companyId, string $category = null): ?Lead
    {

        $lead = Lead::where('contact_id', $contactId)->where('company_id', $companyId);
        if($category != null){
            $lead = $lead->where('category',$category);
        }
      return  $lead = $lead->first();
    }

    /**
     * The contact's OPEN lead that a new lead would duplicate. A customer has at most ONE open lead — whatever product / service the new request is
     * about and whichever channel it came through (the product is kept on that lead, see LeadService::noteNewRequest). `$listingId` is accepted for
     * the callers that have one, but it no longer narrows the match.
     */
    public function findOpenForItem(int $contactId, int $companyId, ?int $listingId, ?int $exceptLeadId = null): ?Lead
    {
        return Lead::whereIn('contact_id', \App\Services\OpenLeadResolver::customerContactIds($companyId, $contactId))->where('company_id', $companyId)   // every contact row of the same number
            ->whereNotIn('stage', \App\Modules\Lead\Services\LeadFollowUpService::closedStages($companyId))   // enrolled / lost and the company's own won / lost stages
            ->when($exceptLeadId, fn ($q) => $q->where('id', '!=', $exceptLeadId))
            ->orderByDesc('id')->first();
    }

    public function create(int $companyId, CreateLeadDTO $dto): Lead
    {
        $lead = Lead::create([
            'company_id'   => $companyId,
            'contact_id'   => $dto->contactId,
            'assigned_to'  => $dto->assignedTo,
            'assigned_by'  => $dto->assignedTo ? auth()->id() : null,
            'assigned_at'  => $dto->assignedTo ? now() : null,
            'flow_node_id' => $dto->flowNodeId,
            'campaign_id'  => $dto->campaignId,
            'category'     => $dto->category,
            'language'     => $dto->language,
            'source'       => $dto->source,
            'origin_type'  => $dto->originType,
            'origin_id'    => $dto->originId,
            'origin_label' => $dto->originLabel,
            'listing_id'   => $dto->listingId,
            'stage'        => 'new',
            'priority'     => $dto->priority,
            'notes'        => $dto->notes,
        ]);

        $this->logEvent($lead, 'lead_created', [
            'source' => $dto->source, 'category' => $dto->category, 'origin' => $dto->originLabel,
        ]);

        return $lead->load(['contact:id,name,phone', 'assignedTo:id,name']);
    }

    public function update(Lead $lead, UpdateLeadDTO $dto): Lead
    {
        $oldStage = $lead->stage;
        $data     = array_filter([
            'stage'         => $dto->stage,
            'priority'      => $dto->priority,
            'category'      => $dto->category,
            'language'      => $dto->language,
            'notes'         => $dto->notes,
            'followed_up_at'=> $dto->followedUpAt,
            'listing_id'    => $dto->listingId,
            'sale_value'    => $dto->saleValue,
        ], fn($v) => !is_null($v));

        if (isset($data['stage']) && $data['stage'] === 'enrolled') {
            $data['enrolled_at'] = $dto->admissionDate ? \Illuminate\Support\Carbon::parse($dto->admissionDate)->setTimeFrom(now()) : now();
        }
        if (isset($data['stage']) && $data['stage'] === 'lost') {
            $data['lost_at'] = now();
        }
        // sent back from a closed stage: it is no longer enrolled / lost, so the date of that outcome goes too (reports count by it)
        if (isset($data['stage']) && $oldStage === 'enrolled' && $data['stage'] !== 'enrolled') { $data['enrolled_at'] = null; }
        if (isset($data['stage']) && $oldStage === 'lost' && $data['stage'] !== 'lost') { $data['lost_at'] = null; }
        if (isset($data['stage']) && $data['stage'] !== $oldStage) {
            // the note of the move: kept on the lead while it is closed, gone when it is reopened (the timeline keeps every one)
            $data['close_reason'] = in_array($data['stage'], ['enrolled', 'lost'], true) ? $dto->reason : null;
            $data['lost_reason_category'] = $data['stage'] === 'lost' ? $dto->lostCategory : null;   // gone when it is reopened or converted
        }
        if (isset($data['stage']) && $data['stage'] !== $oldStage && $lead->verified_at) {
            $data['verified_at'] = null;   // converted / closed outcome changed — it has to be verified again
            $data['verified_by'] = null;
        }

        // verification switched off for this outcome (Leads Settings): a converted / closed lead is approved the moment it closes
        if (isset($data['stage']) && $data['stage'] !== $oldStage && in_array($data['stage'], ['enrolled', 'lost'], true)
            && !\App\Modules\Lead\Services\LeadRules::needsVerification((int) $lead->company_id, $data['stage'])) {
            $data['verified_at'] = now(); $data['verified_by'] = null;
        }

        $lead->update($data);
        $autoApproved = array_key_exists('verified_at', $data) && $data['verified_at'] !== null;

        if ($dto->stage && $dto->stage !== $oldStage) {
            $this->logEvent($lead, 'stage_changed', array_filter(['from' => $oldStage, 'to' => $dto->stage, 'reason' => $dto->reason], fn ($v) => $v !== null));
        }

        // Auto-record a sale when the lead converts: stage just became "enrolled",
        // the lead carries an item + amount + an assigned counsellor, and no sale
        // has been recorded for it yet.
        $lead->refresh();
        if ($lead->stage === 'enrolled' && $oldStage !== 'enrolled'
            && $lead->listing_id && $lead->sale_value && $lead->assigned_to
            && !$lead->sale()->exists()
            && !$this->installmentsReplaceFullSale($lead)) {
            try {
                app(\App\Modules\Hr\Support\SalesService::class)->record($lead->company_id, [
                    'listing_id' => $lead->listing_id,
                    'lead_id'    => $lead->id,
                    'contact_id' => $lead->contact_id,
                    'staff_id'   => $lead->assigned_to,
                    'amount'     => (float) $lead->sale_value,
                    'sold_at'    => now()->toDateString(),
                    'note'       => 'Auto-recorded on lead enrolment.',
                    'created_by' => auth()->id(),
                ]);
                $this->logEvent($lead, 'sale_recorded', ['amount' => (float) $lead->sale_value, 'listing_id' => $lead->listing_id]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Lead {$lead->id} auto-sale failed: " . $e->getMessage());
            }
        }

        // approved by the company's own settings the moment it closed (verification off): what was held back for the approval is paid now
        if ($autoApproved) {
            try { app(\App\Modules\Hr\Support\SalesService::class)->onLeadApproved($lead->fresh()); }
            catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning("Lead {$lead->id} held-back incentive not issued: " . $e->getMessage()); }
        }

        return $lead->fresh(['contact', 'assignedTo']);
    }

    /** A lead with an instalment plan is credited by HR's instalment rules (see InstallmentService), not always the whole value at enrolment. */
    private function installmentsReplaceFullSale(Lead $lead): bool
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('lead_installment_plans')) { return false; }

        return app(\App\Modules\Lead\Services\InstallmentService::class)->handleEnrolment($lead);
    }

    public function assign(Lead $lead, int $assignedTo, int $assignedBy): Lead
    {
        $oldAssignee = $lead->assigned_to;
        $lead->fixOriginalOwner();
        $lead->update([
            'assigned_to' => $assignedTo,
            'assigned_by' => $assignedBy,
            'assigned_at' => now(),
        ]);

        $this->logEvent($lead, 'assigned', [
            'from'          => $oldAssignee,
            'to'            => $assignedTo,
            'assigned_by'   => $assignedBy,
        ]);

        return $lead->fresh(['contact', 'assignedTo']);
    }

    /** Bulk-switch every lead assigned to one employee over to another — e.g. when someone goes on leave or leaves the team. */
    public function reassignBulk(int $companyId, int $fromUserId, int $toUserId, bool $includeClosed, ?int $room = null): array
    {
        $leads = Lead::where('company_id', $companyId)
            ->where('assigned_to', $fromUserId)
            ->when(!$includeClosed, fn($q) => $q->whereNotIn('stage', ['enrolled', 'lost']))
            ->orderByRaw("stage IN ('enrolled', 'lost')")->orderBy('id')   // open leads first: only they count against the new owner's limit
            ->get();

        $assignedBy = auth()->id();
        $moved = 0; $left = 0;
        foreach ($leads as $lead) {
            $open = !in_array($lead->stage, ['enrolled', 'lost'], true);
            if ($open && $room !== null && $room <= 0) { $left++; continue; }   // the new owner is at their lead limit
            if ($open && $room !== null) { $room--; }
            $lead->fixOriginalOwner();
            $lead->update(['assigned_to' => $toUserId, 'assigned_by' => $assignedBy, 'assigned_at' => now()]);
            $this->logEvent($lead, 'reassigned_bulk', ['from' => $fromUserId, 'to' => $toUserId]);
            $moved++;
        }

        return ['moved' => $moved, 'left' => $left];
    }

    public function delete(Lead $lead): void
    {
        $lead->delete();
    }

    /** Delete several selected leads at once — scoped to the company so a stray id can't reach another tenant's data. */
    public function deleteBulk(int $companyId, array $leadIds): int
    {
        return Lead::where('company_id', $companyId)->whereIn('id', $leadIds)->delete();
    }

    public function logEvent(Lead $lead, string $event, array $payload): LeadEvent
    {
        if (in_array($event, ['assigned', 'reassigned_bulk'], true)) {   // the timeline says "from X to Y" — keep the names with the ids
            $ids = array_values(array_filter([$payload['from'] ?? null, $payload['to'] ?? null, auth()->id()], 'is_numeric'));
            $names = $ids ? \Illuminate\Support\Facades\DB::table('users')->whereIn('id', $ids)->pluck('name', 'id') : collect();
            if (is_numeric($payload['from'] ?? null)) { $payload['from_name'] = $names[$payload['from']] ?? null; }
            if (is_numeric($payload['to'] ?? null)) { $payload['to_name'] = $names[$payload['to']] ?? null; }
            if (auth()->id()) { $payload['by_name'] = $names[auth()->id()] ?? null; }
        }
        if (in_array($event, ['assigned', 'reassigned_bulk'], true) && is_numeric($payload['from'] ?? null) && is_numeric($payload['to'] ?? null)) {   // a hand-over between people also lands in the activity log
            \App\Models\LeadActivity::logMove((int) $lead->company_id, (int) $lead->id, $event === 'assigned' ? 'Reassigned' : 'Switched (bulk)', (int) $payload['from'], (int) $payload['to'], $payload['reason'] ?? null, auth()->id());
        }
        return LeadEvent::create([
            'lead_id'    => $lead->id,
            'company_id' => $lead->company_id,
            'user_id'    => auth()->id(),
            'event'      => $event,
            'payload'    => $payload,
        ]);
    }

    public function findCounsellor(int $userId, int $companyId, bool $activeOnly = true): ?User
    {
        return User::where('id', $userId)->where('company_id', $companyId)->when($activeOnly, fn ($q) => $q->where('is_active', true))->first();   // a deactivated person cannot be given leads
    }

    public function countActiveLeadsFor(int $userId): int
    {
        return Lead::where('assigned_to', $userId)->whereNotIn('stage', ['enrolled', 'lost'])->count();
    }

    /**
     * Company-wide feed of lead activity — every stage change, note, assignment, accept/decline,
     * timeout-and-reassign, AI hand-off, etc. across every lead, newest first. Scoped to only the
     * leads a non-view_all user is assigned when $viewAll is false, same as the list endpoint.
     */
    public function logs(int $companyId, int $userId, bool $viewAll, array $filter): LengthAwarePaginator
    {
        return LeadEvent::where('company_id', $companyId)
            ->when(!$viewAll, fn ($q) => $q->whereHas('lead', fn ($l) => $l->where('assigned_to', $userId)))
            ->when($filter['event'] ?? null, fn ($q, $e) => $q->where('event', $e))
            ->when($filter['from'] ?? null, fn ($q, $f) => $q->whereDate('created_at', '>=', $f))
            ->when($filter['to'] ?? null, fn ($q, $t) => $q->whereDate('created_at', '<=', $t))
            ->with([
                'lead:id,stage,contact_id,assigned_to,source,category,origin_label',
                'lead.contact:id,name,phone',
                'lead.assignedTo:id,name',
                'user:id,name',
            ])
            ->latest()
            ->paginate((int) ($filter['per_page'] ?? 30), ['*'], 'page', (int) ($filter['page'] ?? 1));
    }

    /** Three light numbers for the sidebar (same reach as analytics()): unassigned open leads, leads assigned to someone today, follow-ups still pending today. */
    public function sidebarCounts(int $companyId, ?int $userId = null, bool $viewAll = true): array
    {
        $scopedOrigin = $viewAll || !$userId ? [] : (($user = User::find($userId)) ? Lead::scopedOriginAccessFor($user) : []);
        $owners = ($user ?? null) ? $user->leadOwnerIds() : [$userId];
        $leads = Lead::where('company_id', $companyId)->when(!$viewAll && $userId, fn ($q) => $q->where(function ($qq) use ($scopedOrigin, $owners) {
            $qq->whereIn('assigned_to', $owners);
            foreach ($scopedOrigin as $originType => $ids) {
                $qq->orWhere(fn ($o) => $o->where('origin_type', $originType)->whereIn('origin_id', $ids));
            }
        }));
        $newToday = (clone $leads)->whereDate($viewAll ? 'created_at' : 'assigned_at', today());
        $ids = (clone $leads)->select('leads.id');
        return [
            'unassigned'     => (clone $leads)->whereNull('assigned_to')->where('stage', '!=', 'lost')->count(),
            'new_assigned'   => (clone $newToday)->whereNotNull('assigned_to')->count(),
            'followups_today' => \App\Modules\Lead\Services\LeadFollowUpService::scopeTasks(DB::table('crm_tasks as t')->where('t.company_id', $companyId)->whereIn('t.lead_id', $ids), 'today_pending')->distinct()->count('t.lead_id'),
            // missed = the follow-up's date AND time have passed with no call in time; pending (New) = assigned leads still in the New stage, not yet worked
            'followups_missed' => \App\Modules\Lead\Services\LeadFollowUpService::scopeTasks(DB::table('crm_tasks as t')->where('t.company_id', $companyId)->whereIn('t.lead_id', clone $ids), 'missed_pending')->distinct()->count('t.lead_id'),
            'new_pending'    => (clone $leads)->whereNotNull('assigned_to')->where('stage', 'new')->count(),
            // the review group's badges (summed on its parent): contacts held for review · closed leads awaiting verification · open switch requests
            'held'           => \Illuminate\Support\Facades\Schema::hasTable('held_leads') ? \App\Models\HeldLead::where('company_id', $companyId)->where('status', 'held')->count() : 0,
            'verify_pending' => (clone $leads)->whereIn('stage', ['enrolled', 'lost'])->whereNull('verified_at')->whereNull('verification_rejected_at')->count(),
            'switch_requests' => \App\Models\LeadSwitchRequest::where('company_id', $companyId)->where('status', 'pending')->count(),
        ];
    }

    /**
     * The four numbers of the "All leads" tile. Every lead is in exactly one of three groups, so unassigned + assigned + lost_unowned = total:
     * owned (assigned), no owner and still open (unassigned: waiting for an owner), or no owner and lost (closed, nobody to wait for).
     * @param \Illuminate\Database\Eloquent\Builder $leads the leads in reach
     * @return array{total:int, unassigned:int, assigned:int, lost_unowned:int}
     */
    public function headlineCounts($leads): array
    {
        return [
            'total'        => (clone $leads)->count(),
            'unassigned'   => (clone $leads)->whereNull('assigned_to')->where('stage', '!=', 'lost')->count(),   // lost leads are closed, not waiting for an owner
            'assigned'     => (clone $leads)->whereNotNull('assigned_to')->count(),
            'lost_unowned' => (clone $leads)->whereNull('assigned_to')->where('stage', 'lost')->count(),   // closed with no owner: in the total, but neither "waiting" nor assigned
        ];
    }

    public function analytics(int $companyId, ?int $userId = null, bool $viewAll = true, ?int $staffId = null): array
    {
        // the same reach as the list: everyone's leads for a team head, otherwise their own (+ shared accounts they were given)
        $scopedOrigin = $viewAll || !$userId ? [] : (($user = User::find($userId)) ? Lead::scopedOriginAccessFor($user) : []);
        $owners = ($user ?? null) ? $user->leadOwnerIds() : [$userId];
        $leads = Lead::where('company_id', $companyId)->when(!$viewAll && $userId, fn ($q) => $q->where(function ($qq) use ($scopedOrigin, $owners) {
            $qq->whereIn('assigned_to', $owners);
            foreach ($scopedOrigin as $originType => $ids) {
                $qq->orWhere(fn ($o) => $o->where('origin_type', $originType)->whereIn('origin_id', $ids));
            }
        }));
        // one staff member picked (team heads): every number below is theirs
        if ($staffId && ($viewAll || (int) $staffId === (int) $userId)) { $leads->where('assigned_to', $staffId); }   // a salesperson asking for their own numbers gets only the leads assigned to them
        $head = $this->headlineCounts($leads);
        $total = $head['total'];

        // ── today's work board ──
        $ids = (clone $leads)->select('leads.id');
        // "new today": for a salesperson = leads that came to THEM today (the same "Assigned today" their dashboard shows); for managers = leads created today
        $newToday = fn () => (clone $leads)->whereDate($viewAll ? 'created_at' : 'assigned_at', today());
        $contacted = fn ($q) => $q->where(fn ($w) => $w->where('stage', '!=', 'new')->orWhereExists(fn ($e) => $e->selectRaw('1')->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id')));
        $tasks = fn (string $bucket) => \App\Modules\Lead\Services\LeadFollowUpService::scopeTasks(DB::table('crm_tasks as t')->where('t.company_id', $companyId)->whereIn('t.lead_id', $ids), $bucket, $viewAll ? $staffId : null)->distinct()->count('t.lead_id');
        $newTotal = $newToday()->count();
        $newContacted = $contacted($newToday())->count();

        return [
            'total'           => $head['total'],
            'unassigned'      => $head['unassigned'],
            'assigned'        => $head['assigned'],
            'lost_unowned'    => $head['lost_unowned'],
            'starred'         => $userId ? (clone $leads)->whereHas('stars', fn ($s) => $s->where('user_id', $userId))->count() : 0,   // the leads I starred
            'new_today'       => ['total' => $newTotal, 'assigned' => $newToday()->whereNotNull('assigned_to')->count(), 'unassigned' => $newToday()->whereNull('assigned_to')->where('stage', '!=', 'lost')->count(),
                                      // the card's parts: where today's new leads stand now (Follow-ups = contacted + follow up: worked on, not yet converted)
                                      'new' => $newToday()->where('stage', 'new')->count(), 'follow_up' => $newToday()->whereIn('stage', ['contacted', 'follow_up'])->count(), 'converted' => $newToday()->where('stage', 'enrolled')->count()],
            'contacts_today'  => ['total' => $newTotal, 'completed' => $newContacted, 'pending' => $newTotal - $newContacted],   // today's new leads: contacted vs still waiting
            'followups_today' => ['total' => $tasks('today_all'), 'pending' => $tasks('today_pending'), 'completed' => $tasks('today_done')],
            'followups_missed' => ['total' => $tasks('missed_all'), 'pending' => $tasks('missed_pending'), 'completed' => $tasks('missed_done')]
                + ['by_staff' => ($viewAll && !$staffId) ? $this->missedByStaff($companyId) : []],   // each person's own missed follow-ups — not one company-wide lump
            'by_stage'        => $this->inFunnelOrder($companyId, (clone $leads)->selectRaw('stage, count(*) as total')->groupBy('stage')->pluck('total', 'stage')),
            'by_category'     => (clone $leads)->selectRaw('category, count(*) as total')->groupBy('category')->pluck('total', 'category'),
            'by_source'       => (clone $leads)->selectRaw('source, count(*) as total')->groupBy('source')->pluck('total', 'source'),
            'by_priority'     => (clone $leads)->selectRaw('priority, count(*) as total')->groupBy('priority')->pluck('total', 'priority'),
            'conversion_rate' => $total > 0
                ? round(((clone $leads)->where('stage', 'enrolled')->count() / $total) * 100, 1)
                : 0,
        ];
    }

    /** Missed follow-ups per staff member (the person the follow-up is assigned to), highest first. @return list<array{id:int,name:string,pending:int,completed:int,total:int}> */
    private function missedByStaff(int $companyId): array
    {
        $svc = \App\Modules\Lead\Services\LeadFollowUpService::class;
        $count = fn (string $bucket) => $svc::scopeTasks(DB::table('crm_tasks as t')->where('t.company_id', $companyId)->whereNotNull('t.assigned_to'), $bucket)
            ->selectRaw('t.assigned_to as uid, COUNT(DISTINCT t.lead_id) n')->groupBy('t.assigned_to')->pluck('n', 'uid');
        $pending = $count('missed_pending'); $done = $count('missed_done');
        $names = DB::table('users')->where('company_id', $companyId)->whereIn('id', $pending->keys()->merge($done->keys())->unique())->pluck('name', 'id');

        return $names->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name, 'pending' => (int) ($pending[$id] ?? 0), 'completed' => (int) ($done[$id] ?? 0), 'total' => (int) ($pending[$id] ?? 0) + (int) ($done[$id] ?? 0)])
            ->sortByDesc('total')->values()->take(15)->all();
    }

    public function pushCrmOutbox(Lead $lead, string $event): void
    {
        try {
            DB::table('crm_sync_outbox')->insert([
                'company_id'  => $lead->company_id,
                'entity_type' => 'lead',
                'entity_id'   => $lead->id,
                'event'       => $event,
                'payload'     => json_encode([
                    'lead_id'     => $lead->id,
                    'stage'       => $lead->stage,
                    'category'    => $lead->category,
                    'priority'    => $lead->priority,
                    'source'      => $lead->source,
                    'assigned_to' => $lead->assigned_to,
                    'crm_id'      => $lead->crm_id,
                    'contact'     => $lead->contact ? ['phone' => $lead->contact->phone, 'name' => $lead->contact->name] : null,
                    'occurred_at' => now()->toIso8601String(),
                ]),
                'status'      => 'pending',
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        } catch (\Exception $e) {
            Log::error('CRM outbox push failed: ' . $e->getMessage());
        }
    }

    public function exportAll(int $companyId, LeadFilterDTO $filter): Collection
    {
        return $this->applyFilters(
            Lead::with(['contact', 'assignedTo', 'contact.labels', 'categoryLinks'])->where('company_id', $companyId),
            $filter,
        )
            ->latest()
            ->get();
    }

    /** CSV import is capped so one upload cannot tie up the request. */
    public const IMPORT_MAX_ROWS = 1000;

    /** Header spellings other CRMs / spreadsheets use → the field they mean. */
    private const IMPORT_ALIASES = [
        'phone' => ['phone', 'mobile', 'mobile_number', 'mobile_no', 'contact', 'contact_number', 'contact_no', 'phone_number', 'phone_no', 'whatsapp', 'whatsapp_number', 'client_phone', 'customer_phone'],
        'name' => ['name', 'client_name', 'customer_name', 'full_name', 'lead_name'],
        'email' => ['email', 'email_id', 'email_address'],
        'address' => ['address', 'location'],
        'pincode' => ['pincode', 'pin_code', 'pin', 'zip', 'zipcode', 'postal_code'],
        'state' => ['state'], 'district' => ['district', 'city'],
        'notes' => ['notes', 'note', 'remarks', 'remark', 'comment', 'comments'],
        'category' => ['category', 'lead_category', 'category_name'], 'stage' => ['stage', 'lead_stage', 'status'], 'priority' => ['priority'],
        'cost' => ['cost', 'amount', 'value'],
    ];

    public function import(int $companyId, int $userId, ImportLeadDTO $dto): LeadImport
    {
        $path = $dto->file->store("lead-imports/{$companyId}", 'local');

        $import = LeadImport::create([
            'company_id' => $companyId,
            'user_id'    => $userId,
            'file_path'  => $path,
            'status'     => 'processing',
        ]);

        $this->processImport($import, $companyId, $userId, $dto->options);

        return $import->fresh();
    }

    /** "with": the number already carries its country code. "without": add the default one (a leading 0 is dropped). */
    private function importPhone(string $raw, string $mode, string $country): string
    {
        $d = preg_replace('/\D/', '', $raw);
        if ($d === '' || $mode !== 'without') { return $d; }

        return $country . ltrim($d, '0');
    }

    private function processImport(LeadImport $import, int $companyId, int $userId, array $o = []): void
    {
        $handle = fopen(Storage::path($import->file_path), 'r');
        if ($handle === false) {
            $import->update(['status' => 'failed', 'errors' => ['Unable to open import file.']]);
            return;
        }

        // map each header to a field through the aliases (so "client name" / "contact number" / "address" just work)
        $headerLine = fgetcsv($handle) ?: [];
        $map = [];
        foreach ($headerLine as $idx => $h) {
            $key = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(ltrim((string) $h, "\xEF\xBB\xBF"))), '_');
            foreach (self::IMPORT_ALIASES as $field => $names) {
                if (in_array($key, $names, true) && !isset($map[$field])) { $map[$field] = $idx; }
            }
        }
        if (!isset($map['phone'])) {
            fclose($handle); Storage::delete($import->file_path);
            $import->update(['status' => 'failed', 'errors' => ['No phone column found — use a header such as "phone" or "contact number".']]);
            return;
        }

        $mode = $o['country_code_mode'] ?? 'with';
        $country = preg_replace('/\D/', '', (string) ($o['default_country_code'] ?? '91')) ?: '91';
        $stages = ['new', 'contacted', 'follow_up', 'enrolled', 'lost'];
        $imported = $skipped = $failed = 0; $errors = []; $row = 0;
        $get = fn (array $line, string $f) => isset($map[$f]) ? trim((string) ($line[$map[$f]] ?? '')) : '';

        while (($line = fgetcsv($handle)) !== false) {
            if (!array_filter($line, fn ($c) => trim((string) $c) !== '')) { continue; }   // blank line
            $row++;
            if ($row > self::IMPORT_MAX_ROWS) { $errors[] = 'Only the first ' . self::IMPORT_MAX_ROWS . ' rows were imported — split the file and upload the rest.'; break; }

            $phone = $this->importPhone($get($line, 'phone'), $mode, $country);
            if ($phone === '' || strlen($phone) < 8) { $errors[] = "Row {$row}: missing or invalid phone"; $failed++; continue; }

            try {
                $extra = array_filter(['address' => $get($line, 'address'), 'pincode' => $get($line, 'pincode'), 'state' => $get($line, 'state'), 'district' => $get($line, 'district')]);
                $contact = Contact::firstOrCreate(
                    ['company_id' => $companyId, 'phone' => $phone],
                    ['name' => $get($line, 'name') ?: null, 'email' => $get($line, 'email') ?: null, 'opted_in' => true, 'custom_fields' => $extra ?: null]
                );

                if (\App\Services\OpenLeadResolver::open($companyId, $contact->id)) { $skipped++; continue; }   // already has an open lead (any contact row of the number, any of the company's closed stages)

                $stage = strtolower(str_replace([' ', '-'], '_', $get($line, 'stage') ?: ($o['stage'] ?? 'new')));
                $priority = strtolower($get($line, 'priority') ?: ($o['priority'] ?? 'medium'));
                $priority = $priority === 'normal' ? 'medium' : $priority;
                $assignTo = !empty($o['assign_to']) && User::where('company_id', $companyId)->whereKey((int) $o['assign_to'])->exists() ? (int) $o['assign_to'] : null;

                Lead::create([
                    'company_id'  => $companyId,
                    'contact_id'  => $contact->id,
                    'stage'       => in_array($stage, $stages, true) ? $stage : 'new',
                    'priority'    => in_array($priority, ['low', 'medium', 'high'], true) ? $priority : 'medium',
                    'category'    => $get($line, 'category') ?: ($o['category'] ?? null),
                    'source'      => $o['source'] ?? 'import',
                    'notes'       => $get($line, 'notes') ?: null,
                    'cost'        => is_numeric($get($line, 'cost')) ? (float) $get($line, 'cost') : null,
                    'assigned_to' => $assignTo, 'assigned_by' => $assignTo ? $userId : null, 'assigned_at' => $assignTo ? now() : null,
                ]);
                $imported++;
            } catch (\Exception $e) {
                $errors[] = "Row {$row}: " . $e->getMessage();
                $failed++;
            }
        }

        fclose($handle);
        Storage::delete($import->file_path);

        $import->update([
            'status'   => 'done',
            'total'    => $imported + $skipped + $failed,
            'imported' => $imported,
            'skipped'  => $skipped,
            'failed'   => $failed,
            'errors'   => array_slice($errors, 0, 50),
        ]);
    }

    /** Stage counts in funnel order — the company's open stages in their set order, then won, then lost — not the order the database happened to return them. */
    private function inFunnelOrder(int $companyId, \Illuminate\Support\Collection $byStage): \Illuminate\Support\Collection
    {
        $rank = \App\Modules\Lead\Services\LeadStageService::all($companyId)
            ->sortBy(fn ($st) => [$st->type === 'open' ? 0 : ($st->type === 'won' ? 1 : 2), (int) $st->sort])->pluck('key')->values()->flip();
        return $byStage->sortBy(fn ($n, $key) => $rank[$key] ?? 9999);
    }
}
