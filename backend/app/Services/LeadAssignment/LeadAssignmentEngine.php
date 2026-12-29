<?php

namespace App\Services\LeadAssignment;

use App\Jobs\CheckLeadSla;
use App\Jobs\NotifyStaffNewLead;
use App\Jobs\SendLeadNotifications;
use App\Models\Company;
use App\Models\CompanyHoliday;
use App\Models\CompanyWorkingHour;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\LeadAssignmentRule;
use App\Models\LeadRoutingRule;
use App\Models\StaffAvailability;
use App\Models\User;
use App\Models\WaConversation;
use Illuminate\Support\Carbon;
use App\Modules\WaChat\Models\AiAgentSession;
use Illuminate\Support\Facades\DB;

class LeadAssignmentEngine
{
    public function __construct(
        private readonly StaffScorer $scorer,
        private readonly DuplicateLeadDetector $detector,
        private readonly LeadActivityLogger $activity,
        private readonly StaffPoolResolver $pools,
    ) {}

    public function assign(
        Company $company,
        Contact $contact,
        string $sourceType = 'organic',
        ?int $campaignId = null,
        ?string $sourceRef = null,
        string $assignmentType = 'auto',
        ?Lead $lead = null,
        ?array $onlyStaffIds = null,   // limit the candidate pool (WA Cloud reply routing); null = any eligible staff
        ?string $strategyOverride = null,   // manual "Auto assign" button: 'algorithm' | 'round_robin' — assigns instantly, ignores working hours
        array|bool|null $poolOverride = false,   // manual button only: false = follow the routing rules / default pool, null = every available staff member, array = exactly these (see StaffPoolResolver)
        ?bool $notify = null,   // manual button only: false = no notification to the staff member, true = notify, null = follow the company's mode
        bool $ignoreHours = false,   // an admin pressed Run now: working hours are not asked (the cron still asks)
    ): LeadAssignment {
        $rule = LeadAssignmentRule::where('company_id', $company->id)->first()
            ?? LeadAssignmentRule::create(LeadAssignmentRule::defaultForCompany($company->id));
        StaffAvailability::recountWorkload((int) $company->id);   // lead limits are judged on what people really hold, not on a counter that can drift (the owner reached 51/50)

        if ($strategyOverride) {
            // in-memory only (never saved): the admin picked the method for this click
            $rule->strategy = $strategyOverride;
            // the button never runs the accept / decline ceremony; whether the person is told follows the ticked option, else the company's mode
            $rule->notification_mode = ($notify === false || ($notify === null && $rule->notification_mode === 'silent')) ? 'silent' : 'auto';
        }

        // Category / campaign routing: matching leads go only to the employees (and, optionally,
        // the method) set on a routing rule. An explicit pool from the caller (WA Cloud) wins.
        $routing = LeadRoutingRule::matchFor($company->id, $lead?->categoryNames(), $campaignId ?? $lead?->campaign_id, $lead?->language);
        if ($routing && $routing->strategy && !$strategyOverride) {
            $rule->strategy = $routing->strategy;   // in-memory only
        }

        $callerPool = (bool) $onlyStaffIds;   // WA Cloud reply routing passes its own pool — that keeps the availability check
        // Who may receive the lead: the matching routing rule's staff choice, else the company-wide one
        // (all / attendance-online / selected / selected + online). A pool the caller passed in (WA Cloud) wins.
        // Attendance-based pool but no HR section → everyone (or the picked staff), assigned round robin — the simple method
        $poolScope = $routing ? ($routing->staff_scope ?: 'selected') : $rule->staff_scope;
        if ($poolOverride === false && !$onlyStaffIds && !$strategyOverride && $this->pools->fallsBackToEveryone($company->id, $poolScope)) {
            $rule->strategy = 'round_robin';   // in-memory only
        }

        if ($poolOverride !== false) {
            $onlyStaffIds = $poolOverride;   // the admin chose the pool for this click — it beats rules and the default pool
        } elseif (!$onlyStaffIds) {
            $onlyStaffIds = $routing
                ? $this->pools->resolve($company->id, $routing->staff_scope ?: 'selected', $routing->staff_ids)
                : $this->pools->resolve($company->id, $rule->staff_scope, $rule->staff_ids);
        }

        // "All staff" and "Selected staff (any time)" do not ask whether the person is online; every other choice does.
        // (the Auto assign button following the routing rules counts too — only a hand-picked pool or a WA Cloud pool has its own say)
        $ignoreByScope = $poolOverride === false && !$callerPool && $this->pools->ignoresAvailability($poolScope);
        // attendance drives availability: "All staff" no longer skips the clock-in check, and the pool shrinks to who is clocked in
        // (only "Selected staff — any time" and a pool the admin picked for one click are exempt: those are explicit choices)
        if ($poolOverride === false && $poolScope !== 'selected_any' && $this->gateAbsent($rule, (int) $company->id)) {
            $ignoreByScope = false;
            $onlyStaffIds = $this->pools->gate((int) $company->id, $onlyStaffIds ?: null);
        }

        // A customer whose earlier lead was marked Lost (it may have been a doubt or a technical slip) and who comes back: the same staff member gets it again —
        // none of the routing rules, pool, working hours or lead limits are asked. A manual "Auto assign" click (strategyOverride) still means what it says.
        if (! $strategyOverride && $lead && ($returning = $this->returningStaffFor($company, $contact, $lead))) {
            return DB::transaction(function () use ($company, $contact, $campaignId, $sourceType, $sourceRef, $rule, $lead, $returning) {
                $assignment = LeadAssignment::create([
                    'company_id' => $company->id, 'contact_id' => $contact->id, 'lead_id' => $lead->id, 'campaign_id' => $campaignId, 'source_type' => LeadAssignment::mapLeadSource($sourceType), 'source_ref' => $sourceRef,
                    'status' => 'pending', 'assignment_type' => 'auto', 'priority' => $this->calculatePriority($contact, ['is_duplicate' => true, 'recommended_action' => 'assign_same_staff']), 'response_sla_minutes' => $rule->sla_minutes, 'routing_strategy' => $rule->strategy,
                    'notes' => 'Returning customer — their earlier lead was marked lost, so it goes back to the same staff member.',
                ]);
                $contact->increment('total_leads_count', 1, ['current_assignment_id' => $assignment->id, 'last_lead_at' => now()] + ($contact->first_lead_at ? [] : ['first_lead_at' => now()]));
                $this->assignToStaff($assignment, $returning, $rule, 'returning_customer');
                return $assignment;
            });
        }

        $dupCheck = $this->detector->check($company, $contact, $campaignId, $lead);

        // Handle duplicate according to rule
        if ($dupCheck['is_duplicate']) {
            match ($dupCheck['recommended_action']) {
                'merge' => null, // fall through to create (we still create a new record for tracking)
                'notify_admin' => null,
                default => null,
            };

            // If assign_same_staff and previous staff is available, route there
            if (
                $dupCheck['recommended_action'] === 'assign_same_staff' &&
                $dupCheck['previous_staff'] !== null
            ) {
                $assignmentType = 'auto';
            }
        }

        return DB::transaction(function () use (
            $company, $contact, $campaignId, $sourceType, $sourceRef,
            $assignmentType, $rule, $dupCheck, $lead, $onlyStaffIds, $strategyOverride, $routing, $poolOverride, $ignoreByScope, $ignoreHours
        ) {
            $resolvedType = $rule->notification_mode === 'uber' ? 'notification' : $assignmentType;

            $assignment = LeadAssignment::create([
                'company_id'           => $company->id,
                'contact_id'           => $contact->id,
                'lead_id'              => $lead?->id,
                'campaign_id'          => $campaignId,
                'source_type'          => LeadAssignment::mapLeadSource($sourceType),
                'source_ref'           => $sourceRef,
                'status'               => 'pending',
                'assignment_type'      => $resolvedType,
                'priority'             => $this->calculatePriority($contact, $dupCheck),
                'response_sla_minutes' => $rule->sla_minutes,
                'candidate_staff_ids'  => $onlyStaffIds ?: null,
                'ignore_availability'  => $ignoreByScope,
                'routing_strategy'     => $rule->strategy,
                'routing_rule_id'      => $routing?->id,
                'notes'                => $dupCheck['is_duplicate'] ? $dupCheck['reason'] : null,
            ]);

            $updatePayload = [
                'current_assignment_id' => $assignment->id,
                'last_lead_at'          => now(),
            ];
            if (!$contact->first_lead_at) {
                $updatePayload['first_lead_at'] = now();
            }
            // increment() — a DB::raw() inside update() cannot pass the model's integer cast on total_leads_count
            $contact->increment('total_leads_count', 1, $updatePayload);

            // Outside the company's working hours (per-weekday schedule + holiday
            // overrides) → hand straight to the AI agent so the lead isn't dropped.
            if (!$strategyOverride && !$ignoreHours && !$rule->assign_outside_hours && !$this->withinWorkingHours($company, $rule)) {
                $this->startAiAgent($assignment, $company, $contact);
                $assignment->update(['transfer_reason' => 'Received outside working hours — AI agent engaged.']);
                return $assignment;
            }

            // Same-contact duplicate whose rule says "keep the same staff" → route straight back
            // to them (skipping the notify ceremony) as long as they can still take it, for both
            // notification modes below.
            if ($dupCheck['is_duplicate'] && $dupCheck['recommended_action'] === 'assign_same_staff' && $dupCheck['previous_staff']) {
                $prevStaff = $dupCheck['previous_staff'];
                $prevAllowed = !$onlyStaffIds || in_array($prevStaff->id, $onlyStaffIds, true);
                $prevAvail = StaffAvailability::ensureExists($company->id, $prevStaff->id);
                $prevScore = $this->scorer->score($prevStaff, $prevAvail, $rule, $dupCheck['previous_assignment']);
                if ($prevAllowed && $prevScore > 0) {
                    $this->assignToStaff($assignment, $prevStaff, $rule, 'same_staff');
                    return $assignment;
                }
            }

            // notification_mode "auto" is the only mode that skips the accept/reject ceremony — it
            // instant-assigns via whichever strategy the rule uses (round robin or the weighted
            // algorithm), falling back to the AI agent only if nobody is available at all.
            if (in_array($rule->notification_mode, ['auto', 'silent'], true)) {
                // An admin who picked the pool by hand (the Auto assign button) means those people — online status is not asked.
                // Capacity, an active account and access to leads still apply.
                $ignoreAvailability = $poolOverride !== false || $ignoreByScope;
                $staff = ($rule->strategy ?? 'algorithm') === 'round_robin'
                    ? $this->roundRobinPick($company, [], $onlyStaffIds ?? [], $ignoreAvailability)
                    : ($this->scorer->rankStaff($company, $rule, $dupCheck['previous_assignment'] ?? null, [], $onlyStaffIds ?? [], $ignoreAvailability)->first()->staff ?? null);

                if ($staff) {
                    $this->assignToStaff($assignment, $staff, $rule);
                } elseif ($strategyOverride) {
                    // manual run: leave the lead exactly as it was (the transaction rolls back) — never quietly hand it to the AI agent
                    throw new NoEligibleStaffException('No staff could take this lead.');
                } else {
                    $assignment->update(['transfer_reason' => 'No staff were available (offline, away, at capacity or outside the chosen staff) — AI agent engaged.']);
                    $this->startAiAgent($assignment, $company, $contact);
                }
                return $assignment;
            }

            // "hybrid" and "uber" both notify one staff member at a time — in round-robin or
            // weighted-score order per the rule's strategy (see SendLeadNotifications) — and wait
            // for an explicit Accept/Decline, cascading to the next candidate on decline or on
            // notification_timeout_seconds with no response, until max_notification_rounds is hit
            // and the AI agent takes over.
            dispatch(new SendLeadNotifications($assignment->id, $rule->id));
            return $assignment;
        });
    }

