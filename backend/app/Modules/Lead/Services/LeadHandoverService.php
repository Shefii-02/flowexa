<?php

namespace App\Modules\Lead\Services;

use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Models\LeadHandover;
use App\Services\UserNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Hands a lead's follow-up work to someone else — for a few days (temporary cover that can be recalled) or for good — and remembers who had it.
 *  - The ORIGINAL OWNER (leads.original_owner_id) is set once and never changed by a handover.
 *  - Temporary cover moves the lead's open follow-ups (and, unless told not to, the lead itself) to the cover. Handing a covered lead on
 *    again (A → B → C) closes B's cover as "handed_on" and opens C's.
 *  - Recall is task-level: open follow-ups with the cover go back to the original owner; finished work stays with who did it. A lead that
 *    was closed meanwhile, or that someone else moved, is left where it is.
 */
class LeadHandoverService
{
    /** Cover for [staff] until the end of $endsAt's day. */
    public function temporary(Lead $lead, int $toUserId, Carbon $endsAt, string $reason, ?string $notes, ?int $by, bool $moveLead = true): LeadHandover
    {
        $this->assertOpen($lead);
        if ($endsAt->copy()->endOfDay()->lte(now())) { throw new LeadHandoverException('The cover must end today or later.'); }

        return DB::transaction(function () use ($lead, $toUserId, $endsAt, $reason, $notes, $by, $moveLead) {
            $lead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $holder = $this->currentHandlerId($lead);
            if (!$holder) { throw new LeadHandoverException('Assign this lead to someone first, then it can be covered.'); }
            $this->assertCanTake($lead->company_id, $toUserId, $holder);
            $this->fixOriginalOwner($lead);

            $prev = $this->active($lead);
            if ($prev && $toUserId === (int) $prev->return_to_user_id) { return $this->recall($prev, $by); }   // "hand on" to the person it returns to = hand it back
            $returnTo = (int) ($prev?->return_to_user_id ?: $holder);   // whoever held the lead when the cover began, kept through A → B → C
            $prev?->update(['status' => 'handed_on', 'ended_at' => now(), 'ended_by' => $by]);

            $moved = $this->moveOpenFollowUps($lead, $holder, $toUserId);
            if ($moveLead) { $lead->forceFill(['assigned_to' => $toUserId, 'assigned_by' => $by, 'assigned_at' => now()])->save(); }

            $h = LeadHandover::create([
                'company_id' => $lead->company_id, 'lead_id' => $lead->id, 'original_owner_id' => $lead->original_owner_id, 'from_user_id' => $holder ?: null, 'to_user_id' => $toUserId,
                'type' => 'temporary', 'status' => 'active', 'reason' => $reason, 'notes' => $notes, 'starts_at' => now(), 'ends_at' => $endsAt->copy()->endOfDay(),
                'moved_lead' => $moveLead, 'task_ids' => $moved, 'parent_id' => $prev?->id, 'return_to_user_id' => $returnTo, 'created_by' => $by,
            ]);
            $this->event($lead, 'handover_temporary', ['handover' => $h->id, 'from' => $holder, 'to' => $toUserId, 'until' => $h->ends_at->toDateString(), 'reason' => $reason, 'tasks' => count($moved), 'moved_lead' => $moveLead], $by);
            $this->notify([$toUserId, (int) $lead->original_owner_id], $lead, 'Lead covered', 'is with you until ' . $h->ends_at->format('d M') . '.', $toUserId);
            return $h;
        });
    }

