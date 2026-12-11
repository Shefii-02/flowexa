<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\AccVoucher;
use App\Modules\Accounts\Support\AccountsService;
use App\Support\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Voucher approvals. With an "approval threshold" set (Accounts settings), a voucher of at least that amount made by someone without accounts.approve is flagged
 * PENDING until an approver (accounts.approve, or the owner) approves it — never their own. The books are updated when the voucher is saved; approval is a review step on top:
 * rejecting cancels the voucher (its postings come out of the books, the number stays on record).
 */
class ApprovalController extends Controller
{
    public function __construct(private readonly AccountsService $svc) {}

    private function cid(): int { return (int) auth()->user()->company_id; }

    public static function canApprove($u): bool { return $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('accounts.approve'); }

    /** Called after a voucher is saved: flag it pending when it needs a second pair of eyes. */
    public static function flagIfNeeded(AccVoucher $v, $user, AccountsService $svc): void
    {
        $limit = (float) ($svc->settings((int) $v->company_id)->approval_threshold ?? 0);
        if ($limit <= 0 || $v->source_type || self::canApprove($user)) { return; }
        if ((float) $v->total >= $limit && $v->approval_status !== 'pending') {
            $v->forceFill(['approval_status' => 'pending', 'approved_by' => null, 'approved_at' => null])->save();
            AuditLog::record('accounts', 'needs_approval', "{$v->number} (₹" . number_format((float) $v->total, 2) . ') is waiting for approval', ['voucher_id' => $v->id], (int) $v->company_id);
        }
    }

    public function index(): JsonResponse
    {
        $rows = DB::table('acc_vouchers as v')->leftJoin('acc_ledgers as p', 'p.id', '=', 'v.party_ledger_id')->leftJoin('users as u', 'u.id', '=', 'v.created_by')->where('v.company_id', $this->cid())
            ->where('v.approval_status', 'pending')->where('v.is_cancelled', false)->orderBy('v.date')->get(['v.id', 'v.type', 'v.number', 'v.date', 'v.total', 'p.name as party', 'u.name as made_by', 'v.created_by']);
        return response()->json(['data' => $rows, 'can_approve' => self::canApprove(auth()->user()), 'threshold' => (float) ($this->svc->settings($this->cid())->approval_threshold ?? 0)]);
    }

    public function approve(int $id): JsonResponse
    {
        $u = auth()->user(); abort_unless(self::canApprove($u), 403, 'You cannot approve vouchers.');
        $v = AccVoucher::where('company_id', $this->cid())->where('approval_status', 'pending')->findOrFail($id);
        abort_if((int) $v->created_by === (int) $u->id && !$u->isOwner(), 422, 'You cannot approve your own voucher — ask someone else.');
        $v->forceFill(['approval_status' => 'approved', 'approved_by' => $u->id, 'approved_at' => now()])->save();
        AuditLog::record('accounts', 'approved', "{$v->number} approved", ['voucher_id' => $v->id]);
        return response()->json(['message' => "{$v->number} approved."]);
    }

    public function reject(int $id): JsonResponse
    {
        $u = auth()->user(); abort_unless(self::canApprove($u), 403, 'You cannot reject vouchers.');
        $v = AccVoucher::where('company_id', $this->cid())->where('approval_status', 'pending')->findOrFail($id);
        $this->svc->cancelVoucher($this->cid(), $v);
        $v->forceFill(['approval_status' => 'rejected', 'approved_by' => $u->id, 'approved_at' => now()])->save();
        AuditLog::record('accounts', 'rejected', "{$v->number} rejected and cancelled", ['voucher_id' => $v->id]);
        return response()->json(['message' => "{$v->number} rejected and cancelled."]);
    }
}