    /**
     * A lead the engine could not place when it arrived — nobody was online, everyone at capacity, or it came in outside working hours,
     * so the AI agent took it and the lead stayed unassigned. Try again now with the same rules; true = a staff member took it.
     * (Only for "Auto-assign" mode; the accept/decline modes have their own cascade.)
     */
    public function retryWaiting(Company $company, LeadAssignment $assignment, bool $ignoreHours = false): bool
    {
        $rule = LeadAssignmentRule::where('company_id', $company->id)->first();
        if (!$rule || !in_array($rule->notification_mode, ['auto', 'silent'], true) || (!$ignoreHours && !$rule->assign_outside_hours && !$this->withinWorkingHours($company, $rule))) {
            return false;
        }
        $lead = $assignment->lead_id ? Lead::find($assignment->lead_id) : null;
        $routing = LeadRoutingRule::matchFor($company->id, $lead?->categoryNames(), $assignment->campaign_id ?? $lead?->campaign_id, $lead?->language);
        if ($routing && $routing->strategy) {
            $rule->strategy = $routing->strategy;   // in-memory only
        }
        $scope = $routing ? ($routing->staff_scope ?: 'selected') : $rule->staff_scope;
        if ($this->pools->fallsBackToEveryone($company->id, $scope)) {
            $rule->strategy = 'round_robin';
        }
        $pool = $routing
            ? $this->pools->resolve($company->id, $routing->staff_scope ?: 'selected', $routing->staff_ids)
            : $this->pools->resolve($company->id, $rule->staff_scope, $rule->staff_ids);
        $ignore = $this->pools->ignoresAvailability($scope);
        if ($scope !== 'selected_any' && $this->gateAbsent($rule, (int) $company->id)) {
            $ignore = false;
            $pool = $this->pools->gate((int) $company->id, $pool);
        }

        return DB::transaction(function () use ($company, $assignment, $rule, $pool, $ignore) {
            $staff = ($rule->strategy ?? 'algorithm') === 'round_robin'
                ? $this->roundRobinPick($company, [], $pool ?? [], $ignore)
                : ($this->scorer->rankStaff($company, $rule, null, [], $pool ?? [], $ignore)->first()->staff ?? null);
            if (!$staff) {
                return false;
            }
            $this->assignToStaff($assignment, $staff, $rule);
            $assignment->update(['transfer_reason' => 'Assigned after waiting — a staff member became available.']);
            if ($assignment->ai_agent_session_id) {
                AiAgentSession::find($assignment->ai_agent_session_id)?->update(['status' => 'handed_off']);
            }
            return true;
        });
    }