    /** Give the lead (and its open follow-ups) to someone for good. The original owner stays on record. */
    public function permanent(Lead $lead, int $toUserId, string $reason, ?string $notes, ?int $by): LeadHandover
    {
        return DB::transaction(function () use ($lead, $toUserId, $reason, $notes, $by) {
            $lead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $holder = $this->currentHandlerId($lead);
            $this->assertCanTake($lead->company_id, $toUserId, $holder);
            $this->fixOriginalOwner($lead);

            $this->active($lead)?->update(['status' => 'superseded', 'ended_at' => now(), 'ended_by' => $by]);
            $moved = $this->moveOpenFollowUps($lead, $holder, $toUserId);
            $lead->forceFill(['assigned_to' => $toUserId, 'assigned_by' => $by, 'assigned_at' => now()])->save();

            $h = LeadHandover::create([
                'company_id' => $lead->company_id, 'lead_id' => $lead->id, 'original_owner_id' => $lead->original_owner_id, 'from_user_id' => $holder ?: null, 'to_user_id' => $toUserId,
                'type' => 'permanent', 'status' => 'permanent', 'return_to_user_id' => $toUserId, 'reason' => $reason, 'notes' => $notes, 'starts_at' => now(), 'moved_lead' => true, 'task_ids' => $moved, 'created_by' => $by,
            ]);
            $this->event($lead, 'handover_permanent', ['handover' => $h->id, 'from' => $holder, 'to' => $toUserId, 'reason' => $reason, 'tasks' => count($moved)], $by);
            $this->notify([$toUserId], $lead, 'Lead transferred', 'was transferred to you.', $toUserId);
            return $h;
        });
    }

    /** End a cover and return the pending work. Safe to call twice. */
    public function recall(LeadHandover $h, ?int $by = null, bool $auto = false): LeadHandover
    {
        return DB::transaction(function () use ($h, $by, $auto) {
            // same lock order as temporary() / permanent(): the lead first, then its handover — so the hourly job and a manager can't deadlock
            $lead = Lead::whereKey($h->lead_id)->lockForUpdate()->first();   // a deleted lead is not here
            $h = LeadHandover::whereKey($h->id)->lockForUpdate()->firstOrFail();
            if ($h->status !== 'active') { return $h; }
            $finish = fn (string $status) => tap($h)->update(['status' => $status, 'ended_at' => now(), 'ended_by' => $by]);

            if (!$lead) { return $finish('completed'); }
            $closed = array_merge(LeadStageService::keysOfType($lead->company_id, 'won'), LeadStageService::keysOfType($lead->company_id, 'lost'));
            if (in_array($lead->stage, $closed, true)) {   // won or lost while covered: nothing to go back to
                $this->event($lead, 'handover_ended', ['handover' => $h->id, 'result' => 'lead closed'], $by);
                return $finish('completed');
            }

            $returnTo = $this->returnTo($h, $lead);
            $covers = $this->chainCovers($h);               // this cover and the ones it took over from
            $holderNow = (int) $lead->assigned_to;
            if ($holderNow !== $returnTo && !in_array($holderNow, $covers, true)) {   // someone else moved it meanwhile: not ours to undo
                $this->event($lead, 'handover_ended', ['handover' => $h->id, 'result' => 'lead was moved by someone else'], $by);
                return $finish('superseded');
            }
            if (!$returnTo || !DB::table('users')->where('id', $returnTo)->where('company_id', $lead->company_id)->where('is_active', true)->exists()) {
                throw new LeadHandoverException('The person it goes back to is not active, so the lead cannot be handed back. Transfer it to someone instead.');
            }

            $moved = $this->returnOpenFollowUps($lead, (int) $h->to_user_id, $returnTo);
            if (in_array($holderNow, $covers, true)) { $lead->forceFill(['assigned_to' => $returnTo, 'assigned_by' => $by, 'assigned_at' => now()])->save(); }   // the lead is with a cover (this one or an earlier one)
            $finish('recalled');
            $this->event($lead, 'handover_recalled', ['handover' => $h->id, 'from' => (int) $h->to_user_id, 'to' => $returnTo, 'tasks' => $moved, 'auto' => $auto], $by);
            $this->notify([$returnTo, (int) $h->to_user_id], $lead, 'Lead handed back', 'is back with its owner.', $returnTo);
            return $h;
        });
    }

