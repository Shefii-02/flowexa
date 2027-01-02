<?php

namespace App\Modules\Lead\Services;

use App\Models\Company;
use App\Models\Lead;
use App\Models\LeadAssignmentRule;
use App\Models\LeadEvent;
use App\Models\StaffAvailability;
use App\Services\LeadAssignment\LeadAssignmentEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Applies a company's "Not attended" rules (see LeadAttendRules) — run every minute by `leads:sweep-not-attended`. */
class LeadAttendSweeper
{
    public function __construct(private readonly LeadAssignmentEngine $engine, private readonly LeadService $leads) {}

    /** @return array{new_leads:int, transferred_leads:int, missed_leads:int} leads moved per kind */
    public function run(Company $company): array
    {
        $rules = LeadAttendRules::for((int) $company->id);
        $rule = LeadAssignmentRule::where('company_id', $company->id)->first();
        $inHours = !$rule || $this->engine->withinWorkingHours($company, $rule);
        $moved = array_fill_keys(LeadAttendRules::KINDS, 0);
        foreach (LeadAttendRules::KINDS as $kind) {
            $r = $rules[$kind];
            if (!$r['enabled'] || ($r['working_hours_only'] && !$inHours)) { continue; }
            foreach ($this->due($company, $kind, $r) as $lead) {
                try { if ($this->move($company, $lead, $kind, $r)) { $moved[$kind]++; } }
                catch (\Throwable $e) { Log::warning('Not-attended rule failed', ['lead_id' => $lead->id, 'kind' => $kind, 'error' => $e->getMessage()]); }
            }
        }
        if (array_sum($moved) > 0) { StaffAvailability::recountWorkload((int) $company->id); }
        DB::table('lead_attend_rules')->where('company_id', $company->id)->update(['last_run_at' => now()]);
        return $moved;
    }

    /** Leads of this kind that have waited long enough and have not used up their moves. */
    private function due(Company $company, string $kind, array $r)
    {
        $cid = (int) $company->id;
        $q = Lead::where('company_id', $cid)->whereNotNull('assigned_to')->whereNotNull('assigned_at')->whereNotIn('stage', ['enrolled', 'lost'])->with('contact');
        $cut = now()->subMinutes((int) $r['minutes']);
        // "contacted" = a call / message / meeting logged after the lead reached this owner (a plain note is not a contact)
        $touched = fn ($x) => $x->select(DB::raw(1))->from('lead_activities as la')->whereColumn('la.lead_id', 'leads.id')->whereColumn('la.happened_at', '>=', 'leads.assigned_at')->where('la.kind', '!=', 'note');
        $transferred = fn ($x) => $x->whereNotNull('original_owner_id')->whereColumn('original_owner_id', '!=', 'assigned_to');

        if ($kind === 'new_leads') {
            $q->where('stage', 'new')->whereNull('followed_up_at')->where('assigned_at', '<=', $cut)->where(fn ($x) => $x->whereNull('original_owner_id')->orWhereColumn('original_owner_id', 'assigned_to'))->whereNotExists($touched);
        } elseif ($kind === 'transferred_leads') {
            $q->where($transferred)->where('assigned_at', '<=', $cut)->whereNotExists($touched);
        } else {
            $idle = (int) ($r['idle_days'] ?? 0);
            // a follow-up overdue by N minutes with no call on its day (same meaning as the Missed follow-ups list), counted from when this owner got the lead
            $missed = LeadFollowUpService::scopeTasks(DB::table('crm_tasks as t'), 'missed_pending')->where('t.company_id', $cid)->where('t.due_at', '<=', $cut)->select('t.lead_id');
            $q->where(function ($any) use ($missed, $cut, $idle) {
                $any->where(fn ($x) => $x->whereIn('leads.id', $missed)->where('assigned_at', '<=', $cut));
                if ($idle > 0) {   // no contact at all for N days (or none since the lead was assigned)
                    $any->orWhere(fn ($x) => $x->where('assigned_at', '<=', now()->subDays($idle))
                        ->whereNotExists(fn ($a) => $a->select(DB::raw(1))->from('lead_activities as la')->whereColumn('la.lead_id', 'leads.id')->where('la.kind', '!=', 'note')->where('la.happened_at', '>=', now()->subDays($idle))));
                }
            });
        }
        return $q->orderBy('assigned_at')->limit(200)->get()->filter(fn (Lead $l) => $this->movesDone($l, $kind) < (int) $r['max_moves']);
    }

    private function movesDone(Lead $lead, string $kind): int
    {
        return LeadEvent::where('lead_id', $lead->id)->where('event', 'attend_rule_moved')->get()->filter(fn ($e) => ($e->payload['rule'] ?? null) === $kind)->count();
    }

    private function move(Company $company, Lead $lead, string $kind, array $r): bool
    {
        $from = (int) $lead->assigned_to;
        $label = ['new_leads' => 'new lead not attended', 'transferred_leads' => 'transferred lead not attended', 'missed_leads' => 'missed lead not attended'][$kind];
        if ($r['action'] === 'unassign') {
            $this->leads->recall((int) $company->id, [$lead->id], false, null, null);
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $company->id, 'user_id' => null, 'event' => 'attend_rule_moved', 'payload' => ['rule' => $kind, 'from' => $from, 'to' => null, 'reason' => $label]]);
            \App\Jobs\NotifyLeadEvent::dispatch('recalled', $lead->id, $from);
            return true;
        }
        $exclude = [$from];
        if ($r['avoid_previous']) {
            $exclude = array_merge($exclude, array_filter([(int) $lead->original_owner_id]), LeadEvent::where('lead_id', $lead->id)->where('event', 'attend_rule_moved')->get()->pluck('payload.from')->filter()->map('intval')->all());
        }
        $pick = $this->engine->roundRobinPick($company, array_values(array_unique($exclude)));
        if (!$pick) { return false; }   // nobody available right now — tried again next minute
        DB::transaction(function () use ($lead, $pick, $from, $kind, $label, $company) {
            $lead->fixOriginalOwner();
            $lead->update(['assigned_to' => $pick->id, 'assigned_by' => null, 'assigned_at' => now()]);
            if (Schema::hasTable('crm_tasks')) { DB::table('crm_tasks')->where('lead_id', $lead->id)->where('status', 'open')->where('assigned_to', $from)->update(['assigned_to' => $pick->id]); }
            \App\Models\WaConversation::where('company_id', $company->id)->where('contact_id', $lead->contact_id)->where('assigned_to', $from)->update(['assigned_to' => $pick->id]);
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $company->id, 'user_id' => null, 'event' => 'assigned', 'payload' => ['from' => $from, 'to' => $pick->id, 'assigned_by' => null, 'auto' => true, 'reason' => $label]]);
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $company->id, 'user_id' => null, 'event' => 'attend_rule_moved', 'payload' => ['rule' => $kind, 'from' => $from, 'to' => $pick->id, 'reason' => $label]]);
        });
        \App\Jobs\NotifyLeadEvent::dispatch('transferred_out', $lead->id, $from);
        \App\Jobs\NotifyLeadEvent::dispatch('transferred_in', $lead->id, (int) $pick->id);
        return true;
    }
}