    /**
     * Could ANY staff member take this lead right now (same pool, availability and limit rules as assign())? Changes nothing — used before a held
     * lead is released and re-routed, so a sweep that cannot place it leaves its rows alone instead of dropping one and creating another each time.
     */
    /** Should people who are on leave / not clocked in be left out? The "Skip people on leave / not clocked in" tick box AND the company's HR auto-availability. */
    private function gateAbsent(LeadAssignmentRule $rule, int $companyId): bool
    {
        return ($rule->skip_absent_staff ?? true) && $this->pools->attendanceGated($companyId);
    }

    public function hasCandidate(Company $company, ?Lead $lead, ?int $campaignId = null): bool
    {
        $rule = LeadAssignmentRule::where('company_id', $company->id)->first();
        if (!$rule) { return false; }
        $routing = LeadRoutingRule::matchFor($company->id, $lead?->categoryNames(), $campaignId ?? $lead?->campaign_id, $lead?->language);
        $scope = $routing ? ($routing->staff_scope ?: 'selected') : $rule->staff_scope;
        $pool = $routing ? $this->pools->resolve($company->id, $scope, $routing->staff_ids) : $this->pools->resolve($company->id, $rule->staff_scope, $rule->staff_ids);
        $ignore = $this->pools->ignoresAvailability($scope);
        if ($scope !== 'selected_any' && $this->gateAbsent($rule, (int) $company->id)) { $ignore = false; $pool = $this->pools->gate((int) $company->id, $pool); }
        return $this->scorer->rankStaff($company, $rule, null, [], $pool ?? [], $ignore)->isNotEmpty();
    }