    /** Undo a permanent transfer: the lead (and its open follow-ups) go back to who sent it, if it is still with the receiver and still open. */
    public function rollback(LeadHandover $h, ?int $by = null, ?string $why = null): LeadHandover
    {
        return DB::transaction(function () use ($h, $by, $why) {
            $lead = Lead::whereKey($h->lead_id)->lockForUpdate()->first();
            $h = LeadHandover::whereKey($h->id)->lockForUpdate()->firstOrFail();
            if ($h->type !== 'permanent' || $h->status !== 'permanent') { throw new LeadHandoverException('Only a transfer that is still in force can be rolled back.'); }
            if (!$lead) { throw new LeadHandoverException('This lead no longer exists.'); }
            $back = (int) $h->from_user_id;
            if (!$back || !DB::table('users')->where('id', $back)->where('company_id', $lead->company_id)->where('is_active', true)->exists()) { throw new LeadHandoverException('The person who sent it is not active, so it cannot go back. Transfer it to someone instead.'); }
            if ((int) $lead->assigned_to !== (int) $h->to_user_id) { throw new LeadHandoverException('The lead has been moved again since this transfer, so this one cannot be rolled back.'); }
            $closed = array_merge(LeadStageService::keysOfType($lead->company_id, 'won'), LeadStageService::keysOfType($lead->company_id, 'lost'));
            if (in_array($lead->stage, $closed, true)) { throw new LeadHandoverException('The lead is already closed, so it stays where it is.'); }

            $moved = $this->returnOpenFollowUps($lead, (int) $h->to_user_id, $back);
            $lead->forceFill(['assigned_to' => $back, 'assigned_by' => $by, 'assigned_at' => now()])->save();
            $h->update(['status' => 'rolled_back', 'ended_at' => now(), 'ended_by' => $by, 'notes' => trim(($h->notes ? $h->notes . "\n" : '') . ($why ? "Rolled back: {$why}" : ''))]);
            $this->event($lead, 'handover_rolled_back', ['handover' => $h->id, 'from' => (int) $h->to_user_id, 'to' => $back, 'tasks' => $moved, 'reason' => $why], $by);
            $this->notify([$back, (int) $h->to_user_id], $lead, 'Transfer rolled back', 'went back to the previous owner.', $back);
            return $h;
        });
    }

    /** The cover ended and the company keeps the work with the cover: follow-ups stay, the original owner is untouched. */
    public function keep(LeadHandover $h, ?int $by): LeadHandover
    {
        return DB::transaction(function () use ($h, $by) {
            $h = LeadHandover::whereKey($h->id)->lockForUpdate()->firstOrFail();
            if (!in_array($h->status, ['active', 'to_decide'], true)) { return $h; }
            $h->update(['status' => 'kept', 'ended_at' => now(), 'ended_by' => $by]);
            if ($lead = Lead::find($h->lead_id)) { $this->event($lead, 'handover_kept', ['handover' => $h->id, 'with' => (int) $h->to_user_id, 'owner' => (int) $lead->original_owner_id], $by); }
            return $h;
        });
    }

    /** The cover ended and an admin has to say whether the work goes back. */
    private function awaitDecision(LeadHandover $h): void
    {
        if ($h->status !== 'active') { return; }
        $h->update(['status' => 'to_decide']);
        if ($lead = Lead::find($h->lead_id)) { $this->event($lead, 'handover_to_decide', ['handover' => $h->id], null); }
    }

    /** An admin's answer for a cover waiting on one: 'restore' hands the work back, 'keep' leaves it with the cover. */
    public function returnDecision(LeadHandover $h, string $choice, ?int $by): LeadHandover
    {
        if ($h->status !== 'to_decide') { throw new LeadHandoverException('This cover is not waiting for a decision.'); }
        if (!in_array($choice, ['restore', 'keep'], true)) { throw new LeadHandoverException('Choose restore or keep.'); }
        if ($choice === 'keep') { return $this->keep($h, $by); }
        $h->update(['status' => 'active']);
        return $this->recall($h->fresh(), $by);
    }

