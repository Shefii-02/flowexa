<?php

namespace Tests\Feature\SalesTracker;

use App\Models\Lead;
use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\IncentiveReader;
use App\Modules\SalesTracker\Support\LeadSync;
use App\Modules\SalesTracker\Support\SheetService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The walkthrough from the plan's last task, end to end: template → month → target → lead → conversion → duplicate → verification → totals. */
class EndToEndTest extends TrackerTestCase
{
    private const B = '/api/v1/sales-tracker';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('contacts', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->nullable(); $t->string('phone')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('leads', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('stage')->default('new'); $t->string('source')->nullable(); $t->string('category')->nullable(); $t->decimal('sale_value', 12, 2)->nullable();
            $t->unsignedBigInteger('listing_id')->nullable(); $t->timestamp('enrolled_at')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        DB::table('users')->insert([['id' => 5, 'name' => 'Asha', 'company_id' => 7], ['id' => 8, 'name' => 'Hema HR', 'company_id' => 7]]);
        app()->instance(IncentiveReader::class, new class extends IncentiveReader { public function for(int $c, float $a): float { return round($a * 0.02, 2); } });
        app()->bind(LeadSync::class, fn ($app) => new class($app->make(EntryService::class), $app->make(SheetService::class)) extends LeadSync {
            protected function stageKeys(int $companyId, string $type): array { return $type === 'won' ? ['enrolled'] : ($type === 'lost' ? ['lost'] : []); }
        });
    }

    public function test_the_whole_month_from_template_to_verified_totals(): void
    {
        // 1. admin: an edu-tech template, chosen for January, with a target for Asha
        $this->actAs(['sales_tracker.templates', 'sales_tracker.view_all'], 1, 'admin');
        $cols = array_map(fn ($k) => ['key' => $k, 'dup_key' => in_array($k, ['name', 'product', 'original_cost'], true)], ['date', 'name', 'mobile', 'product', 'original_cost', 'paid', 'payment_method', 'balance', 'incentive', 'course', 'batch']);
        $tpl = $this->postJson(self::B . '/templates', ['name' => 'Admissions', 'industry' => 'edu_tech', 'columns' => $cols])->assertCreated()->json('template.id');
        $this->putJson(self::B . "/months/2027-01/template", ['template_id' => $tpl])->assertOk();
        $this->putJson(self::B . '/months/2027-01/targets/5', ['amount' => 50000])->assertOk();

        // 2. a lead arrives for Asha and converts the same month
        $cid = DB::table('contacts')->insertGetId(['company_id' => 7, 'name' => 'Ravi Kumar', 'phone' => '9876543210', 'created_at' => now(), 'updated_at' => now()]);
        $lead = Lead::withoutEvents(fn () => Lead::unguarded(fn () => Lead::create(['company_id' => 7, 'contact_id' => $cid, 'assigned_to' => 5, 'stage' => 'new', 'category' => 'IELTS', 'created_at' => Carbon::parse('2027-01-10'), 'updated_at' => now()])));
        app(LeadSync::class)->sync($lead->id);
        Lead::withoutEvents(fn () => $lead->update(['stage' => 'enrolled', 'sale_value' => 20000, 'enrolled_at' => Carbon::parse('2027-01-22')]));
        app(LeadSync::class)->sync($lead->id);

        // 3. Asha sees her own converted row; her figures follow her target
        $this->actAs(['sales_tracker.view'], 5);
        $mine = $this->getJson(self::B . '/months/2027-01/entries')->assertOk();
        $this->assertCount(1, $mine->json('entries'));
        $this->assertSame('Converted', $mine->json('entries.0.status'));
        $this->assertEquals(400, $mine->json('entries.0.data.incentive'));
        $this->assertEquals(20000, $mine->json('totals.grand.sales'));
        $this->assertEquals(40.0, $mine->json('totals.grand.achieved_pct'));
        $this->assertEquals(30000, $mine->json('totals.grand.remaining_target'));
        $rowId = $mine->json('entries.0.id');

        // 4. she types the same sale by hand: blocked, naming the original
        $dup = ['data' => ['name' => 'ravi kumar', 'mobile' => '1', 'product' => 'ielts', 'original_cost' => 20000, 'paid' => 5000]];
        $this->postJson(self::B . '/months/2027-01/entries', $dup)->assertStatus(422)->assertJsonPath('duplicate.original_id', $rowId);

        // 5. she cannot verify her own entry; HR can
        $this->actAs(['sales_tracker.view', 'sales_tracker.verify'], 5);
        $this->postJson(self::B . "/entries/$rowId/verify", ['decision' => 'verified'])->assertForbidden();
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.verify'], 8, 'hr');
        $this->postJson(self::B . "/entries/$rowId/verify", ['decision' => 'verified'])->assertOk()->assertJsonPath('entry.verification', 'verified');

        // 6. HR sees the company view with a per-staff line, and rejecting the row takes it out of every total
        $all = $this->getJson(self::B . '/months/2027-01/entries')->assertOk();
        $this->assertEquals(20000, $all->json('totals.grand.sales'));
        $this->assertSame(5, $all->json('totals.per_staff.0.user_id'));
        $this->actAs(['sales_tracker.view_all', 'sales_tracker.verify'], 8, 'hr');
        $this->postJson(self::B . "/entries/$rowId/verify", ['decision' => 'rejected', 'note' => 'receipt missing'])->assertOk();
        $this->assertEquals(0, $this->getJson(self::B . '/months/2027-01/entries')->json('totals.grand.sales'));
    }
}