    /**
     * Take a lead back from the AI agent so it can be routed to staff again (accept / decline modes, which have no in-place retry):
     * the AI hold is closed and its session handed off; the caller then runs a normal assign().
     */
    public function releaseAiHold(LeadAssignment $assignment): void
    {
        DB::transaction(function () use ($assignment) {
            $assignment->update(['status' => 'dropped', 'transfer_reason' => 'Handed from the AI agent back to staff routing.']);
            if ($assignment->ai_agent_session_id) {
                AiAgentSession::find($assignment->ai_agent_session_id)?->update(['status' => 'handed_off']);
            }
        });
    }

    /**
     * Who had this customer's LAST lead — when that lead ended Lost and the person is still active and can open leads. Null when the company switched this off, the last lead
     * was not lost, or that person is gone (the normal rules then pick someone).
     */
    public function returningStaffFor(Company $company, Contact $contact, Lead $lead): ?User
    {
        if (! \App\Modules\Lead\Services\LeadRules::get((int) $company->id)['lost_returns_to_same_staff']) { return null; }
        $lost = array_unique(array_merge(['lost'], \App\Modules\Lead\Services\LeadStageService::keysOfType((int) $company->id, 'lost')));
        // only the customer's LAST lead counts (one customer = one contact = one number): if it ended Lost, its staff member gets the new one; if it was won / enrolled / is
        // still open — or an older lead was lost but a later one was not — the normal rules decide
        $prev = Lead::where('company_id', $company->id)->where('contact_id', $contact->id)->where('id', '!=', $lead->id)->orderByDesc('id')->first();
        if (! $prev || ! in_array($prev->stage, $lost, true) || ! $prev->assigned_to) { return null; }
        $u = User::where('company_id', $company->id)->where('is_active', true)->find($prev->assigned_to);
        return $u && $u->hasAnyPermission(['leads.view', 'leads.manage']) ? $u : null;
    }