    /**
     * Someone is on leave: cover all their open leads temporarily with the staff who are present — spread evenly, or to whoever has the fewest open leads.
     * Ownership never moves. $candidateIds null = every present staff member who can open leads.
     * @return array{covered:int, skipped:array<int,array{lead_id:int,why:string}>}
     */
    public function coverLeave(int $companyId, int $fromUserId, Carbon $until, string $mode, ?int $by, ?array $candidateIds = null): array
    {
        $ids = $candidateIds ?? app(\App\Services\LeadAssignment\LeadHandoverService::class)->candidates($companyId, $fromUserId)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $ids = array_values(array_diff($ids, [$fromUserId]));
        $closed = array_merge(LeadStageService::keysOfType($companyId, 'won'), LeadStageService::keysOfType($companyId, 'lost'));
        $load = [];
        foreach ($ids as $id) { $load[$id] = Lead::where('company_id', $companyId)->where('assigned_to', $id)->whereNotIn('stage', $closed)->count(); }
        $covered = 0; $skipped = []; $turn = 0;
        if (!$ids) { return ['covered' => 0, 'skipped' => []]; }
        foreach (Lead::where('company_id', $companyId)->where('assigned_to', $fromUserId)->whereNotIn('stage', $closed)->orderBy('id')->get() as $lead) {
            if ($mode === 'least_loaded') { asort($load); $to = (int) array_key_first($load); }
            else { $to = $ids[$turn++ % count($ids)]; }
            try { $this->temporary($lead, $to, $until, 'staff_on_leave', null, $by); $load[$to]++; $covered++; }
            catch (LeadHandoverException $e) { $skipped[] = ['lead_id' => $lead->id, 'why' => $e->getMessage()]; }
        }
        return ['covered' => $covered, 'skipped' => $skipped];
    }

    /** On leave today: when the company spreads covers by rule, do it (temporary, until the leave ends). False = the company hands over the old way. */
    public function coverIfConfigured(int $companyId, int $userId, ?int $by): bool
    {
        $mode = LeadRules::get($companyId)['leave_distribution'];
        if ($mode === 'manual') { return false; }
        $end = DB::table('hr_leave_requests')->where('company_id', $companyId)->where('user_id', $userId)->where('status', 'approved')->where('half_day', false)
            ->whereDate('start_date', '<=', today())->whereDate('end_date', '>=', today())->max('end_date');
        $this->coverLeave($companyId, $userId, $end ? Carbon::parse($end) : now()->addDay(), $mode, $by);
        return true;
    }

    /** An approved leave continues a cover (it starts the day after, or inside, the cover's last day and runs longer): the cover is extended to the leave's end. @return int covers extended */
    public function extendForLeave(int $companyId, int $userId, Carbon $start, Carbon $end, ?int $by = null): int
    {
        if (!LeadRules::get($companyId)['leave_extend_allowed']) { return 0; }
        $n = 0;
        $covers = LeadHandover::where('company_id', $companyId)->where('original_owner_id', $userId)->where('type', 'temporary')->where('status', 'active')
            ->where('ends_at', '>=', $start->copy()->startOfDay()->subDay())->where('ends_at', '<', $end->copy()->endOfDay())->get();
        foreach ($covers as $h) {
            try { $this->extend($h, $end, $by); $n++; } catch (LeadHandoverException $e) { /* already long enough */ }
        }
        return $n;
    }

    /** A person who is covering someone else is on leave today: their covered leads move on to someone present (the original owner stays). @param int[]|null $candidateIds @return int covers handed on */
    public function handOnUnavailableCovers(int $companyId, ?array $candidateIds = null, ?int $by = null): int
    {
        if (!Schema::hasTable('hr_leave_requests')) { return 0; }
        $away = DB::table('hr_leave_requests')->where('company_id', $companyId)->where('status', 'approved')->where('half_day', false)->whereDate('start_date', '<=', today())->whereDate('end_date', '>=', today())->pluck('user_id')->map(fn ($i) => (int) $i)->all();
        if (!$away) { return 0; }
        $legacy = app(\App\Services\LeadAssignment\LeadHandoverService::class);
        $pool = $candidateIds ?? $legacy->candidates($companyId, 0)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $pool = array_values(array_diff($pool, $away));
        if (!$pool) { return 0; }
        $mode = LeadRules::get($companyId)['leave_distribution'];
        $closed = array_merge(LeadStageService::keysOfType($companyId, 'won'), LeadStageService::keysOfType($companyId, 'lost'));
        $load = [];
        foreach ($pool as $id) { $load[$id] = Lead::where('company_id', $companyId)->where('assigned_to', $id)->whereNotIn('stage', $closed)->count(); }
        $n = 0; $turn = 0;
        foreach (LeadHandover::where('company_id', $companyId)->where('type', 'temporary')->where('status', 'active')->whereIn('to_user_id', $away)->orderBy('id')->get() as $h) {
            $lead = Lead::find($h->lead_id);
            if (!$lead || !$h->ends_at || $h->ends_at->lte(now())) { continue; }
            if ($mode === 'even') { $to = $pool[$turn++ % count($pool)]; } else { asort($load); $to = (int) array_key_first($load); }
            try { $this->temporary($lead, $to, $h->ends_at, 'staff_on_leave', 'The person covering was on leave too.', $by); $load[$to] = ($load[$to] ?? 0) + 1; $n++; }
            catch (LeadHandoverException $e) { Log::info('[handover] could not hand on cover ' . $h->id . ': ' . $e->getMessage()); }
        }
        return $n;
    }

