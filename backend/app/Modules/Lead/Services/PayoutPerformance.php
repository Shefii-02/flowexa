<?php

namespace App\Modules\Lead\Services;

use App\Models\Lead;
use App\Modules\Lead\Models\StaffLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Points, commission and activity per staff member over a month / quarter / year — for the leaderboard, a staff member's own dashboard and target achievement. */
class PayoutPerformance
{
    /** @return array{0:Carbon,1:Carbon} */
    public function range(string $period, ?string $on = null): array
    {
        $d = $on ? Carbon::parse($on) : today();
        return match ($period) {
            'yearly'    => [$d->copy()->startOfYear(), $d->copy()->endOfYear()],
            'quarterly' => [$d->copy()->startOfQuarter(), $d->copy()->endOfQuarter()],
            default     => [$d->copy()->startOfMonth(), $d->copy()->endOfMonth()],
        };
    }

    /** @return array<int,array{user_id:int,name:string,points:float,admissions:int,commission:array<string,float>}> best first */
    public function leaderboard(int $companyId, string $period, ?string $on = null): array
    {
        [$from, $to] = $this->range($period, $on);
        $by = StaffLedger::where('company_id', $companyId)->whereBetween('txn_date', [$from->toDateString(), $to->toDateString()])->get()->groupBy('user_id');
        $names = DB::table('users')->whereIn('id', $by->keys())->pluck('name', 'id');
        $out = [];
        foreach ($by as $uid => $rows) {
            $out[] = ['user_id' => (int) $uid, 'name' => $names[$uid] ?? 'Unknown', 'points' => round((float) $rows->sum('points'), 2), 'target_credit' => round((float) $rows->sum('target_credit'), 2),
                'admissions' => $rows->where('txn_type', 'credit')->pluck('lead_id')->unique()->count(), 'commission' => $this->byStatus($rows)];
        }
        usort($out, fn ($a, $b) => [$b['points'], $b['commission']['paid']] <=> [$a['points'], $a['commission']['paid']]);
        return $out;
    }

    /** One person's numbers. $seeCommission false hides money (policy: staff do not see commission). */
    public function staff(int $companyId, int $userId, string $period, bool $seeCommission = true, ?string $on = null): array
    {
        [$from, $to] = $this->range($period, $on);
        $rows = StaffLedger::where('company_id', $companyId)->where('user_id', $userId)->whereBetween('txn_date', [$from->toDateString(), $to->toDateString()])->get();
        $points = round((float) $rows->sum('points'), 2);
        $policy = app(PayoutPolicy::class)->current($companyId);
        $target = (float) ($policy['points']['targets'][match ($period) { 'yearly' => 'yearly', 'quarterly' => 'quarterly', default => 'monthly' }] ?? 0);
        $closed = array_merge(\App\Modules\Lead\Services\LeadStageService::keysOfType($companyId, 'won'), \App\Modules\Lead\Services\LeadStageService::keysOfType($companyId, 'lost'));
        $leads = Lead::where('company_id', $companyId)->where('assigned_to', $userId);
        $credits = StaffLedger::where('company_id', $companyId)->where('user_id', $userId)->where('txn_type', 'credit')->whereNotNull('lead_id')->get();
        $roleCount = fn (string $r) => $credits->where('role', $r)->pluck('lead_id')->unique()->count();
        return [
            'user_id' => $userId, 'period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'assigned_leads' => (clone $leads)->count(), 'active_leads' => (clone $leads)->whereNotIn('stage', $closed)->count(),
            'follow_ups_done' => Schema::hasTable('crm_tasks') ? DB::table('crm_tasks')->where('company_id', $companyId)->where('assigned_to', $userId)->where('type', 'followup')->where('status', 'done')->count() : 0,
            'admissions' => ['total' => $credits->pluck('lead_id')->unique()->count(), 'owner' => $roleCount('owner'), 'follow_up' => $roleCount('follow_up'), 'closer' => $roleCount('closer'), 'receiver' => $roleCount('receiver')],
            'points' => $points, 'target_credit' => round((float) $rows->sum('target_credit'), 2), 'target' => $target, 'target_percent' => $target > 0 ? round($points / $target * 100, 1) : null,
            'commission' => $seeCommission ? $this->byStatus($rows) : null,
            'monthly' => $this->monthly($companyId, $userId, $seeCommission),
        ];
    }

    /** Commission per status; a reversal takes back from the status of the entry it reverses. */
    private function byStatus($rows): array
    {
        $out = ['pending' => 0.0, 'earned' => 0.0, 'approved' => 0.0, 'paid' => 0.0];
        $status = $rows->pluck('status', 'id');
        foreach ($rows as $r) {
            $s = $r->txn_type === 'reversal' ? ($status[$r->reverses_id] ?? StaffLedger::whereKey($r->reverses_id)->value('status')) : $r->status;
            if (isset($out[$s])) { $out[$s] += (float) $r->amount; }
        }
        return array_map(fn ($v) => round($v, 2), $out);
    }

    /** The last six months, newest last. */
    private function monthly(int $companyId, int $userId, bool $seeCommission): array
    {
        $out = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = today()->startOfMonth()->subMonths($i);
            $rows = StaffLedger::where('company_id', $companyId)->where('user_id', $userId)->whereBetween('txn_date', [$m->toDateString(), $m->copy()->endOfMonth()->toDateString()])->get();
            $out[] = ['month' => $m->format('Y-m'), 'points' => round((float) $rows->sum('points'), 2), 'commission' => $seeCommission ? round((float) $rows->sum('amount'), 2) : null];
        }
        return $out;
    }
}
