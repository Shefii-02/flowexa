<?php

namespace Tests\Feature\SalesTracker;

use App\Models\Lead;
use App\Modules\SalesTracker\Jobs\SyncEntryToSheet;
use App\Modules\SalesTracker\Jobs\SyncLeadToTracker;
use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Models\TrackerSheet;
use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\IncentiveReader;
use App\Modules\SalesTracker\Support\LeadSync;
use App\Modules\SalesTracker\Support\SheetService;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Fixes from the final whole-branch review (I-5, I-6, I-7): races, retries, late sale values, imported leads that convert. */
class ReviewFixesTest extends TrackerTestCase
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
        DB::table('users')->insert([['id' => 5, 'name' => 'Asha', 'company_id' => 7]]);
        app()->instance(IncentiveReader::class, new class extends IncentiveReader { public function for(int $c, float $a): float { return 0.0; } });
        $this->bindLeadSync();
    }

    private function bindLeadSync(?EntryService $entries = null): void
    {
        app()->bind(LeadSync::class, fn ($app) => new class($entries ?? $app->make(EntryService::class), $app->make(SheetService::class)) extends LeadSync {
            protected function stageKeys(int $companyId, string $type): array { return $type === 'won' ? ['enrolled'] : ($type === 'lost' ? ['lost'] : []); }
        });
    }

    private function lead(array $o = []): Lead
    {
        $cid = DB::table('contacts')->insertGetId(['company_id' => 7, 'name' => 'Ravi Kumar', 'phone' => '9876543210', 'created_at' => now(), 'updated_at' => now()]);
        return Lead::withoutEvents(fn () => Lead::unguarded(fn () => Lead::create($o + ['company_id' => 7, 'contact_id' => $cid, 'stage' => 'new', 'category' => 'IELTS', 'created_at' => Carbon::parse('2027-01-10 10:00'), 'updated_at' => now()])));
    }

    private function sync(Lead $l): void { app(LeadSync::class)->sync($l->id); }
    private function rows(Lead $l) { return TrackerEntry::where('lead_id', $l->id)->orderBy('id')->get(); }

    // ── I-5: races and retries ────────────────────────────────────────────────

    public function test_one_lead_cannot_have_two_rows_in_the_same_sheet(): void
    {
        $sheet = app(SheetService::class)->forMonth(7, '2027-01');
        TrackerEntry::create(['sheet_id' => $sheet->id, 'company_id' => 7, 'lead_id' => 3, 'origin' => 'lead', 'data' => []]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        TrackerEntry::create(['sheet_id' => $sheet->id, 'company_id' => 7, 'lead_id' => 3, 'origin' => 'lead', 'data' => []]);
    }

    public function test_manual_rows_are_not_limited_by_that_index(): void
    {
        $sheet = app(SheetService::class)->forMonth(7, '2027-01');
        foreach ([1, 2] as $_) { TrackerEntry::create(['sheet_id' => $sheet->id, 'company_id' => 7, 'lead_id' => null, 'origin' => 'manual', 'data' => []]); }
        $this->assertSame(2, TrackerEntry::count());
    }

    public function test_lead_sync_recovers_when_a_competing_job_inserts_the_row_first(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        $raced = false;
        $this->bindLeadSync(new class(app(\App\Modules\SalesTracker\Support\IncentiveReader::class), app(\App\Modules\SalesTracker\Support\InstallmentReader::class)) extends EntryService {
            public bool $raced = false;
            public function create(TrackerSheet $sheet, ?int $userId, array $data, string $origin = 'manual', ?int $leadId = null, bool $allowDuplicate = false, ?string $status = null, ?int $createdBy = null): \App\Modules\SalesTracker\Models\TrackerEntry
            {
                if ($origin === 'lead' && !$this->raced) {
                    $this->raced = true;   // the other worker wins the race: its row lands between our check and our insert
                    parent::create($sheet, $userId, $data, $origin, $leadId, $allowDuplicate, $status, $createdBy);
                }
                return parent::create($sheet, $userId, $data, $origin, $leadId, $allowDuplicate, $status, $createdBy);
            }
        });
        $this->sync($l);
        $this->assertCount(1, $this->rows($l));
    }

    public function test_two_first_requests_for_a_month_share_one_sheet(): void
    {
        $fired = false;
        TrackerSheet::creating(function ($sheet) use (&$fired) {
            if ($fired) { return; }
            $fired = true;   // another request creates the month's sheet just before ours is inserted
            DB::table('sales_tracker_sheets')->insert(['company_id' => $sheet->company_id, 'month' => $sheet->month, 'template_id' => null, 'columns' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        });
        $a = app(SheetService::class)->forMonth(7, '2027-05');
        TrackerSheet::flushEventListeners();
        $this->assertSame(1, TrackerSheet::where('month', '2027-05')->count());
        $this->assertSame($a->id, app(SheetService::class)->forMonth(7, '2027-05')->id);
    }

    public function test_sync_jobs_are_serialised_per_lead_and_per_sheet_and_retry(): void
    {
        $lead = new SyncLeadToTracker(42);
        $this->assertGreaterThan(1, $lead->tries);
        $this->assertTrue(collect($lead->middleware())->contains(fn ($m) => $m instanceof WithoutOverlapping));
        $entry = new SyncEntryToSheet(7, 3);
        $this->assertGreaterThan(1, $entry->tries);
        $this->assertTrue(collect($entry->middleware())->contains(fn ($m) => $m instanceof WithoutOverlapping));
    }

    public function test_a_failed_job_is_thrown_back_to_the_queue_until_its_last_attempt_then_dropped(): void
    {
        app()->bind(LeadSync::class, fn () => new class(app(EntryService::class), app(SheetService::class)) extends LeadSync { public function sync(int $leadId): void { throw new \RuntimeException('Google said 429'); } });
        $job = new SyncLeadToTracker(1);
        $queueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->setJob($queueJob);
        $queueJob->shouldReceive('attempts')->once()->andReturn(1);
        try { $job->handle(app(LeadSync::class)); $this->fail('an early failure must be retried, not swallowed'); } catch (\RuntimeException) {}
        $queueJob->shouldReceive('attempts')->once()->andReturn($job->tries);
        $job->handle(app(LeadSync::class));   // last attempt: logged and dropped, no exception
        $this->assertTrue(true);
    }

    // ── I-6: a sale value saved after the conversion ─────────────────────────

    public function test_a_change_to_the_sale_value_or_enrolled_date_triggers_a_sync(): void
    {
        Bus::fake();
        $l = $this->lead(['assigned_to' => 5, 'stage' => 'enrolled']);
        Lead::withoutEvents(fn () => $l->update(['sale_value' => 20000]));
        app(LeadSync::class)->onChanged($l);
        Bus::assertDispatched(SyncLeadToTracker::class);
    }

    public function test_a_sale_value_entered_after_conversion_reaches_the_row(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled', 'enrolled_at' => Carbon::parse('2027-01-20')]));
        $this->sync($l);
        $this->assertArrayNotHasKey('original_cost', $this->rows($l)[0]->data);
        Lead::withoutEvents(fn () => $l->update(['sale_value' => 20000]));
        $this->sync($l);
        $this->assertEquals(20000, $this->rows($l)[0]->data['original_cost']);
    }

    public function test_a_corrected_sale_value_replaces_the_synced_cost_but_never_a_typed_one(): void
    {
        $l = $this->lead(['assigned_to' => 5]);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled', 'sale_value' => 20000, 'enrolled_at' => Carbon::parse('2027-01-20')]));
        $this->sync($l);
        Lead::withoutEvents(fn () => $l->update(['sale_value' => 18000]));
        $this->sync($l);
        $this->assertEquals(18000, $this->rows($l)[0]->data['original_cost']);
        app(EntryService::class)->update($this->rows($l)[0], ['original_cost' => 17000]);   // a person sets the price by hand
        Lead::withoutEvents(fn () => $l->update(['sale_value' => 16000]));
        $this->sync($l);
        $this->assertEquals(17000, $this->rows($l)[0]->data['original_cost']);
    }

    // ── I-7: imported leads that convert ─────────────────────────────────────

    public function test_an_imported_lead_that_converts_gets_a_converted_row_and_no_lead_row(): void
    {
        $l = $this->lead(['assigned_to' => 5, 'source' => 'import']);
        $this->sync($l);
        $this->assertCount(0, $this->rows($l));
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled', 'sale_value' => 30000, 'enrolled_at' => Carbon::parse('2027-02-02')]));
        $this->sync($l);
        $rows = $this->rows($l);
        $this->assertCount(1, $rows);
        $this->assertSame('Converted', $rows[0]->status);
        $this->assertEquals(30000, $rows[0]->data['original_cost']);
        $this->assertSame('2027-02', TrackerSheet::find($rows[0]->sheet_id)->month);
    }

    public function test_an_import_reaching_a_won_stage_dispatches_but_other_import_changes_do_not(): void
    {
        Bus::fake();
        $l = $this->lead(['assigned_to' => 5, 'source' => 'import']);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'follow_up']));
        app(LeadSync::class)->onChanged($l);
        Bus::assertNotDispatched(SyncLeadToTracker::class);
        Lead::withoutEvents(fn () => $l->update(['stage' => 'enrolled']));
        app(LeadSync::class)->onChanged($l);
        Bus::assertDispatched(SyncLeadToTracker::class);
    }
}
