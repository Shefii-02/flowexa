<?php

namespace Tests\Feature\ApprovedAdmissions;

use App\Models\User;
use App\Modules\Hr\Models\HrIncentive;
use App\Models\ListingSale;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** HR → Sales: an admin corrects a sale's amount / date and the lead's deal value, lead cost and enrolled date. */
class SalesEditTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', function (Blueprint $t) { $t->unsignedBigInteger('role_id')->nullable(); $t->json('extra_permissions')->nullable(); });
        (require base_path('database/migrations/2026_10_23_000001_create_staff_access_sections.php'))->up();
        Schema::table('leads', function (Blueprint $t) { if (! Schema::hasColumn('leads', 'cost')) { $t->decimal('cost', 12, 2)->nullable(); } });
        $owner = DB::table('roles')->insertGetId(['name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::LEAD_BOSS)->update(['role_id' => $owner]);
        $this->withoutMiddleware();
        $this->actingAs(User::find(self::LEAD_BOSS));
    }

    public function test_the_amount_deal_value_lead_cost_and_enrolled_date_can_be_corrected_and_the_incentive_follows(): void
    {
        $lead = $this->lead(true, 'enrolled', 20000); $sale = $this->sale($lead, 20000);
        $this->assertEquals(2000, $sale->fresh('incentive')->incentive?->amount);                           // 10% of the first amount

        $r = $this->patchJson("/api/v1/hr/sales/{$sale->id}", ['amount' => 15000, 'deal_value' => 18000, 'lead_value' => 500, 'enrolled_at' => '2026-12-01', 'sold_at' => '2026-12-01'])->assertOk();

        $fresh = $lead->fresh();
        $this->assertEquals(18000, $fresh->sale_value);
        $this->assertEquals(500, $fresh->cost);
        $this->assertSame('2026-12-01', $fresh->enrolled_at->toDateString());
        $this->assertSame(1, ListingSale::onlyTrashed()->count());                                          // the old figure is taken back …
        $new = ListingSale::where('lead_id', $lead->id)->first();
        $this->assertEquals(15000, $new->amount);                                                           // … and the corrected sale stands
        $this->assertSame('2026-12-01', $new->sold_at->toDateString());
        $this->assertEquals(1500, $new->fresh('incentive')->incentive?->amount);                            // the incentive was worked out again
        $this->assertTrue(DB::table('lead_events')->where('lead_id', $lead->id)->where('event', 'conversion_edited')->exists());
    }

    public function test_a_sale_whose_incentive_was_already_paid_cannot_be_changed_and_nothing_else_changes(): void
    {
        $lead = $this->lead(true, 'enrolled', 20000); $sale = $this->sale($lead, 20000);
        HrIncentive::whereKey($sale->fresh()->incentive_id)->update(['status' => 'paid']);
        $this->patchJson("/api/v1/hr/sales/{$sale->id}", ['amount' => 1000, 'deal_value' => 1000])->assertStatus(422);
        $this->assertEquals(20000, $lead->fresh()->sale_value);                                              // the lead edit rolled back with it
        $this->assertEquals(20000, $sale->fresh()->amount);
    }

    public function test_an_installment_payment_row_is_changed_from_the_installments_tab_not_here(): void
    {
        $lead = $this->lead(true, 'enrolled', 20000);
        $row = app(\App\Modules\Hr\Support\SalesService::class)->record(self::CO, ['listing_id' => 1, 'lead_id' => $lead->id, 'staff_id' => self::STAFF, 'amount' => 5000, 'sold_at' => now()->toDateString(), 'note' => 'Installment payment #1', 'skip_incentive' => true]);
        $this->patchJson("/api/v1/hr/sales/{$row->id}", ['amount' => 6000])->assertStatus(422);
    }
}
