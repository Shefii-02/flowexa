<?php

namespace App\Modules\Lead\Services;

use App\Models\Lead;
use App\Models\LeadEvent;
use App\Modules\Lead\Models\AdmissionContribution;
use App\Modules\Lead\Models\AdmissionSnapshot;
use App\Modules\Lead\Models\LeadRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Who gets how much of an admission. Roles: owner, follow-up staff (many), closer, payment receiver. The saved allocation is a snapshot
 * that is never edited; an admin override writes a new version with a mandatory reason.
 */
class ContributionService
{
    /** The allocation on file, or a new snapshot from the roles and follow-ups as they stand now. */
    public function snapshot(Lead $lead, ?int $by = null): AdmissionSnapshot
    {
        if ($cur = $this->current($lead)) { return $cur; }
        $policy = app(PayoutPolicy::class)->current((int) $lead->company_id);
        $cfg = ContributionShares::normalize($policy ?? []);
        return $this->write($lead, 1, $this->allocate($lead, $cfg), $cfg, $policy, null, $by);
    }

    public function current(Lead $lead): ?AdmissionSnapshot
    {
        return AdmissionSnapshot::where('lead_id', $lead->id)->orderByDesc('version')->first();
    }

    /**
     * Replace the allocation. $rows = [['user_id' => int, 'role' => string, 'percent' => float], …] adding up to exactly 100.
     * @throws ValidationException when overriding is off, the reason is empty or the total is not 100
     */
    public function override(Lead $lead, array $rows, string $reason, ?int $by): AdmissionSnapshot
    {
        $policy = app(PayoutPolicy::class)->current((int) $lead->company_id);
        if ($policy && !($policy['override_allowed'] ?? true)) { throw ValidationException::withMessages(['override' => 'Overriding an admission\'s allocation is switched off in the settings.']); }
        if (trim($reason) === '') { throw ValidationException::withMessages(['reason' => 'Please give a reason for the override.']); }
        $rows = array_map(fn ($r) => ['user_id' => (int) $r['user_id'], 'role' => (string) $r['role'], 'percent' => round((float) $r['percent'], 3)], $rows);
        foreach ($rows as $r) {
            if (!in_array($r['role'], LeadRole::ROLES, true) || $r['percent'] < 0) { throw ValidationException::withMessages(['rows' => 'Each row needs a known role and a positive percentage.']); }
            if (!DB::table('users')->where('id', $r['user_id'])->where('company_id', $lead->company_id)->exists()) { throw ValidationException::withMessages(['rows' => 'Everyone must be staff of this company.']); }
        }
        $total = array_sum(array_column($rows, 'percent'));
        if (!$rows || abs($total - 100) > 0.0005) { throw ValidationException::withMessages(['rows' => 'The allocation must add up to exactly 100% (now ' . $total . '%).']); }
        $prev = $this->current($lead);
        $cfg = ContributionShares::normalize($prev ? ['shares' => $prev->shares, 'follow_up_rule' => $prev->follow_up_rule] : []);
        return $this->write($lead, ($prev?->version ?? 0) + 1, $rows, $cfg, $policy, $reason, $by);
    }

    /** The suggested allocation for an admission as it stands now (used to open a split-approval request). */
    public function proposed(Lead $lead): array
    {
        $policy = app(PayoutPolicy::class)->current((int) $lead->company_id);
        return $this->allocate($lead, ContributionShares::normalize($policy ?? []));
    }

    /**
     * An approved split: each person's own percentages for target credit, points and commission. $rows = [['user_id','role','target','points','commission'], …];
     * each of the three adds up to exactly 100. Saved as the next immutable version.
     * @throws ValidationException
     */
    public function approveSplit(Lead $lead, array $rows, ?string $note, int $splitId, ?int $by): AdmissionSnapshot
    {
        if (!$rows) { throw ValidationException::withMessages(['rows' => 'Add at least one contributor.']); }
        foreach (['target' => 'Target credit', 'points' => 'Incentive points', 'commission' => 'Commission'] as $k => $label) {
            $sum = round(array_sum(array_map(fn ($r) => (float) ($r[$k] ?? 0), $rows)), 3);
            if (abs($sum - 100) > 0.0005 || collect($rows)->contains(fn ($r) => (float) ($r[$k] ?? 0) < 0)) { throw ValidationException::withMessages([$k => "{$label} must add up to exactly 100% (now {$sum}%)."]); }
        }
        foreach ($rows as $r) {
            if (!in_array($r['role'] ?? '', LeadRole::ROLES, true)) { throw ValidationException::withMessages(['rows' => 'Each row needs a known role.']); }
            if (!DB::table('users')->where('id', (int) $r['user_id'])->where('company_id', $lead->company_id)->exists()) { throw ValidationException::withMessages(['rows' => 'Everyone must be staff of this company.']); }
        }
        $policy = app(PayoutPolicy::class)->current((int) $lead->company_id);
        $prev = $this->current($lead);
        $cfg = ContributionShares::normalize($prev ? ['shares' => $prev->shares, 'follow_up_rule' => $prev->follow_up_rule] : []);
        $out = array_map(fn ($r) => ['user_id' => (int) $r['user_id'], 'role' => (string) $r['role'], 'percent' => round((float) $r['commission'], 3), 'target' => round((float) $r['target'], 3), 'points' => round((float) $r['points'], 3), 'commission' => round((float) $r['commission'], 3), 'commission_amount' => isset($r['commission_amount']) && $r['commission_amount'] !== '' ? round((float) $r['commission_amount'], 2) : null], $rows);
        return $this->write($lead, ($prev?->version ?? 0) + 1, $out, $cfg, $policy, $note, $by, $splitId);
    }

