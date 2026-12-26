<?php

namespace App\Modules\Lead\Services;

use Illuminate\Support\Facades\DB;

/**
 * The twelve admin reports. Each returns ['columns' => string[], 'rows' => scalar[][]], always for one company.
 * Filters (all optional): from, to, staff, course, admission_status (approved|awaiting|rejected), payment_status (collected|admission), commission_status, role.
 */
class PayoutReports
{
    public const KEYS = ['staff_incentive', 'staff_commission', 'admission_attribution', 'ownership_history', 'temporary_assignment', 'course_commission', 'installment_commission',
        'monthly_performance', 'pending_commission', 'payout', 'refund_reversal', 'adjustment_audit'];

    public const TITLES = ['staff_incentive' => 'Staff-wise Incentive', 'staff_commission' => 'Staff-wise Commission', 'admission_attribution' => 'Admission Attribution', 'ownership_history' => 'Lead Ownership History',
        'temporary_assignment' => 'Temporary Assignment', 'course_commission' => 'Course-wise Commission', 'installment_commission' => 'Installment-wise Commission', 'monthly_performance' => 'Monthly Staff Performance',
        'pending_commission' => 'Pending Commission', 'payout' => 'Commission Payout', 'refund_reversal' => 'Refund and Reversal', 'adjustment_audit' => 'Manual Adjustment and Audit'];

    public function run(int $companyId, string $key, array $f): array
    {
        if (!in_array($key, self::KEYS, true)) { throw new \InvalidArgumentException("Unknown report {$key}"); }
        return $this->{'r' . str_replace('_', '', ucwords($key, '_'))}($companyId, $f);
    }

    // ── shared ───────────────────────────────────────────────────────────────

