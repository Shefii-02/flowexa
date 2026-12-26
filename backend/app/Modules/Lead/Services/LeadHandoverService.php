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
            $this->assertCanTake($lead->company_id, $toUserId, $holder);
            $this->fixOriginalOwner($lead);

            $prev = $this->active($lead);
            $prev?->update(['status' => 'handed_on', 'ended_at' => now(), 'ended_by' => $by]);

            $moved = $this->moveOpenFollowUps($lead, $holder, $toUserId);
            if ($moveLead) { $lead->forceFill(['assigned_to' => $toUserId, 'assigned_by' => $by, 'assigned_at' => now()])->save(); }

            $h = LeadHandover::create([
                'company_id' => $lead->company_id, 'lead_id' => $lead->id, 'original_owner_id' => $lead->original_owner_id, 'from_user_id' => $holder ?: null, 'to_user_id' => $toUserId,
                'type' => 'temporary', 'status' => 'active', 'reason' => $reason, 'notes' => $notes, 'starts_at' => now(), 'ends_at' => $endsAt->copy()->endOfDay(),
                'moved_lead' => $moveLead, 'task_ids' => $moved, 'parent_id' => $prev?->id, 'created_by' => $by,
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
                'type' => 'permanent', 'status' => 'permanent', 'reason' => $reason, 'notes' => $notes, 'starts_at' => now(), 'moved_lead' => true, 'task_ids' => $moved, 'created_by' => $by,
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
            $h = LeadHandover::whereKey($h->id)->lockForUpdate()->firstOrFail();
            if ($h->status !== 'active') { return $h; }
            $lead = Lead::withTrashed()->whereKey($h->lead_id)->lockForUpdate()->first();
            $finish = fn (string $status) => tap($h)->update(['status' => $status, 'ended_at' => now(), 'ended_by' => $by]);

            if (!$lead) { return $finish('completed'); }
            $closed = array_merge(LeadStageService::keysOfType($lead->company_id, 'won'), LeadStageService::keysOfType($lead->company_id, 'lost'));
            if (in_array($lead->stage, $closed, true)) {   // won or lost while covered: nothing to go back to
                $this->event($lead, 'handover_ended', ['handover' => $h->id, 'result' => 'lead closed'], $by);
                return $finish('completed');
            }
            if ($h->moved_lead && (int) $lead->assigned_to !== (int) $h->to_user_id) {   // someone moved it meanwhile: not ours to undo
                $this->event($lead, 'handover_ended', ['handover' => $h->id, 'result' => 'lead was moved by someone else'], $by);
                return $finish('superseded');
            }

            $owner = (int) ($h->original_owner_id ?: $lead->original_owner_id);
            if (!$owner || !DB::table('users')->where('id', $owner)->where('company_id', $lead->company_id)->where('is_active', true)->exists()) {
                throw new LeadHandoverException('The original owner is not active, so the lead cannot be handed back. Transfer it to someone instead.');
            }

            $moved = $this->returnOpenFollowUps($lead, (int) $h->to_user_id, $owner);
            if ($h->moved_lead) { $lead->forceFill(['assigned_to' => $owner, 'assigned_by' => $by, 'assigned_at' => now()])->save(); }
            $finish('recalled');
            $this->event($lead, 'handover_recalled', ['handover' => $h->id, 'from' => (int) $h->to_user_id, 'to' => $owner, 'tasks' => $moved, 'auto' => $auto], $by);
            $this->notify([$owner, (int) $h->to_user_id], $lead, 'Lead handed back', 'is back with its owner.', $owner);
            return $h;
        });
    }

    /** Move the end of an active cover later (e.g. the leave was extended). */
    public function extend(LeadHandover $h, Carbon $newEnd, ?int $by = null): LeadHandover
    {
        if ($h->status !== 'active' || $h->type !== 'temporary') { throw new LeadHandoverException('Only a cover that is still running can be extended.'); }
        $end = $newEnd->copy()->endOfDay();
        if ($h->ends_at && $end->lte($h->ends_at)) { throw new LeadHandoverException('The new end date must be after the current one (' . $h->ends_at->format('d M') . ').'); }
        $h->update(['ends_at' => $end]);
        if ($lead = Lead::withTrashed()->find($h->lead_id)) { $this->event($lead, 'handover_extended', ['handover' => $h->id, 'until' => $end->toDateString()], $by); }
        return $h;
    }

    /** Recall every cover whose end has passed, for companies set to automatic recall. $force ignores that setting. @return int how many were recalled */
    public function recallDue(bool $force = false): int
    {
        $n = 0;
        $due = LeadHandover::where('type', 'temporary')->where('status', 'active')->where('ends_at', '<=', now())->orderBy('id')->get();
        foreach ($due as $h) {
            if (!$force && LeadRules::get((int) $h->company_id)['handover_recall'] !== 'auto') { continue; }
            try { $this->recall($h, null, true); $n++; }
            catch (LeadHandoverException $e) { Log::warning("[handover] cover {$h->id} not recalled: " . $e->getMessage()); }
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
        $tasks = CrmTask::where('company_id', $lead->company_id)->where('lead_id', $lead->id)->where('type', 'followup')->where('status', 'open')
            ->where(fn ($q) => $q->where('assigned_to', $from)->orWhereNull('assigned_to'))->get();
        foreach ($tasks as $t) {
            $t->update(['assigned_to' => $to]);
            if ($t->synced_task_id) { CrmTask::whereKey($t->synced_task_id)->update(['assigned_to' => $to]); }
        }
        return $tasks->pluck('id')->all();
    }

    private function returnOpenFollowUps(Lead $lead, int $from, int $to): int
    {
        $tasks = CrmTask::where('company_id', $lead->company_id)->where('lead_id', $lead->id)->where('type', 'followup')->where('status', 'open')->where('assigned_to', $from)->get();
        foreach ($tasks as $t) {
            $t->update(['assigned_to' => $to]);
            if ($t->synced_task_id) { CrmTask::whereKey($t->synced_task_id)->update(['assigned_to' => $to]); }
        }
        return $tasks->count();
    }

    private function event(Lead $lead, string $event, array $payload, ?int $by): void
    {
        LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => $event, 'payload' => $payload]);
    }

    /** @param int[] $ids */
    private function notify(array $ids, Lead $lead, string $title, string $what, int $primary): void
    {
        $name = rescue(fn () => DB::table('contacts')->where('id', $lead->contact_id)->value('name'), null, false) ?: 'Lead #' . $lead->id;
        UserNotifier::record(array_values(array_unique(array_filter($ids))), $lead->company_id, 'lead_handover', $title, "{$name} {$what}", ['lead_id' => $lead->id, 'action' => 'lead']);
    }
}