    /** A new lead was picked for someone who is on leave: with the "cover" policy it goes to whoever covers them. Returns the person who should get it. */
    public function redirectNewLead(int $companyId, int $staffId): int
    {
        if (LeadRules::get($companyId)['leave_new_leads'] !== 'cover' || !Schema::hasTable('hr_leave_requests')) { return $staffId; }
        $away = DB::table('hr_leave_requests')->where('company_id', $companyId)->where('user_id', $staffId)->where('status', 'approved')->where('half_day', false)
            ->whereDate('start_date', '<=', today())->whereDate('end_date', '>=', today())->exists();
        if (!$away) { return $staffId; }
        $cover = LeadHandover::where('company_id', $companyId)->where('type', 'temporary')->where('status', 'active')->where('original_owner_id', $staffId)->orderByDesc('id')->value('to_user_id');
        return $cover ? (int) $cover : $staffId;
    }

    /** The company owner(s) — told about cover events unless the company switched that off. @return int[] */
    private function adminIds(int $companyId): array
    {
        if (!LeadRules::get($companyId)['handover_notify_admin'] || !Schema::hasTable('roles') || !Schema::hasColumn('users', 'role_id')) { return []; }
        return DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')->where('users.company_id', $companyId)->where('users.is_active', true)->where('roles.name', 'owner')->pluck('users.id')->map(fn ($i) => (int) $i)->all();
    }

    /** The lead was given to someone through another route (assign, bulk reassign, switch request …) while a cover was running: the cover is over. */
    public function leadMovedElsewhere(Lead $lead): void
    {
        try {
            $h = $this->active($lead);
            if (!$h) { return; }
            $new = (int) $lead->assigned_to;
            if ($new === $this->returnTo($h, $lead) || in_array($new, $this->chainCovers($h), true)) { return; }   // our own move, or the lead coming home
            $h->update(['status' => 'superseded', 'ended_at' => now(), 'ended_by' => auth()->id()]);
            $this->event($lead, 'handover_ended', ['handover' => $h->id, 'result' => 'lead was moved by someone else'], auth()->id());
        } catch (\Throwable $e) {
            Log::warning('[handover] could not end the cover of lead ' . $lead->id . ': ' . $e->getMessage());
        }
    }

    /** Move the end of an active cover later (e.g. the leave was extended). */
    public function extend(LeadHandover $h, Carbon $newEnd, ?int $by = null): LeadHandover
    {
        if ($h->status !== 'active' || $h->type !== 'temporary') { throw new LeadHandoverException('Only a cover that is still running can be extended.'); }
        $end = $newEnd->copy()->endOfDay();
        if ($h->ends_at && $end->lte($h->ends_at)) { throw new LeadHandoverException('The new end date must be after the current one (' . $h->ends_at->format('d M') . ').'); }
        $h->update(['ends_at' => $end]);
        if ($lead = Lead::find($h->lead_id)) { $this->event($lead, 'handover_extended', ['handover' => $h->id, 'until' => $end->toDateString()], $by); }
        return $h;
    }