    /** @return array<int, array{user_id:int, role:string, percent:float}> */
    private function allocate(Lead $lead, array $cfg): array
    {
        $roles = app(LeadRoleService::class);
        $holders = fn (string $r) => $roles->holders($lead, $r)->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $owners = $holders('owner') ?: array_values(array_filter([(int) $lead->original_owner_id ?: (int) $lead->assigned_to]));
        $policy = app(PayoutPolicy::class)->current((int) $lead->company_id);
        $on = fn (string $r) => (bool) ($policy['roles_enabled'][$r] ?? true);
        $closers = $on('closer') ? $holders('closer') : [];
        $receivers = !$on('receiver') ? [] : (($policy['ownership']['receiver_mode'] ?? 'separate') === 'same' ? $closers : $holders('receiver'));
        $followers = $on('follow_up') ? $this->followUpWeights($lead, $cfg['follow_up_rule']) : [];
        $s = $cfg['shares'];
        if (!$owners) { throw ValidationException::withMessages(['owner' => 'This lead has no owner to credit.']); }

        $rows = [];
        $put = function (string $role, array $users, float $share) use (&$rows) { foreach ($users as $u) { $rows[] = ['user_id' => $u, 'role' => $role, 'percent' => round($share / count($users), 3)]; } };
        $toOwner = 0.0;
        $closers ? $put('closer', $closers, $s['closer']) : $toOwner += $s['closer'];
        $receivers ? $put('receiver', $receivers, $s['receiver']) : $toOwner += $s['receiver'];
        if ($followers) {
            $sum = array_sum($followers);
            foreach ($followers as $u => $w) { $rows[] = ['user_id' => (int) $u, 'role' => 'follow_up', 'percent' => round($s['follow_up'] * ($sum > 0 ? $w / $sum : 1 / count($followers)), 3)]; }
        } else { $toOwner += $s['follow_up']; }
        $put('owner', $owners, $s['owner'] + $toOwner);

        $diff = round(100 - array_sum(array_column($rows, 'percent')), 3);   // rounding crumbs go to the closer, else the first owner
        $idx = collect($rows)->search(fn ($r) => $r['role'] === 'closer');
        $rows[$idx === false ? array_key_last(array_filter($rows, fn ($r) => $r['role'] === 'owner')) : $idx]['percent'] += $diff;
        return $rows;
    }

    /** @return array<int,float> user id => weight, for everyone who followed the lead up (role holders, past or present, and whoever finished a follow-up) */
    private function followUpWeights(Lead $lead, string $rule): array
    {
        $done = Schema::hasTable('crm_tasks')
            ? DB::table('crm_tasks')->where('lead_id', $lead->id)->where('type', 'followup')->where('status', 'done')->whereNotNull('assigned_to')->selectRaw('assigned_to u, COUNT(*) c')->groupBy('assigned_to')->pluck('c', 'u')->all() : [];
        $held = LeadRole::where('lead_id', $lead->id)->where('role', 'follow_up')->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $ids = array_values(array_unique(array_merge(array_map('intval', array_keys($done)), $held)));
        if (!$ids) { return []; }
        // someone who only ever held the lead as its owner is not "follow-up staff" for this pool
        $w = array_fill_keys($ids, 1.0);
        if ($rule === 'by_followups_done') { foreach ($ids as $u) { $w[$u] = (float) ($done[$u] ?? 0); } }
        elseif ($rule === 'by_days_held') { foreach ($ids as $u) { $w[$u] = $this->daysHeld($lead, $u); } }
        return $w;
    }

    private function daysHeld(Lead $lead, int $userId): float
    {
        if (!Schema::hasTable('lead_handovers')) { return 1.0; }
        $days = 0.0;
        foreach (DB::table('lead_handovers')->where('lead_id', $lead->id)->where('to_user_id', $userId)->get(['starts_at', 'ended_at']) as $h) {
            $days += max(1, \Illuminate\Support\Carbon::parse($h->starts_at)->diffInDays($h->ended_at ? \Illuminate\Support\Carbon::parse($h->ended_at) : now()));
        }
        return $days ?: 1.0;
    }

    private function write(Lead $lead, int $version, array $rows, array $cfg, ?array $policy, ?string $reason, ?int $by, ?int $splitId = null): AdmissionSnapshot
    {
        return DB::transaction(function () use ($lead, $version, $rows, $cfg, $policy, $reason, $by, $splitId) {
            $snap = AdmissionSnapshot::create(['company_id' => $lead->company_id, 'lead_id' => $lead->id, 'version' => $version, 'policy_id' => $policy['id'] ?? null, 'policy_version' => $policy['version'] ?? null,
                'shares' => $cfg['shares'], 'follow_up_rule' => $cfg['follow_up_rule'], 'override_reason' => $reason, 'split_id' => $splitId, 'created_by' => $by, 'created_at' => now()]);
            foreach ($rows as $r) { AdmissionContribution::create(['snapshot_id' => $snap->id, 'user_id' => $r['user_id'], 'role' => $r['role'], 'share_percent' => $r['percent'], 'target_percent' => $r['target'] ?? null, 'points_percent' => $r['points'] ?? null, 'commission_percent' => $r['commission'] ?? null, 'created_at' => now()] + (isset($r['commission_amount']) ? ['commission_amount' => $r['commission_amount']] : [])); }
            LeadEvent::create(['lead_id' => $lead->id, 'company_id' => $lead->company_id, 'user_id' => $by, 'event' => $splitId ? 'contribution_split_approved' : ($reason ? 'contribution_overridden' : 'contribution_saved'), 'payload' => ['snapshot' => $snap->id, 'version' => $version, 'reason' => $reason]]);
            return $snap;
        });
    }
}
