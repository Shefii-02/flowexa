<?php

namespace Tests\Feature\Payout;

use App\Modules\Lead\Models\StaffLedger;
use App\Modules\Lead\Services\LedgerService;
use App\Modules\Lead\Services\PayoutPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class LedgerTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_000001_create_payout_tables.php'))->up();
    }

    private function entry(float $amount = 1000, float $points = 0, string $status = 'pending'): StaffLedger
    {
        return app(LedgerService::class)->post(['company_id' => self::CO, 'user_id' => self::STAFF, 'lead_id' => 1, 'role' => 'owner', 'txn_type' => 'credit', 'amount' => $amount, 'points' => $points, 'txn_date' => today()->toDateString(), 'status' => $status, 'created_by' => 1]);
    }

    public function test_entries_cannot_be_deleted_or_have_their_money_edited(): void
    {
        $e = $this->entry();
        try { $e->delete(); $this->fail('deleted'); } catch (\LogicException $x) { $this->assertTrue(true); }
        $this->expectException(\LogicException::class);
        $e->update(['amount' => 5]);
    }

    public function test_each_transition_is_recorded_and_the_order_is_enforced(): void
    {
        $svc = app(LedgerService::class);
        $e = $this->entry();
        $svc->transition($e, 'earned', 1, null);
        $svc->transition($e->fresh(), 'approved', 1, 'ok');
        $this->assertSame(['pending', 'earned', 'approved'], DB::table('ledger_status_events')->where('ledger_id', $e->id)->orderBy('id')->pluck('to_status')->all());
        $this->expectException(ValidationException::class);
        $svc->transition($e->fresh(), 'earned', 1, null);   // backwards
    }

    public function test_paid_can_only_be_reached_through_a_payout(): void
    {
        $svc = app(LedgerService::class);
        $e = $this->entry(1000, 0, 'approved');
        try { $svc->transition($e, 'paid', 1, null); $this->fail('paid directly'); } catch (ValidationException $x) { $this->assertTrue(true); }
        $this->assertSame('approved', $e->fresh()->status);
    }

    public function test_a_reversal_is_a_new_negative_row_linked_to_the_original_and_is_capped(): void
    {
        $svc = app(LedgerService::class);
        $e = $this->entry(1000, 10, 'earned');
        $r1 = $svc->reverse($e, 1, 'refund', 400);
        $this->assertSame([-400.0, 'reversal', $e->id], [(float) $r1->amount, $r1->txn_type, (int) $r1->reverses_id]);
        $this->assertSame('earned', $e->fresh()->status);               // only partly reversed
        $r2 = $svc->reverse($e->fresh(), 1, 'rest', 5000);              // asks for more than is left
        $this->assertSame(-600.0, (float) $r2->amount);
        $this->assertSame('reversed', $e->fresh()->status);
        $this->assertSame(0.0, round((float) StaffLedger::where('id', $e->id)->orWhere('reverses_id', $e->id)->sum('amount'), 2));
        $this->assertSame(3, StaffLedger::count());                     // nothing deleted
        $this->expectException(ValidationException::class);
        $svc->reverse($e->fresh(), 1, 'again', null);                   // nothing left to reverse
    }

    public function test_a_payout_needs_authorization_when_the_policy_asks_for_it_and_then_marks_entries_paid(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['commission_enabled' => true, 'approval' => ['payout_authorization' => true]], 1);
        $svc = app(LedgerService::class);
        $a = $this->entry(1000, 0, 'approved'); $b = $this->entry(500, 0, 'approved'); $pending = $this->entry(300, 0, 'pending');
        $p = $svc->createPayout(self::CO, [$a->id, $b->id], 1);
        $this->assertSame(1500.0, (float) $p->total);
        try { $svc->markPayoutPaid($p, 1); $this->fail('paid without authorization'); } catch (ValidationException $x) { $this->assertTrue(true); }
        $svc->authorizePayout($p->fresh(), 2);
        $svc->markPayoutPaid($p->fresh(), 3);
        $this->assertSame(['paid', 'paid', 'pending'], [$a->fresh()->status, $b->fresh()->status, $pending->fresh()->status]);
        $this->assertSame($p->id, (int) $a->fresh()->payout_id);
        $this->expectException(ValidationException::class);
        $svc->createPayout(self::CO, [$pending->id], 1);               // only approved entries can be paid
    }

    public function test_a_manual_adjustment_needs_an_admin_when_the_policy_says_so_and_a_reason(): void
    {
        (new PayoutPolicy())->publish(self::CO, ['commission_enabled' => true, 'approval' => ['adjustment_requires_admin' => true]], 1);
        $svc = app(LedgerService::class);
        try { $svc->adjust(self::CO, self::STAFF, 0, 100, 'bonus', 1, false); $this->fail('non admin'); } catch (ValidationException $x) { $this->assertTrue(true); }
        try { $svc->adjust(self::CO, self::STAFF, 0, 100, ' ', 1, true); $this->fail('no reason'); } catch (ValidationException $x) { $this->assertTrue(true); }
        $a = $svc->adjust(self::CO, self::STAFF, 5, 100, 'correction', 1, true);
        $this->assertSame(['adjustment', 100.0, 5.0], [$a->txn_type, (float) $a->amount, (float) $a->points]);
    }
}
