<?php

namespace Tests\Feature\SalesTracker;

use App\Models\Lead;
use App\Modules\SalesTracker\Jobs\SyncLeadToTracker;
use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Models\TrackerSheet;
use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\IncentiveReader;
use App\Modules\SalesTracker\Support\LeadSync;
use App\Modules\SalesTracker\Support\SheetService;
use App\Modules\SalesTracker\Support\TotalsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeadSyncTest extends TrackerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('contacts', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->nullable(); $t->string('phone')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('leads', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('stage')->default('new'); $t->string('source')->nullable(); $t->string('category')->nullable(); $t->decimal('sale_value', 12, 2)->nullable();
            $t->unsignedBigInteger('listing_id')->nullable(); $t->timestamp('enrolled_at')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        DB::table('users')->insert([['id' => 5, 'name' => 'Asha', 'company_id' => 7], ['id' => 6, 'name' => 'Ben', 'company_id' => 7]]);
        app()->instance(IncentiveReader::class, new class extends IncentiveReader { public function for(int $c, float $a): float { return 0.0; } });
        app()->bind(LeadSync::class, fn ($app) => new class($app->make(EntryService::class), $app->make(SheetService::class)) extends LeadSync {
            protected function stageKeys(int $companyId, string $type): array { return $type === 'won' ? ['enrolled'] : ($type === 'lost' ? ['lost'] : []); }
        });
    }

    private function lead(array $o = []): Lead
    {
        $cid = DB::table('contacts')->insertGetId(['company_id' => 7, 'name' => $o['name'] ?? 'Ravi Kumar', 'phone' => '9876543210', 'created_at' => now(), 'updated_at' => now()]);
        unset($o['name']);
        return Lead::withoutEvents(fn () => Lead::unguarded(fn () => Lead::create($o + ['company_id' => 7, 'contact_id' => $cid, 'stage' => 'new', 'category' => 'IELTS', 'created_at' => Carbon::parse('2027-01-10 10:00'), 'updated_at' => now()])));
    }

    private function sync(Lead $l): void { app(LeadSync::class)->sync($l->id); }
    private function rows(Lead $l) { return TrackerEntry::where('lead_id', $l->id)->orderBy('id')->get(); }
    private function monthOf(TrackerEntry $e): string { return TrackerSheet::find($e->sheet_id)->month; }

    public function test_new_lead_creates_a_lead_row(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l);
        $r = $this->rows($l);
        $this->assertCount(1, $r);
        $this->assertSame('Lead', $r[0]->status);
        $this->assertSame('lead', $r[0]->origin);
        $this->assertSame(5, $r[0]->user_id);
        $this->assertSame('2027-01', $this->monthOf($r[0]));
        $this->assertSame('Ravi Kumar', $r[0]->data['name']);
        $this->assertSame('9876543210', $r[0]->data['mobile']);
        $this->assertSame('IELTS', $r[0]->data['product']);
        $this->assertSame('2027-01-10', $r[0]->data['date']);
    }

    public function test_lead_without_assignee_still_gets_a_row_and_fills_employee_later(): void
    {
        $l = $this->lead();
        $this->sync($l);
        $this->assertNull($this->rows($l)[0]->user_id);
        Lead::withoutEvents(fn () => $l->update(['assigned_to' => 5]));
        $this->sync($l);
        $this->assertCount(1, $this->rows($l));
        $this->assertSame(5, $this->rows($l)[0]->user_id);
    }

    public function test_import_leads_are_skipped(): void
    {
        $l = $this->lead(['source' => 'import']);
        $this->sync($l);
        $this->assertCount(0, $this->rows($l));
    }

    public function test_sync_is_idempotent(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l); $this->sync($l); $this->sync($l);
        $this->assertCount(1, $this->rows($l));
    }

    public function test_same_month_conversion_updates_the_same_row(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled', 'sale_value' => 15000, 'enrolled_at' => Carbon::parse('2027-01-20')]));
        $this->sync($l);
        $r = $this->rows($l);
        $this->assertCount(1, $r);
        $this->assertSame('Converted', $r[0]->status);
        $this->assertEquals(15000, $r[0]->data['original_cost']);
    }

    public function test_later_month_conversion_adds_a_row_and_does_not_double_count(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled', 'sale_value' => 15000, 'enrolled_at' => Carbon::parse('2027-02-03')]));
        $this->sync($l);
        [$jan, $feb] = $this->rows($l)->all();
        $this->assertSame('2027-01', $this->monthOf($jan));
        $this->assertSame('Converted in Feb 2027', $jan->status);
        $this->assertSame('2027-02', $this->monthOf($feb));
        $this->assertSame('Converted', $feb->status);
        $this->assertEquals(15000, $feb->data['original_cost']);
        $sales = fn (string $m) => app(TotalsService::class)->for($s = app(SheetService::class)->forMonth(7, $m), app(EntryService::class)->withComputed($s), [])['grand']['sales'];
        $this->assertEquals(0, $sales('2027-01'));
        $this->assertEquals(15000, $sales('2027-02'));
        $this->sync($l);
        $this->assertCount(2, $this->rows($l), 'syncing again must not add a third row');
    }

    public function test_lost_marks_the_row_lost_and_reopening_reverts_never_deletes(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'lost']));
        $this->sync($l);
        $this->assertSame('Lost', $this->rows($l)[0]->status);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled', 'sale_value' => 900, 'enrolled_at' => Carbon::parse('2027-02-03')]));
        $this->sync($l);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'follow_up']));
        $this->sync($l);
        $r = $this->rows($l);
        $this->assertCount(2, $r);
        $this->assertSame(['Lead', 'Lead'], $r->pluck('status')->all());
    }

    public function test_cells_a_person_edited_are_not_overwritten_by_a_later_sync(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l);
        app(EntryService::class)->update($this->rows($l)[0], ['product' => 'PTE Gold']);
        Lead::withoutEvents(fn () => $l->update(['category' => 'Something else']));
        $this->sync($l);
        $this->assertSame('PTE Gold', $this->rows($l)[0]->data['product']);
    }

    public function test_lead_converting_into_a_duplicate_saves_flagged_not_dropped(): void
    {
        $sheet = app(SheetService::class)->forMonth(7, '2027-01');
        $orig = app(EntryService::class)->create($sheet, 6, ['name' => 'Ravi Kumar', 'mobile' => '1', 'product' => 'IELTS', 'original_cost' => 15000]);
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled', 'sale_value' => 15000, 'enrolled_at' => Carbon::parse('2027-01-25')]));
        $this->sync($l);
        $row = $this->rows($l)[0];
        $this->assertSame('Converted', $row->status);
        $this->assertSame($orig->id, $row->duplicate_of);
    }

    public function test_a_verified_row_keeps_its_employee_when_the_lead_is_reassigned(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $this->sync($l);
        $this->rows($l)[0]->update(['verification' => 'verified']);
        Lead::withoutEvents(fn () => $l->update(['assigned_to' => 6]));
        $this->sync($l);
        $this->assertSame(5, $this->rows($l)[0]->user_id);
    }

    public function test_a_tracker_failure_never_breaks_the_job_or_lead_creation(): void
    {
        app()->bind(LeadSync::class, fn () => new class(app(EntryService::class), app(SheetService::class)) extends LeadSync { public function sync(int $leadId): void { throw new \RuntimeException('boom'); } });
        (new SyncLeadToTracker(1))->handle(app(LeadSync::class));
        $this->assertTrue(true);   // reaching here is the assertion: nothing was thrown
    }

    public function test_created_dispatches_a_delayed_job_and_imports_dispatch_nothing(): void
    {
        Bus::fake();
        $sync = app(LeadSync::class);
        $sync->onCreated($this->lead(['assigned_to' => 5]));
        Bus::assertDispatched(SyncLeadToTracker::class, fn ($j) => $j->delay !== null);
        Bus::fake();
        $sync->onCreated($this->lead(['source' => 'import']));
        Bus::assertNotDispatched(SyncLeadToTracker::class);
    }

    public function test_changed_dispatches_only_when_stage_or_assignee_changed(): void
    {
        Bus::fake();
        $l = $this->lead(['assigned_to' => 5]);
        Lead::withoutEvents(fn () => $l->update(['source' => 'web']));   // a change the tracker does not care about
        app(LeadSync::class)->onChanged($l);
        Bus::assertNotDispatched(SyncLeadToTracker::class);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled']));
        app(LeadSync::class)->onChanged($l);
        Bus::assertDispatched(SyncLeadToTracker::class);
    }
}