    public function assignToStaff(LeadAssignment $assignment, User $staff, LeadAssignmentRule $rule, ?string $method = null): void
    {
        $method ??= $rule->strategy ?: 'algorithm';
        // a new lead picked for someone on leave can go to whoever covers them (company setting)
        try { $to = app(\App\Modules\Lead\Services\LeadHandoverService::class)->redirectNewLead((int) $assignment->company_id, (int) $staff->id); if ($to !== (int) $staff->id && ($cover = User::find($to))) { $staff = $cover; } } catch (\Throwable $e) { /* keep the pick */ }
        $wasTransfer = $assignment->staff_id && $assignment->staff_id !== $staff->id && $assignment->exists;

        $assignment->update([
            'staff_id'          => $staff->id,
            'status'            => 'assigned',
            'accepted_at'       => now(),
            'assignment_method' => $method,
        ]);

        $this->bumpWorkload($assignment->company_id, $staff);

        $this->activity->syncAssignee($assignment, $staff->id);
        if (!$wasTransfer) {
            $this->activity->log($assignment, 'lead_assigned', ['staff_id' => $staff->id, 'staff_name' => $staff->name, 'method' => $method, 'mode' => $assignment->assignment_type, 'routing_rule' => $assignment->routing_rule_id ? LeadRoutingRule::find($assignment->routing_rule_id)?->name : null]);
        }

        $this->syncConversationOwner($assignment, $staff->id);

        // "silent" mode: the lead is simply theirs — no push / WhatsApp / in-app alert
        if ($rule->notification_mode !== 'silent') {
            dispatch(new NotifyStaffNewLead($assignment->id, $staff->id));
        }

        dispatch(new CheckLeadSla($assignment->id))
            ->delay(now()->addMinutes($assignment->response_sla_minutes));
    }

    /** One more open lead for this staff member; flips them to busy at their max_leads. */
    public function bumpWorkload(int $companyId, User $staff): void
    {
        $availability = StaffAvailability::ensureExists($companyId, $staff->id);
        $availability->increment('current_leads_count');
        $availability->increment('today_leads_count');
        StaffAvailability::stampTurn($staff->id);   // round robin: the person served longest ago goes next

        if ($staff->max_leads > 0 && $availability->fresh()->current_leads_count >= $staff->max_leads) {
            $availability->update(['status' => 'busy', 'is_available' => false]);
        }
    }

    /**
     * Keeps the WA Cloud shared inbox in step with who actually owns this lead —
     * ConversationController scopes both the inbox list and replying to
     * WaConversation.assigned_to, so every path that hands a lead to a staff member
     * (auto-assign, manual transfer, accepting a notification) moves the matching
     * conversation(s) for this contact to the same person, rather than leaving inbox
     * access as a separately-claimed thing that can drift from who the lead is actually
     * assigned to. WA Chat has no equivalent Laravel-side conversation table (its chat UI
     * talks to the gateway directly) — see the assignment indicator added there instead.
     */
    public function syncConversationOwner(LeadAssignment $assignment, int $staffId): void
    {
        if (!$assignment->contact_id) {
            return;
        }

        WaConversation::where('company_id', $assignment->company_id)
            ->where('contact_id', $assignment->contact_id)
            ->update(['assigned_to' => $staffId]);
    }