    /** Recall every cover whose end has passed, for companies set to automatic recall. $force ignores that setting. @return int how many were recalled */
    public function recallDue(bool $force = false): int
    {
        $n = 0;
        $due = LeadHandover::where('type', 'temporary')->where('status', 'active')->where('ends_at', '<=', now())->orderBy('id')->get();
        $rules = [];   // a company's rules, read once
        foreach ($due as $h) {
            $rules[$h->company_id] ??= LeadRules::get((int) $h->company_id);
            $r = $rules[$h->company_id];
            if (!$force && $r['handover_recall'] === 'manual') { continue; }
            if (!$force && $r['recall_time'] !== '' && now()->lt(today()->setTimeFromTimeString($r['recall_time']))) { continue; }   // not yet the time of day set for recalls
            try {
                if (!$force && $r['handover_recall'] === 'approval') { $this->awaitDecision($h); }
                elseif ($r['leave_return'] === 'keep') { $this->keep($h, null); }
                elseif ($r['leave_return'] === 'ask') { $this->awaitDecision($h); }
                else { $this->recall($h, null, true); }
                $n++;
            } catch (\Throwable $e) { Log::warning("[handover] cover {$h->id} not recalled: " . $e->getMessage()); }   // one bad cover must not stop the rest
        }
        return $n;
    }

