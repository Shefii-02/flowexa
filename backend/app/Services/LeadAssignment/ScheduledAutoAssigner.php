<?php

namespace App\Services\LeadAssignment;

use App\Models\Company;
use App\Models\Lead;
use App\Models\LeadAssignmentRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The cron side of auto-assign. Routes every open lead that has no owner and no assignment in
 * flight through the LeadAssignmentEngine — which applies the Category & campaign routing rules,
 * then the company's method (round robin / weighted) and notification mode.
 * Used by `leads:process-unassigned` (each company when its run is due) and the "Run now" button.
 */
class ScheduledAutoAssigner
{
    private const SAFETY_NET_MINUTES = 5;   // instant mode: sweep for anything that slipped through

    public function __construct(private readonly LeadAssignmentEngine $engine) {}

    /** Is this company's cron run due right now? */
    public function isDue(LeadAssignmentRule $rule, ?Carbon $now = null): bool
    {
        if (!$rule->auto_assign_enabled) {
            return false;
        }
        $now ??= Carbon::now();
        $scheduled = $rule->auto_assign_run_mode === 'scheduled';
        $interval  = $scheduled ? max(1, (int) $rule->auto_assign_interval_minutes) : self::SAFETY_NET_MINUTES;

        if ($scheduled && $rule->auto_assign_run_start && $rule->auto_assign_run_end) {
            $local = $now->copy()->setTimezone($rule->timezone ?: 'Asia/Kolkata');
            $start = $local->copy()->setTimeFromTimeString((string) $rule->auto_assign_run_start);
            $end   = $local->copy()->setTimeFromTimeString((string) $rule->auto_assign_run_end);
            $inside = $start->lte($end) ? $local->betweenIncluded($start, $end) : ($local->gte($start) || $local->lte($end));   // overnight window
            if (!$inside) {
                return false;
            }
        }

        return !$rule->auto_assign_last_run_at || $rule->auto_assign_last_run_at->copy()->addMinutes($interval)->lte($now);
    }

    /** When will the next run happen (best effort — ignores the run window)? */
    public function nextRunAt(LeadAssignmentRule $rule): ?Carbon
    {
        if (!$rule->auto_assign_enabled) {
            return null;
        }
        $interval = $rule->auto_assign_run_mode === 'scheduled' ? max(1, (int) $rule->auto_assign_interval_minutes) : self::SAFETY_NET_MINUTES;
        return ($rule->auto_assign_last_run_at ?? now())->copy()->addMinutes($interval);
    }