    private function ledger(int $cid, array $f)
    {
        $q = DB::table('staff_ledger as s')->leftJoin('leads as l', 'l.id', '=', 's.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('s.company_id', $cid)
            ->when(!empty($f['from']), fn ($w) => $w->whereDate('s.txn_date', '>=', $f['from']))->when(!empty($f['to']), fn ($w) => $w->whereDate('s.txn_date', '<=', $f['to']))
            ->when(!empty($f['staff']), fn ($w) => $w->where('s.user_id', (int) $f['staff']))->when(!empty($f['role']), fn ($w) => $w->where('s.role', $f['role']))
            ->when(!empty($f['commission_status']), fn ($w) => $w->where('s.status', $f['commission_status']))
            ->when(!empty($f['course']), fn ($w) => $w->where('l.listing_id', (int) $f['course']));
        return $this->leadFilters($q, $f)->when(!empty($f['payment_status']), fn ($w) => $f['payment_status'] === 'admission'
            ? $w->where('s.payment_ref', 'like', 'adm:%') : $w->where(fn ($x) => $x->where('s.payment_ref', 'like', 'inst:%')->orWhere('s.payment_ref', 'like', 'sale:%')));
    }

    private function leadFilters($q, array $f)
    {
        return $q->when(($f['admission_status'] ?? null) === 'approved', fn ($w) => $w->whereNotNull('l.verified_at'))
            ->when(($f['admission_status'] ?? null) === 'rejected', fn ($w) => $w->whereNotNull('l.verification_rejected_at'))
            ->when(($f['admission_status'] ?? null) === 'awaiting', fn ($w) => $w->whereNull('l.verified_at')->whereNull('l.verification_rejected_at'));
    }

    private function lead($r): string { return $r->lead_id ? 'Lead #' . $r->lead_id : '—'; }
    private function n($v): float { return round((float) $v, 2); }

    // ── reports ──────────────────────────────────────────────────────────────

    private function rStaffincentive(int $cid, array $f): array
    {
        $rows = $this->ledger($cid, $f)->where(fn ($w) => $w->where('s.points', '!=', 0)->orWhere('s.target_credit', '!=', 0))->get(['s.user_id', 'u.name', 's.points', 's.target_credit', 's.lead_id', 's.txn_type'])->groupBy('user_id');
        return ['columns' => ['Staff', 'Points earned', 'Points reversed', 'Net points', 'Target credit', 'Admissions'], 'rows' => $rows->map(fn ($g) => [
            $g[0]->name ?? 'Unknown', $this->n($g->where('points', '>', 0)->sum('points')), $this->n($g->where('points', '<', 0)->sum('points')), $this->n($g->sum('points')), $this->n($g->sum('target_credit')), $g->where('txn_type', 'credit')->pluck('lead_id')->unique()->count()])->values()->all()];
    }

    private function rStaffcommission(int $cid, array $f): array
    {
        $rows = $this->ledger($cid, $f)->get(['s.user_id', 'u.name', 's.amount', 's.status', 's.txn_type', 's.reverses_id'])->groupBy('user_id');
        return ['columns' => ['Staff', 'Pending', 'Earned', 'Approved', 'Paid', 'Reversed', 'Net'], 'rows' => $rows->map(fn ($g) => [
            $g[0]->name ?? 'Unknown', ...array_map(fn ($s) => $this->n($g->where('txn_type', '!=', 'reversal')->where('status', $s)->sum('amount')), ['pending', 'earned', 'approved', 'paid']),
            $this->n($g->where('txn_type', 'reversal')->sum('amount')), $this->n($g->sum('amount'))])->values()->all()];
    }

    private function rAdmissionattribution(int $cid, array $f): array
    {
        $latest = DB::table('admission_snapshots')->where('company_id', $cid)->selectRaw('lead_id, MAX(version) v')->groupBy('lead_id');
        $q = DB::table('admission_snapshots as a')->joinSub($latest, 'm', fn ($j) => $j->on('m.lead_id', '=', 'a.lead_id')->on('m.v', '=', 'a.version'))
            ->join('admission_contributions as k', 'k.snapshot_id', '=', 'a.id')->leftJoin('leads as l', 'l.id', '=', 'a.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as u', 'u.id', '=', 'k.user_id')
            ->where('a.company_id', $cid)->when(!empty($f['staff']), fn ($w) => $w->where('k.user_id', (int) $f['staff']))->when(!empty($f['role']), fn ($w) => $w->where('k.role', $f['role']))
            ->when(!empty($f['course']), fn ($w) => $w->where('l.listing_id', (int) $f['course']))
            ->when(!empty($f['from']), fn ($w) => $w->whereDate('a.created_at', '>=', $f['from']))->when(!empty($f['to']), fn ($w) => $w->whereDate('a.created_at', '<=', $f['to']));
        return ['columns' => ['Lead', 'Student', 'Version', 'Staff', 'Role', 'Share %', 'Policy version', 'Override reason'], 'rows' => $this->leadFilters($q, $f)->orderBy('a.lead_id')->get(['a.lead_id', 'c.name as student', 'a.version', 'u.name', 'k.role', 'k.share_percent', 'a.policy_version', 'a.override_reason'])
            ->map(fn ($r) => [$this->lead($r), $r->student ?? '', (int) $r->version, $r->name ?? '', $r->role, $this->n($r->share_percent), (int) $r->policy_version, $r->override_reason ?? ''])->all()];
    }

    private function rOwnershiphistory(int $cid, array $f): array
    {
        $q = DB::table('lead_roles as r')->leftJoin('leads as l', 'l.id', '=', 'r.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as u', 'u.id', '=', 'r.user_id')->where('r.company_id', $cid)
            ->when(!empty($f['staff']), fn ($w) => $w->where('r.user_id', (int) $f['staff']))->when(!empty($f['role']), fn ($w) => $w->where('r.role', $f['role']))->when(!empty($f['course']), fn ($w) => $w->where('l.listing_id', (int) $f['course']))
            ->when(!empty($f['from']), fn ($w) => $w->whereDate('r.created_at', '>=', $f['from']))->when(!empty($f['to']), fn ($w) => $w->whereDate('r.created_at', '<=', $f['to']));
        return ['columns' => ['Lead', 'Student', 'Role', 'Staff', 'Primary', 'From', 'Until', 'Reason'], 'rows' => $this->leadFilters($q, $f)->orderBy('r.lead_id')->orderBy('r.id')->get(['r.lead_id', 'c.name as student', 'r.role', 'u.name', 'r.is_primary', 'r.created_at', 'r.ended_at', 'r.reason'])
            ->map(fn ($r) => [$this->lead($r), $r->student ?? '', $r->role, $r->name ?? '', (bool) $r->is_primary, substr((string) $r->created_at, 0, 10), $r->ended_at ? substr($r->ended_at, 0, 10) : 'now', $r->reason ?? ''])->all()];
    }

    private function rTemporaryassignment(int $cid, array $f): array
    {
        $q = DB::table('lead_handovers as h')->leftJoin('leads as l', 'l.id', '=', 'h.lead_id')->leftJoin('contacts as c', 'c.id', '=', 'l.contact_id')->leftJoin('users as o', 'o.id', '=', 'h.original_owner_id')->leftJoin('users as t', 't.id', '=', 'h.to_user_id')
            ->where('h.company_id', $cid)->where('h.type', 'temporary')
            ->when(!empty($f['staff']), fn ($w) => $w->where(fn ($x) => $x->where('h.to_user_id', (int) $f['staff'])->orWhere('h.original_owner_id', (int) $f['staff'])))->when(!empty($f['course']), fn ($w) => $w->where('l.listing_id', (int) $f['course']))
            ->when(!empty($f['from']), fn ($w) => $w->whereDate('h.starts_at', '>=', $f['from']))->when(!empty($f['to']), fn ($w) => $w->whereDate('h.starts_at', '<=', $f['to']));
        return ['columns' => ['Lead', 'Student', 'Owner', 'Covered by', 'Reason', 'From', 'Until', 'Status'], 'rows' => $this->leadFilters($q, $f)->orderByDesc('h.id')->get(['h.lead_id', 'c.name as student', 'o.name as owner', 't.name as cover', 'h.reason', 'h.starts_at', 'h.ends_at', 'h.status'])
            ->map(fn ($r) => [$this->lead($r), $r->student ?? '', $r->owner ?? '', $r->cover ?? '', $r->reason ?? '', substr((string) $r->starts_at, 0, 10), substr((string) $r->ends_at, 0, 10), $r->status])->all()];
    }

    private function rCoursecommission(int $cid, array $f): array
    {
        $rows = $this->ledger($cid, $f)->leftJoin('listings as g', 'g.id', '=', 'l.listing_id')->get(['g.title', 'l.listing_id', 's.amount', 's.points', 's.lead_id'])->groupBy(fn ($r) => $r->listing_id ?? 0);
        return ['columns' => ['Course', 'Admissions', 'Commission', 'Points'], 'rows' => $rows->map(fn ($g) => [$g[0]->title ?? 'No course', $g->pluck('lead_id')->filter()->unique()->count(), $this->n($g->sum('amount')), $this->n($g->sum('points'))])->values()->all()];
    }

    private function rInstallmentcommission(int $cid, array $f): array
    {
        $q = $this->ledger($cid, $f)->where('s.payment_ref', 'like', 'inst:%')->where('s.txn_type', 'credit')->where('s.amount', '>', 0);
        return ['columns' => ['Date', 'Lead', 'Staff', 'Role', 'Payment', 'Payment amount', 'Commission', 'Status', 'Policy version'], 'rows' => $q->orderBy('s.id')->get(['s.txn_date', 's.lead_id', 'u.name', 's.role', 's.payment_ref', 's.base_amount', 's.amount', 's.status', 's.policy_version'])
            ->map(fn ($r) => [substr((string) $r->txn_date, 0, 10), $this->lead($r), $r->name ?? '', $r->role, $r->payment_ref, $this->n($r->base_amount), $this->n($r->amount), $r->status, (int) $r->policy_version])->all()];
    }

    private function rMonthlyperformance(int $cid, array $f): array
    {
        $rows = $this->ledger($cid, $f)->get(['s.user_id', 'u.name', 's.txn_date', 's.points', 's.amount', 's.lead_id', 's.txn_type'])->groupBy(fn ($r) => substr((string) $r->txn_date, 0, 7) . '|' . $r->user_id)->sortKeys();
        return ['columns' => ['Month', 'Staff', 'Points', 'Commission', 'Admissions'], 'rows' => $rows->map(fn ($g, $k) => [explode('|', $k)[0], $g[0]->name ?? 'Unknown', $this->n($g->sum('points')), $this->n($g->sum('amount')), $g->where('txn_type', 'credit')->pluck('lead_id')->filter()->unique()->count()])->values()->all()];
    }

    private function rPendingcommission(int $cid, array $f): array
    {
        $q = $this->ledger($cid, $f)->whereIn('s.status', ['pending', 'earned'])->where('s.amount', '!=', 0);
        return ['columns' => ['Date', 'Lead', 'Staff', 'Role', 'Amount', 'Status', 'Payment'], 'rows' => $q->orderBy('s.id')->get(['s.txn_date', 's.lead_id', 'u.name', 's.role', 's.amount', 's.status', 's.payment_ref'])
            ->map(fn ($r) => [substr((string) $r->txn_date, 0, 10), $this->lead($r), $r->name ?? '', $r->role ?? '', $this->n($r->amount), $r->status, $r->payment_ref ?? ''])->all()];
    }

    private function rPayout(int $cid, array $f): array
    {
        $q = DB::table('payouts as p')->leftJoin('users as a', 'a.id', '=', 'p.authorized_by')->leftJoin('users as b', 'b.id', '=', 'p.paid_by')->where('p.company_id', $cid)
            ->when(!empty($f['from']), fn ($w) => $w->whereDate('p.created_at', '>=', $f['from']))->when(!empty($f['to']), fn ($w) => $w->whereDate('p.created_at', '<=', $f['to']))
            ->when(!empty($f['commission_status']), fn ($w) => $w->where('p.status', $f['commission_status']));
        $n = DB::table('staff_ledger')->where('company_id', $cid)->whereNotNull('payout_id')->selectRaw('payout_id, COUNT(*) c')->groupBy('payout_id')->pluck('c', 'payout_id');
        return ['columns' => ['Reference', 'Period from', 'Period to', 'Status', 'Total', 'Entries', 'Authorized by', 'Paid by'], 'rows' => $q->orderByDesc('p.id')->get(['p.id', 'p.reference', 'p.period_from', 'p.period_to', 'p.status', 'p.total', 'a.name as auth', 'b.name as paidby'])
            ->map(fn ($r) => [$r->reference, (string) $r->period_from, (string) $r->period_to, $r->status, $this->n($r->total), (int) ($n[$r->id] ?? 0), $r->auth ?? '', $r->paidby ?? ''])->all()];
    }

    private function rRefundreversal(int $cid, array $f): array
    {
        $q = $this->ledger($cid, $f)->where('s.txn_type', 'reversal')->leftJoin('staff_ledger as o', 'o.id', '=', 's.reverses_id');
        return ['columns' => ['Date', 'Lead', 'Staff', 'Role', 'Amount', 'Points', 'Reason', 'Reverses entry', 'Original payment'], 'rows' => $q->orderBy('s.id')->get(['s.txn_date', 's.lead_id', 'u.name', 's.role', 's.amount', 's.points', 's.note', 's.reverses_id', 'o.payment_ref'])
            ->map(fn ($r) => [substr((string) $r->txn_date, 0, 10), $this->lead($r), $r->name ?? '', $r->role ?? '', $this->n($r->amount), $this->n($r->points), $r->note ?? '', (int) $r->reverses_id, $r->payment_ref ?? ''])->all()];
    }

    private function rAdjustmentaudit(int $cid, array $f): array
    {
        $q = $this->ledger($cid, $f)->whereIn('s.txn_type', ['adjustment', 'reversal'])->leftJoin('users as b', 'b.id', '=', 's.created_by');
        return ['columns' => ['Date', 'Type', 'Staff', 'Points', 'Amount', 'Reason', 'By', 'Entry'], 'rows' => $q->orderBy('s.id')->get(['s.txn_date', 's.txn_type', 'u.name', 's.points', 's.amount', 's.note', 'b.name as by', 's.id'])
            ->map(fn ($r) => [substr((string) $r->txn_date, 0, 10), $r->txn_type, $r->name ?? '', $this->n($r->points), $this->n($r->amount), $r->note ?? '', $r->by ?? '', (int) $r->id])->all()];
    }
}
