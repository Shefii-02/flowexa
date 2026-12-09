<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\AccExpenseClaim;
use App\Modules\Accounts\Models\AccLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Staff expense claims. Anyone can claim their own out-of-pocket spend with receipts; a manager (accounts.manage / hr.manage) approves it and
 * picks the expense account; the next HR payroll run adds it to that person's pay as "Expense reimbursement" and marks it paid on release.
 */
class ExpenseClaimController extends Controller
{
    public const CATEGORIES = ['Travel', 'Fuel', 'Food & meals', 'Accommodation', 'Client entertainment', 'Office supplies', 'Phone & internet', 'Other'];

    private function cid(): int { return (int) auth()->user()->company_id; }
    private function manager(): bool { $u = auth()->user(); return $u->isOwner() || $u->isSuperAdmin() || $u->hasAnyPermission(['accounts.manage', 'hr.manage']); }

    // GET /expense-claims?scope=mine|all&status=
    public function index(Request $r): JsonResponse
    {
        $all = $r->query('scope') === 'all' && $this->manager();
        $q = AccExpenseClaim::where('company_id', $this->cid())->with('user:id,name', 'reviewer:id,name', 'ledger:id,name')->latest('claim_date')->latest('id')
            ->when(! $all, fn ($q) => $q->where('user_id', auth()->id()))
            ->when($r->filled('status'), fn ($q) => $q->where('status', $r->query('status')));
        $rows = $q->limit(300)->get();
        $count = fn (string $s) => AccExpenseClaim::where('company_id', $this->cid())->where('status', $s)->when(! $all, fn ($q) => $q->where('user_id', auth()->id()))->count();
        return response()->json([
            'can_review' => $this->manager(), 'categories' => self::CATEGORIES,
            'pending' => $count('pending'), 'to_reimburse' => (float) AccExpenseClaim::where('company_id', $this->cid())->where('status', 'approved')->when(! $all, fn ($q) => $q->where('user_id', auth()->id()))->sum(\DB::raw('COALESCE(approved_amount, amount)')),
            'ledgers' => $this->manager() ? AccLedger::where('company_id', $this->cid())->where('nature', 'expense')->orderBy('code')->get(['id', 'name', 'code']) : [],
            'data' => $rows->map(fn ($c) => $c->toArray() + ['receipt_count' => count((array) $c->receipts)]),
        ]);
    }

    // POST /expense-claims  (multipart)
    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'claim_date' => 'required|date|before_or_equal:today|after:' . now()->subYear()->toDateString(), 'title' => 'required|string|max:150', 'category' => 'nullable|string|max:60',
            'amount' => 'required|numeric|gt:0|max:10000000', 'description' => 'nullable|string|max:2000',
            'receipts' => 'required|array|min:1|max:5', 'receipts.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ], ['receipts.required' => 'Attach at least one receipt (photo or PDF).', 'claim_date.before_or_equal' => 'The expense date cannot be in the future.', 'claim_date.after' => 'Claims older than a year cannot be filed.']);
        $files = [];
        foreach ($r->file('receipts') as $f) {
            $files[] = ['path' => $f->store("expense-claims/{$this->cid()}", 'local'), 'name' => mb_substr($f->getClientOriginalName(), 0, 120), 'size' => $f->getSize()];
        }
        $c = AccExpenseClaim::create(['company_id' => $this->cid(), 'user_id' => auth()->id(), 'claim_date' => $d['claim_date'], 'title' => $d['title'], 'category' => $d['category'] ?? null,
            'amount' => round((float) $d['amount'], 2), 'description' => $d['description'] ?? null, 'receipts' => $files]);
        return response()->json(['data' => $c, 'message' => 'Claim submitted for approval.'], 201);
    }

    private function find(int $id): AccExpenseClaim
    {
        return AccExpenseClaim::where('company_id', $this->cid())->when(! $this->manager(), fn ($q) => $q->where('user_id', auth()->id()))->findOrFail($id);
    }

    // GET /expense-claims/{id}/receipts/{n}
    public function receipt(int $id, int $n)
    {
        $c = $this->find($id);
        $f = ((array) $c->receipts)[$n] ?? null;
        abort_unless($f && Storage::disk('local')->exists($f['path']), 404);
        return Storage::disk('local')->response($f['path'], $f['name']);
    }

    // POST /expense-claims/{id}/review { decision, approved_amount?, expense_ledger_id?, note }
    public function review(Request $r, int $id): JsonResponse
    {
        abort_unless($this->manager(), 403, 'Only an accounts or HR manager can review claims.');
        $d = $r->validate(['decision' => 'required|in:approved,rejected', 'approved_amount' => 'nullable|numeric|gt:0', 'expense_ledger_id' => 'nullable|integer', 'note' => 'nullable|string|max:255']);
        $c = $this->find($id);
        if ($c->status !== 'pending') { throw ValidationException::withMessages(['decision' => "This claim is already {$c->status}."]); }
        if ((int) $c->user_id === (int) auth()->id() && ! auth()->user()->isOwner()) { throw ValidationException::withMessages(['decision' => 'You cannot approve your own claim — ask another manager.']); }
        if ($d['decision'] === 'rejected' && trim((string) ($d['note'] ?? '')) === '') { throw ValidationException::withMessages(['note' => 'Say why it is rejected.']); }
        $upd = ['status' => $d['decision'], 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'review_note' => $d['note'] ?? null];
        if ($d['decision'] === 'approved') {
            $amt = round((float) ($d['approved_amount'] ?? $c->amount), 2);
            if ($amt > $c->amount + 0.001) { throw ValidationException::withMessages(['approved_amount' => 'The approved amount cannot be more than the claim.']); }
            $ledger = ! empty($d['expense_ledger_id']) ? AccLedger::where('company_id', $this->cid())->where('nature', 'expense')->find($d['expense_ledger_id']) : null;
            if (! empty($d['expense_ledger_id']) && ! $ledger) { throw ValidationException::withMessages(['expense_ledger_id' => 'Pick an expense account.']); }
            $upd += ['approved_amount' => $amt, 'expense_ledger_id' => $ledger?->id];
        }
        $c->update($upd);
        \App\Services\StaffPush::toStaff((int) $c->user_id, 'leave_request_updates', 'expense_claim', $d['decision'] === 'approved' ? 'Expense claim approved' : 'Expense claim rejected',
            $d['decision'] === 'approved' ? "₹{$c->payable()} will be added to your next pay." : ($d['note'] ?: 'Your claim was not approved.'), ['action' => 'open_expense_claims']);
        return response()->json(['data' => $c->fresh(), 'message' => $d['decision'] === 'approved' ? 'Approved — it goes into the next payroll run.' : 'Rejected.']);
    }

    // POST /expense-claims/{id}/cancel — the owner withdraws a pending claim (its receipts are deleted)
    public function cancel(int $id): JsonResponse
    {
        $c = AccExpenseClaim::where('company_id', $this->cid())->where('user_id', auth()->id())->where('status', 'pending')->findOrFail($id);
        foreach ((array) $c->receipts as $f) { Storage::disk('local')->delete($f['path']); }
        $c->update(['status' => 'cancelled', 'receipts' => []]);
        return response()->json(['message' => 'Claim withdrawn.']);
    }
}
