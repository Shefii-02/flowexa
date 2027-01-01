<?php

namespace App\Modules\SalesTracker\Support;

use App\Modules\SalesTracker\Models\TrackerSheet;
use Illuminate\Support\Collection;

/**
 * Live totals for a set of rows (already filtered and already limited to what the viewer may see). Rejected rows count for nothing.
 * sales = original cost of Converted rows; collected = their paid; balance = their balance; total_due = only the positive balances.
 * $targets = user_id => monthly target for the staff in view — staff with a target but no rows still appear in per_staff.
 */
class TotalsService
{
    public function for(TrackerSheet $sheet, Collection $rows, array $targets): array
    {
        $live = $rows->filter(fn ($r) => $r['verification'] !== 'rejected');
        $staff = [];
        foreach ($live as $r) {
            $k = (int) ($r['user_id'] ?? 0);
            $a = $staff[$k] ?? $this->blank($k);
            $d = $r['data'];
            $a['rows']++;
            if ($r['verification'] === 'pending') { $a['pending_verification']++; }
            if ($r['duplicate_of'] !== null) { $a['duplicates']++; $staff[$k] = $a; continue; }   // flagged: shown, but not counted until someone marks it "not a duplicate"
            if ($r['status'] === 'Lead') { $a['leads']++; }
            if ($r['status'] === 'Converted') {
                $a['converted']++;
                $a['sales'] += (float) ($d['target_reduced'] ?? 0);
                $a['collected'] += (float) ($d['paid'] ?? 0);
                $a['balance'] += (float) ($d['balance'] ?? 0);
                $a['total_due'] += max(0, (float) ($d['balance'] ?? 0));
                $a['incentive'] += (float) ($d['incentive'] ?? 0);
            }
            $staff[$k] = $a;
        }
        foreach ($targets as $uid => $amount) { $staff[(int) $uid] ??= $this->blank((int) $uid); $staff[(int) $uid]['target'] = (float) $amount; }

        $perStaff = array_values(array_map(fn ($a) => $this->finish($a), $staff));
        $grand = $this->blank(0);
        foreach ($perStaff as $a) { foreach (['sales', 'collected', 'balance', 'total_due', 'incentive', 'target', 'converted', 'leads', 'pending_verification', 'rows', 'duplicates'] as $f) { $grand[$f] += $a[$f]; } }
        unset($grand['user_id']);

        return ['grand' => $this->finish($grand), 'per_staff' => $perStaff, 'columns' => $this->columnTotals($sheet, $live->filter(fn ($r) => $r['duplicate_of'] === null))];
    }

    private function blank(int $userId): array
    {
        return ['user_id' => $userId, 'sales' => 0.0, 'collected' => 0.0, 'balance' => 0.0, 'total_due' => 0.0, 'incentive' => 0.0, 'target' => 0.0,
            'converted' => 0, 'leads' => 0, 'pending_verification' => 0, 'rows' => 0, 'duplicates' => 0];
    }

    private function finish(array $a): array
    {
        $a['achieved_pct'] = $a['target'] > 0 ? round($a['sales'] / $a['target'] * 100, 1) : 0.0;
        $a['remaining_target'] = round($a['target'] - $a['sales'], 2);
        foreach (['sales', 'collected', 'balance', 'total_due', 'incentive', 'target'] as $f) { $a[$f] = round($a[$f], 2); }
        return $a;
    }

    /** Per-column footer: sum / count / avg as each template column says (columns with total "none" are left out). */
    private function columnTotals(TrackerSheet $sheet, Collection $live): array
    {
        $out = [];
        foreach ($sheet->columns as $c) {
            $mode = $c['total'] ?? 'none';
            if ($mode === 'none') { continue; }
            $vals = $live->map(fn ($r) => $r['data'][$c['key']] ?? null)->filter(fn ($v) => $v !== null && $v !== '')->values();
            $out[$c['key']] = match ($mode) {
                'count' => $vals->count(),
                'avg'   => $vals->count() ? round($vals->avg(fn ($v) => (float) $v), 2) : 0,
                default => round($vals->sum(fn ($v) => (float) $v), 2),
            };
        }
        return $out;
    }
}