    /**
     * @return array{routed:int, found:int, waiting:int, lost:int, failed:int, errors:string[], still_unassigned:int, skipped_off_source:int, duration_ms:int}  waiting = leads that were found but still have nobody to take them
     *
     * Two kinds of unassigned lead are picked up: ones never routed at all, and ones the engine already tried but could not place
     * (nobody online / at capacity / outside working hours → the AI agent held them and the lead stayed ownerless). The second kind
     * used to be skipped forever, which is why leads piled up unassigned. Same rule in every notification mode, with no "already in progress" exclusion.
     */
    public function runForCompany(Company $company, bool $manual = false): array
    {
        $startedAt = microtime(true);
        \App\Models\StaffAvailability::recountWorkload($company->id);   // lead limits are judged on what people really hold
        $auto = in_array(LeadAssignmentRule::where('company_id', $company->id)->value('notification_mode'), ['auto', 'silent'], true);
        $query = Lead::where('company_id', $company->id)->whereNull('assigned_to')
            ->whereNotIn('stage', ['enrolled', 'lost'])
            // No "assignment in progress" condition: every unassigned open lead is considered, whatever assignment rows it has (AI offer,
            // notify attempt, stale 'assigned', declined …). Only a lead that got an owner a moment ago is passed over (checked per lead below).
            ->with('contact');
        // leads from a switched-off source / account are left alone on purpose (not assigned, nobody notified): counted and reported, never silently dropped
        $skippedOff = 0;
        $offBreakdown = [];
        if ($off = \App\Services\LeadSourceGate::offConstraint((int) $company->id)) {
            $skippedOff = (clone $query)->where($off)->count();
            $offBreakdown = \App\Services\LeadSourceGate::offBreakdown((int) $company->id, $query);
            // excluded by id (not "NOT (source IN …)"): a lead with no source at all must stay in, and SQL's NULL logic would drop it
            $leads = (new Lead)->getTable();
            $query->whereNotIn("{$leads}.id", fn ($sub) => $sub->select('id')->from($leads)->where('company_id', $company->id)->where($off));
        }

        // Every waiting lead is considered, oldest first (ids grow with time) — in batches so a big backlog never sits in memory at once.
        // chunkById walks forward by id, so leads that get an owner mid-run (and drop out of the query) can't make it skip any.
        $routed = 0; $waiting = 0; $lost = 0; $found = 0; $failed = 0; $errors = [];
        $query->chunkById(200, function ($leads) use ($company, $auto, $manual, &$routed, &$waiting, &$lost, &$found, &$failed, &$errors) {
            $found += $leads->count();
            foreach ($leads as $lead) {
                if (Lead::whereKey($lead->id)->whereNotNull('assigned_to')->exists()) {
                    $found--;   // owned since the batch was read (e.g. routed instantly as it arrived) — nothing to do
                    continue;
                }
                // safety net: the query above already leaves these out
                if (\App\Services\LeadSourceGate::leadIsOff($lead)) {
                    $found--;
                    continue;
                }
                // nobody can be reached on this lead — close it with the reason instead of leaving it unassigned forever
                if (!self::hasValidPhone($lead->contact)) {
                    $lost += $this->markLostNoPhone($lead) ? 1 : 0;
                    continue;
                }
                try {
                    // the AI agent is holding this lead (nobody could take it when it arrived) — hand it to staff now if someone can
                    $stuck = $lead->assignments()->where('status', 'ai_handling')->whereNull('staff_id')->latest('id')->first();
                    if ($stuck && $auto) {
                        $this->engine->retryWaiting($company, $stuck, $manual) ? $routed++ : $waiting++;   // direct-assign modes: re-pick in place
                        continue;
                    }
                    if ($stuck) {
                        // nobody could take it anyway: keep the AI hold as it is (releasing + re-creating it every sweep piled up a dropped row each time)
                        if (!$manual && !$this->engine->hasCandidate($company, $lead)) { $waiting++; continue; }
                        $this->engine->releaseAiHold($stuck);   // accept / decline modes: close the AI hold, then notify staff afresh below
                    }
                    // already tried before and nobody can take it now (offline, at their lead limit, outside the chosen staff …): wait — another sweep would only
                    // pile up one more pending assignment row for the same lead every few minutes. A person pressing Run now (manual) always tries.
                    if (!$manual && $lead->assignments()->exists() && !$this->engine->hasCandidate($company, $lead)) { $waiting++; continue; }
                    // a retry replaces the earlier attempts that never reached anyone, instead of stacking beside them
                    $lead->assignments()->whereNull('staff_id')->whereIn('status', ['pending', 'notified'])->update(['status' => 'dropped']);
                    $a = $this->engine->assign($company, $lead->contact, $lead->source ?: 'organic', $lead->campaign_id, null, 'auto', $lead, null, null, false, null, $manual);
                    $a->status === 'ai_handling' ? $waiting++ : $routed++;   // handed to the AI agent = nobody could take it yet
                } catch (\Throwable $e) {
                    $failed++;
                    if (count($errors) < 3) { $errors[] = "lead #{$lead->id}: " . $e->getMessage(); }
                    Log::warning('Scheduled auto-assign failed', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
                }
            }
        });

        LeadAssignmentRule::where('company_id', $company->id)->update([
            'auto_assign_last_run_at' => now(), 'auto_assign_last_run_count' => $routed,
        ]);

        $rule = LeadAssignmentRule::where('company_id', $company->id)->first();
        $closed = $waiting > 0 && !$manual && $rule && !$rule->assign_outside_hours && !$this->engine->withinWorkingHours($company, $rule);   // the cron only hands out leads in working hours

        // the skip-reason report: a sweep that found work records what it placed and, for the leads it could not place, why (quiet sweeps are not logged)
        if ($routed + $waiting + $failed > 0) {
            $why = $waiting > 0 ? app(\App\Modules\Lead\Services\LeadService::class)->whyNoStaff((int) $company->id, false) : [];
            \App\Models\LeadAssignRun::record((int) $company->id, null, $manual ? 'run_now' : 'schedule', null, $routed, $waiting + $failed, $why);
        }

        // what is still unassigned afterwards, so "0 routed" can say how much is left
        $stillUnassigned = Lead::where('company_id', $company->id)->whereNull('assigned_to')->whereNotIn('stage', ['enrolled', 'lost'])->count();

        return ['routed' => $routed, 'found' => $found, 'waiting' => $waiting, 'lost' => $lost, 'failed' => $failed, 'errors' => $errors,
            'still_unassigned' => $stillUnassigned, 'skipped_off_source' => $skippedOff, 'skipped_off_breakdown' => $offBreakdown, 'outside_hours' => $closed,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)];
    }

    public const NO_PHONE_REASON = 'No valid contact phone number — closed automatically by auto-assign.';

    /** A phone is usable when it has 8–15 digits once spaces, +, dashes and brackets are stripped (E.164 length). No contact = no phone. */
    public static function hasValidPhone(?\App\Models\Contact $contact): bool
    {
        $digits = preg_replace('/\D+/', '', (string) ($contact?->phone ?? ''));
        return strlen($digits) >= 8 && strlen($digits) <= 15;
    }

    /** Move the lead to Lost with the reason, the same way a stage change is recorded (date, note, timeline entry). */
    private function markLostNoPhone(Lead $lead): bool
    {
        try {
            $from = $lead->stage;
            $lead->update(['stage' => 'lost', 'lost_at' => now(), 'close_reason' => self::NO_PHONE_REASON, 'verified_at' => null, 'verified_by' => null]);
            \App\Models\LeadEvent::create([
                'lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => null, 'event' => 'stage_changed',
                'payload' => ['from' => $from, 'to' => 'lost', 'reason' => self::NO_PHONE_REASON, 'auto' => true],
            ]);
            return true;
        } catch (\Throwable $e) {
            Log::warning('Auto-assign could not mark a lead without a phone as lost', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
            return false;
        }
    }
}