    /** What the Lead Details page shows. */
    public function history(Lead $lead): array
    {
        $rows = LeadHandover::where('lead_id', $lead->id)->orderBy('id')->get();
        $active = $rows->first(fn ($h) => $h->status === 'active');
        $ids = $rows->flatMap(fn ($h) => [$h->original_owner_id, $h->from_user_id, $h->to_user_id, $h->created_by])->merge([$lead->original_owner_id, $lead->assigned_to])->filter()->unique();
        $names = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');
        $who = fn ($id) => $id ? ['id' => (int) $id, 'name' => $names[$id] ?? 'Unknown'] : null;

        $item = fn (LeadHandover $h) => [
            'id' => $h->id, 'type' => $h->type, 'status' => $h->status, 'reason' => $h->reason, 'notes' => $h->notes, 'moved_lead' => $h->moved_lead,
            'from' => $who($h->from_user_id), 'to' => $who($h->to_user_id), 'by' => $who($h->created_by), 'tasks' => count((array) $h->task_ids),
            'starts_at' => $h->starts_at?->toIso8601String(), 'ends_at' => $h->ends_at?->toIso8601String(), 'ended_at' => $h->ended_at?->toIso8601String(),
        ];
        return [
            'original_owner'  => $who($lead->original_owner_id ?: $lead->assigned_to),
            'current_handler' => $who($active?->to_user_id ?? $lead->assigned_to),
            'active'          => $active ? $item($active) : null,
            'history'         => $rows->map($item)->all(),
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function active(Lead $lead): ?LeadHandover
    {
        return LeadHandover::where('lead_id', $lead->id)->where('type', 'temporary')->where('status', 'active')->first();
    }

    /** Who is working the lead right now: the cover if there is one, else its owner. */
    private function currentHandlerId(Lead $lead): int
    {
        return (int) ($this->active($lead)?->to_user_id ?: $lead->assigned_to);
    }

    /** Who this cover hands the work back to. */
    private function returnTo(LeadHandover $h, Lead $lead): int
    {
        return (int) ($h->return_to_user_id ?: $h->original_owner_id ?: $lead->original_owner_id);
    }

    /** @return int[] the people covering in this chain of covers (this one and those it took over from) */
    private function chainCovers(LeadHandover $h): array
    {
        $ids = []; $seen = 0;
        for ($cur = $h; $cur && $seen < 20; $seen++, $cur = $cur->parent_id ? LeadHandover::find($cur->parent_id) : null) { $ids[] = (int) $cur->to_user_id; }
        return array_values(array_unique($ids));
    }

    /** Who is working the lead right now — public for the callers that must decide who "has" it. */
    public function holderId(Lead $lead): int
    {
        return $this->currentHandlerId($lead);
    }

    private function fixOriginalOwner(Lead $lead): void
    {
        if (!$lead->original_owner_id && $lead->assigned_to) { $lead->forceFill(['original_owner_id' => $lead->assigned_to])->save(); }
    }

    private function assertOpen(Lead $lead): void
    {
        $closed = array_merge(LeadStageService::keysOfType($lead->company_id, 'won'), LeadStageService::keysOfType($lead->company_id, 'lost'));
        if (in_array($lead->stage, $closed, true)) { throw new LeadHandoverException('This lead is already closed, so it needs no cover.'); }
    }

    private function assertCanTake(int $companyId, int $toUserId, int $holder): void
    {
        if (!DB::table('users')->where('id', $toUserId)->where('company_id', $companyId)->where('is_active', true)->exists()) { throw new LeadHandoverException('Pick an active staff member from your company.'); }
        if ($toUserId === $holder) { throw new LeadHandoverException('That person already has this lead.'); }
    }

    /** @return int[] ids of the follow-ups handed over */
    private function moveOpenFollowUps(Lead $lead, int $from, int $to): array
    {
        $tasks = CrmTask::where('company_id', $lead->company_id)->where('lead_id', $lead->id)->where('status', 'open')   // follow-ups AND the lead's other open tasks / to-dos
            ->where(fn ($q) => $q->where('assigned_to', $from)->orWhereNull('assigned_to'))->get();
        foreach ($tasks as $t) {
            $t->update(['assigned_to' => $to]);
            if ($t->synced_task_id) { CrmTask::whereKey($t->synced_task_id)->update(['assigned_to' => $to]); }
        }
        return $tasks->pluck('id')->all();
    }

    private function returnOpenFollowUps(Lead $lead, int $from, int $to): int
    {
        $tasks = CrmTask::where('company_id', $lead->company_id)->where('lead_id', $lead->id)->where('status', 'open')->where('assigned_to', $from)->get();
        foreach ($tasks as $t) {
            $t->update(['assigned_to' => $to]);
            if ($t->synced_task_id) { CrmTask::whereKey($t->synced_task_id)->update(['assigned_to' => $to]); }
        }
        return $tasks->count();
    }

    private function event(Lead $lead, string $event, array $payload, ?int $by): void
    {
        // the timeline reads "from X to Y — why": carry the names, not just ids
        $ids = array_values(array_filter([$payload['from'] ?? null, $payload['to'] ?? null, $by], 'is_numeric'));
        $names = $ids ? DB::table('users')->whereIn('id', $ids)->pluck('name', 'id') : collect();
        if (isset($payload['from']) && is_numeric($payload['from'])) { $payload['from_name'] = $names[$payload['from']] ?? null; }
        if (isset($payload['to']) && is_numeric($payload['to'])) { $payload['to_name'] = $names[$payload['to']] ?? null; }
        if ($by) { $payload['by_name'] = $names[$by] ?? null; }
        LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => $event, 'payload' => $payload]);
        $head = ['handover_permanent' => 'Transferred', 'handover_temporary' => 'Temporary cover', 'handover_recalled' => 'Cover ended, handed back', 'handover_rolled_back' => 'Transfer rolled back'][$event] ?? null;
        if ($head) {   // …and the lead's activity log
            \App\Models\LeadActivity::logMove((int) $lead->company_id, (int) $lead->id, $head, isset($payload['from']) ? (int) $payload['from'] : null, isset($payload['to']) ? (int) $payload['to'] : null,
                $payload['reason'] ?? null, $by, isset($payload['until']) ? 'until ' . $payload['until'] : (! empty($payload['auto']) ? 'automatically' : null));
        }
    }

    /** @param int[] $ids */
    private function notify(array $ids, Lead $lead, string $title, string $what, int $primary): void
    {
        $name = rescue(fn () => DB::table('contacts')->where('id', $lead->contact_id)->value('name'), null, false) ?: 'Lead #' . $lead->id;
        $who = array_values(array_unique(array_filter(array_merge($ids, $this->adminIds((int) $lead->company_id)))));
        DB::afterCommit(fn () => UserNotifier::record($who, $lead->company_id, 'lead_handover', $title, "{$name} {$what}", ['lead_id' => $lead->id, 'action' => 'lead']));
    }
}