    public function startAiAgent(LeadAssignment $assignment, Company $company, Contact $contact): void
    {
        // No active AI agent set up → nothing can handle this lead, so don't open a phantom session (it inflated the AI conversation counts).
        // The lead stays pending for staff routing instead.
        if (!\App\Modules\WaChat\Models\AgentPlaybook::where('company_id', $company->id)->where('is_active', true)->exists()) {
            $assignment->update(['transfer_reason' => trim(($assignment->transfer_reason ?? '') . ' No AI agent is set up, so the lead is waiting for staff.')]);
            return;
        }

        $session = AiAgentSession::create([
            'company_id'      => $company->id,
            'contact_phone'   => $contact->phone,
            'status'          => 'active',
            'waha_session_id' => null,
        ]);

        $assignment->update([
            'status'               => 'ai_handling',
            'ai_takeover_at'       => now(),
            'ai_agent_session_id'  => $session->id,
        ]);

        $this->activity->log($assignment, 'lead_ai_handoff', ['reason' => $assignment->transfer_reason]);
    }

    /** Least-loaded available staff member, then longest-idle (round-robin) — optionally skipping candidates already tried for this assignment. */
    public function roundRobinPick(Company $company, array $excludeStaffIds = [], array $onlyStaffIds = [], bool $ignoreAvailability = false): ?User
    {
        $rr = LeadAssignmentRule::rrChecks((int) $company->id);   // the three Simple round robin checkboxes
        if ($ignoreAvailability || !$rr['available']) {
            return $this->pickIgnoringAvailability($company, $excludeStaffIds, $onlyStaffIds, $rr);
        }

        // Round robin reads staff_availability rows — but a staff member who has never been routed to has none yet, so they
        // were invisible and every lead fell through to the AI agent. Give anyone who can hold leads a row first.
        User::where('company_id', $company->id)->where('is_active', true)
            ->when($onlyStaffIds, fn ($q) => $q->whereIn('id', $onlyStaffIds))
            ->whereDoesntHave('availability')
            ->limit(500)->with('role')->get()->filter(fn (User $u) => $u->hasAnyPermission(['leads.view', 'leads.manage']))
            ->each(fn (User $u) => StaffAvailability::ensureExists($company->id, $u->id));

        $candidate = StaffAvailability::query()
            ->where('company_id', $company->id)
            ->where('is_available', true)
            ->whereNotIn('status', ['offline', 'busy'])
            ->when($excludeStaffIds, fn ($q) => $q->whereNotIn('staff_id', $excludeStaffIds))
            ->when($onlyStaffIds, fn ($q) => $q->whereIn('staff_id', $onlyStaffIds))
            ->whereHas('staff', fn ($q) => $q->where('is_active', true)->where('max_leads', '>', 0)->whereRaw('(SELECT COUNT(*) FROM leads WHERE leads.assigned_to = users.id AND leads.deleted_at IS NULL AND leads.stage NOT IN (\'enrolled\', \'lost\')) < users.max_leads'))
            ->when($rr['load'], fn ($q) => $q
                ->when($rr['weightage'] ?? true, fn ($w) => $w->orderByRaw('today_leads_count / GREATEST(COALESCE((SELECT lead_weight FROM users WHERE users.id = staff_availability.staff_id), 1), 1)'))   // weightage: a weight-2 person is due twice the leads of a weight-1 colleague
                ->orderBy('today_leads_count'))
            // "longest idle" = longest since a lead was last given (or offered) to them — never-served first; clock-in time only breaks ties
            ->when($rr['idle'] && StaffAvailability::hasRotationColumn(), fn ($q) => $q->orderByRaw('last_assigned_at IS NULL DESC')->orderBy('last_assigned_at'))
            ->when($rr['idle'], fn ($q) => $q->orderByRaw('last_seen_at IS NULL DESC')->orderBy('last_seen_at'))
            ->when(!$rr['idle'] && StaffAvailability::hasRotationColumn(), fn ($q) => $q->orderByRaw('last_assigned_at IS NULL DESC')->orderBy('last_assigned_at'))   // still rotate on ties
            ->orderBy('staff_id')
            ->lockForUpdate()   // inside assign()'s transaction: a concurrent lead waits, then sees the bumped count and picks someone else
            ->first();

        return $candidate?->staff;
    }

