<?php

namespace App\Modules\Lead\Services;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Modules\Lead\Exceptions\LeadHandoverException;
use App\Modules\Lead\Models\LeadRole;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The people on a lead, by role. A role can have several holders. Nothing here changes `leads.original_owner_id`
 * except an explicit reassign of the `owner` role (reason required).
 */
class LeadRoleService
{
    public function add(Lead $lead, string $role, int $userId, ?int $by, ?string $reason, bool $primary = false): LeadRole
    {
        $this->assertRole($role);
        if (!DB::table('users')->where('id', $userId)->where('company_id', $lead->company_id)->where('is_active', true)->exists()) {
            throw new LeadHandoverException('Pick an active staff member from your company.');
        }
        $existing = LeadRole::active()->where('lead_id', $lead->id)->where('role', $role)->where('user_id', $userId)->first();
        if ($existing) { return $existing; }
        $row = LeadRole::create(['company_id' => $lead->company_id, 'lead_id' => $lead->id, 'user_id' => $userId, 'role' => $role, 'is_primary' => $primary || !$this->holders($lead, $role)->count(), 'added_by' => $by, 'reason' => $reason]);
        $this->event($lead, 'role_added', ['role' => $role, 'user_id' => $userId, 'reason' => $reason], $by);
        return $row;
    }

    /**
     * Fills the roles at assign time, whichever path assigns (auto-assign, manual, switch, transfer, cover, import …), so the lead's "Staff & roles" is never empty:
     *   · Original owner — the person the lead was FIRST given to (once; never replaced by a move)
     *   · Follow-up staff — whoever holds the lead now; when it moves, the previous holder's follow-up role ends and the new holder takes it
     * Admission closer and payment receiver are filled by what happens later (the admission is completed, a payment is recorded). Quiet: no timeline entry per role.
     */
    public function syncAssignee(Lead $lead, ?int $old, ?int $new): void
    {
        if (! $new) { return; }
        $active = fn (string $role) => LeadRole::active()->where('lead_id', $lead->id)->where('role', $role);
        $make = fn (string $role, int $uid, string $why) => LeadRole::create(['company_id' => $lead->company_id, 'lead_id' => $lead->id, 'user_id' => $uid, 'role' => $role, 'is_primary' => ! $active($role)->exists(), 'added_by' => auth()->id(), 'reason' => $why]);
        $isActive = fn (int $uid) => DB::table('users')->where('id', $uid)->where('company_id', $lead->company_id)->where('is_active', true)->exists();

        if (! $active('owner')->exists()) {
            $owner = (int) ($lead->original_owner_id ?: ($old ?: $new));
            if ($owner && $isActive($owner)) { $make('owner', $owner, 'Assigned'); }
        }
        if ($old && $old !== $new) {
            $active('follow_up')->where('user_id', $old)->get()->each(function (LeadRole $r) {
                $r->update(['ended_at' => now(), 'ended_by' => auth()->id(), 'reason' => 'Lead moved to someone else']);
                if ($r->is_primary && ($next = LeadRole::active()->where('lead_id', $r->lead_id)->where('role', 'follow_up')->orderBy('id')->first())) { $next->update(['is_primary' => true]); }
            });
        }
        if ($isActive($new) && ! $active('follow_up')->where('user_id', $new)->exists()) { $make('follow_up', $new, 'Assigned'); }
    }

    public function remove(LeadRole $r, int $by, string $reason): void
    {
        $this->needReason($reason);
        if ($r->ended_at) { return; }
        if ($r->role === 'owner' && $this->count($r->lead_id, 'owner') <= 1) { throw new LeadHandoverException('A lead must keep an original owner. Reassign the owner instead.'); }
        DB::transaction(function () use ($r, $by, $reason) {
            $r->update(['ended_at' => now(), 'ended_by' => $by, 'reason' => $reason]);
            if ($r->is_primary && ($next = LeadRole::active()->where('lead_id', $r->lead_id)->where('role', $r->role)->orderBy('id')->first())) { $next->update(['is_primary' => true]); }
            $this->event(Lead::findOrFail($r->lead_id), 'role_removed', ['role' => $r->role, 'user_id' => $r->user_id, 'reason' => $reason], $by);
        });
    }

    /** Make this person the primary holder of the role on the lead (the ★): the others keep the role. The original owner on the lead itself is untouched. */
    public function makePrimary(LeadRole $r, int $by): LeadRole
    {
        if ($r->ended_at) { throw new LeadHandoverException('That person no longer holds this role.'); }
        return DB::transaction(function () use ($r, $by) {
            LeadRole::active()->where('lead_id', $r->lead_id)->where('role', $r->role)->update(['is_primary' => false]);
            $r->update(['is_primary' => true]);
            $this->event(Lead::findOrFail($r->lead_id), 'role_primary', ['role' => $r->role, 'user_id' => $r->user_id], $by);
            return $r->fresh();
        });
    }

    public function reassign(LeadRole $r, int $toUserId, int $by, string $reason): LeadRole
    {
        $this->needReason($reason);
        $lead = Lead::findOrFail($r->lead_id);
        return DB::transaction(function () use ($r, $lead, $toUserId, $by, $reason) {
            $primary = $r->is_primary;
            $r->update(['ended_at' => now(), 'ended_by' => $by, 'reason' => $reason, 'is_primary' => false]);
            $new = $this->add($lead, $r->role, $toUserId, $by, $reason, $primary);
            // the "owner" ROLE can move to someone else, but leads.original_owner_id — who had the lead first — is never rewritten
            $this->event($lead, 'role_reassigned', ['role' => $r->role, 'from' => $r->user_id, 'to' => $toUserId, 'reason' => $reason], $by);
            return $new;
        });
    }

    /** The lead was just enrolled: whoever did it is the closer — only the first time, and never overwriting a closer already set. Safe before the table exists. */
    public function captureCloser(Lead $lead): void
    {
        $by = (int) (auth()->id() ?: $lead->assigned_to);
        if (!$by || !\Illuminate\Support\Facades\Schema::hasTable('lead_roles')) { return; }
        if (LeadRole::where('lead_id', $lead->id)->where('role', 'closer')->exists()) { return; }
        try { $this->add($lead, 'closer', $by, $by, 'Enrolled'); } catch (LeadHandoverException $e) { /* inactive user: leave the closer to a manager */ }
    }

    /** Whoever recorded a payment is a payment receiver — separate from the closer. */
    public function addReceiver(Lead $lead, int $userId): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('lead_roles')) { return; }
        try { $this->add($lead, 'receiver', $userId, $userId, 'Payment recorded'); } catch (LeadHandoverException $e) { /* ignore */ }
    }

    /** @return Collection<int, LeadRole> */
    public function holders(Lead $lead, string $role): Collection
    {
        return LeadRole::active()->where('lead_id', $lead->id)->where('role', $role)->orderByDesc('is_primary')->orderBy('id')->get();
    }

    private function count(int $leadId, string $role): int { return LeadRole::active()->where('lead_id', $leadId)->where('role', $role)->count(); }

    private function assertRole(string $role): void
    {
        if (!in_array($role, LeadRole::ROLES, true)) { throw new LeadHandoverException('Unknown role.'); }
    }

    private function needReason(string $reason): void
    {
        if (trim($reason) === '') { throw new LeadHandoverException('Please give a reason.'); }
    }

    private function event(Lead $lead, string $event, array $payload, ?int $by): void
    {
        LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => $event, 'payload' => $payload]);
    }
}