    /**
     * Round robin over exactly the people asked for, whether or not they are marked online: active, able to open leads and under
     * their lead cap, fewest leads today first, then the one idle longest. Used when an admin picks the staff by hand.
     */
    private function pickIgnoringAvailability(Company $company, array $excludeStaffIds, array $onlyStaffIds, array $rr = ['load' => true, 'idle' => true]): ?User
    {
        $users = User::where('company_id', $company->id)->where('is_active', true)
            ->when($excludeStaffIds, fn ($q) => $q->whereNotIn('id', $excludeStaffIds))
            ->when($onlyStaffIds, fn ($q) => $q->whereIn('id', $onlyStaffIds))
            ->with('role')->orderBy('id')->get()
            ->filter(fn (User $u) => $u->hasAnyPermission(['leads.view', 'leads.manage']));
        if ($users->isEmpty()) {
            return null;
        }

        foreach ($users as $u) { StaffAvailability::ensureExists($company->id, $u->id); }
        $rows = StaffAvailability::whereIn('staff_id', $users->pluck('id'))->lockForUpdate()->get()->keyBy('staff_id');   // a concurrent lead waits, then sees the bumped count

        return $users
            ->filter(fn (User $u) => $u->max_leads > 0 && (int) ($rows[$u->id]->current_leads_count ?? 0) < $u->max_leads)
            ->sortBy(fn (User $u) => [
                ($rr['load'] ?? true) ? (int) ($rows[$u->id]->today_leads_count ?? 0) / (($rr['weightage'] ?? true) ? max(1, (int) ($u->lead_weight ?? 1)) : 1) : 0,
                ($rr['load'] ?? true) ? (int) ($rows[$u->id]->today_leads_count ?? 0) : 0,
                StaffAvailability::hasRotationColumn() ? ($rows[$u->id]->last_assigned_at?->getTimestamp() ?? 0) : 0,   // strict rotation: never-served first, then longest since served
                ($rr['idle'] ?? true) ? ($rows[$u->id]->last_seen_at?->getTimestamp() ?? 0) : 0,
                $u->id])
            ->first();
    }

    /**
     * Is "now" (in the rule timezone) inside the company's working hours?
     * Falls back to the rule's global start/end/days when no per-weekday rows
     * exist. A holiday override for the date always means closed.
     */
    public function withinWorkingHours(Company $company, LeadAssignmentRule $rule): bool
    {
        $tz = $rule->timezone ?: 'Asia/Kolkata';
        $now = Carbon::now($tz);

        if (CompanyHoliday::where('company_id', $company->id)->whereDate('date', $now->toDateString())->exists()) {
            return false;
        }

        $row = CompanyWorkingHour::where('company_id', $company->id)->where('weekday', (int) $now->dayOfWeek)->first();

        if ($row) {
            if (!$row->is_open) {
                return false;
            }
            $start = $now->copy()->setTimeFromTimeString((string) $row->start_time);
            $end   = $now->copy()->setTimeFromTimeString((string) $row->end_time);
        } else {
            $openDays = $rule->working_days ?: [1, 2, 3, 4, 5];
            if (!in_array((int) $now->dayOfWeek, $openDays, true)) {
                return false;
            }
            $start = $now->copy()->setTimeFromTimeString((string) ($rule->working_hours_start ?: '09:00:00'));
            $end   = $now->copy()->setTimeFromTimeString((string) ($rule->working_hours_end ?: '18:00:00'));
        }

        return $now->betweenIncluded($start, $end);
    }

    public function calculatePriority(Contact $contact, array $dupCheck): int
    {
        $priority = 5;
        $score = $contact->lead_score ?? 0;

        if ($score > 75) $priority = 1;
        elseif ($score > 50) $priority = 3;

        if ($dupCheck['is_duplicate'] && $dupCheck['recommended_action'] === 'assign_same_staff') {
            $priority = min($priority, 2);
        }

        if ($contact->lead_stage === 'converted') {
            $priority = min($priority, 2);
        }

        return $priority;
    }
}
