<?php

namespace Tests\Feature\SalesTracker;

use App\Models\GoogleIntegration;
use App\Modules\Google\GoogleClient;
use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\SheetService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FakeGoogle extends GoogleClient
{
    public array $calls = [];
    public int $next = 2;
    public int $sheets = 0;
    public ?\Closure $failAppend = null;

    public function __construct() {}
    public function createSpreadsheet(GoogleIntegration $i, string $title, ?string $folderId, array $header): array { $this->sheets++; $this->calls[] = ['create', $title, $header]; return ['id' => "sheet{$this->sheets}", 'url' => "https://docs.test/sheet{$this->sheets}"]; }
    public function appendRow(GoogleIntegration $i, string $spreadsheetId, array $row): int
    {
        if ($this->failAppend) { ($this->failAppend)(); }
        $this->calls[] = ['append', $spreadsheetId, $row];
        return $this->next++;
    }
    public function updateRow(GoogleIntegration $i, string $spreadsheetId, int $row, array $values): void { $this->calls[] = ['update', $spreadsheetId, $row, $values]; }
    public function writeAll(GoogleIntegration $i, string $spreadsheetId, array $rows): void { $this->calls[] = ['writeAll', $spreadsheetId, $rows]; }
    public function of(string $kind): array { return array_values(array_filter($this->calls, fn ($c) => $c[0] === $kind)); }
}

class GoogleSyncTest extends TrackerTestCase
{
    private FakeGoogle $g;
    private const BASE = '/api/v1/sales-tracker';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('companies', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->unsignedBigInteger('plan_id')->nullable(); $t->json('settings')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('google_integrations', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->boolean('is_active')->default(true); $t->string('google_email')->nullable(); $t->timestamps(); });
        DB::table('companies')->insert(['id' => 7, 'name' => 'Acme']);
        DB::table('users')->insert([['id' => 1, 'name' => 'Asha', 'company_id' => 7], ['id' => 2, 'name' => 'Ben', 'company_id' => 7]]);
        DB::table('google_integrations')->insert(['company_id' => 7, 'is_active' => true, 'google_email' => 'a@b.c']);
        DB::table('sales_tracker_settings')->insert(['company_id' => 7, 'google_sync' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->g = new FakeGoogle();
        app()->instance(GoogleClient::class, $this->g);
    }

    private function sheet(string $m = '2027-01') { return app(SheetService::class)->forMonth(7, $m); }
    private function add(array $o = []): TrackerEntry
    {
        return app(EntryService::class)->create($this->sheet(), 1, $o + ['date' => '2027-01-05', 'name' => 'Ravi', 'mobile' => '9', 'product' => 'IELTS', 'original_cost' => 1000, 'paid' => 400]);
    }

    public function test_create_makes_the_spreadsheet_once_and_appends_a_row_and_remembers_it(): void
    {
        $a = $this->add(); $b = $this->add(['name' => 'Asha C']);
        $this->assertCount(1, $this->g->of('create'));
        $header = $this->g->of('create')[0][2];
        $this->assertSame('Entry ID', end($header));
        $this->assertContains('Employee', $header);
        $this->assertContains('Customer name', $header);
        $this->assertStringContainsString('Sales Tracker', $this->g->of('create')[0][1]);
        $this->assertStringContainsString('Jan 2027', $this->g->of('create')[0][1]);
        $this->assertCount(2, $this->g->of('append'));
        $this->assertSame([2, 3], [$a->fresh()->google_row, $b->fresh()->google_row]);
        $this->assertSame('sheet1', $this->sheet()->google_spreadsheet_id);
        $row = $this->g->of('append')[0][2];
        $this->assertContains('Ravi', $row);
        $this->assertContains('Asha', $row);       // the employee's name
        $this->assertSame($a->id, end($row));
    }

    public function test_update_rewrites_that_row_not_a_new_one(): void
    {
        $e = $this->add();
        app(EntryService::class)->update($e, ['paid' => 900]);
        $this->assertCount(1, $this->g->of('append'));
        $u = $this->g->of('update');
        $this->assertCount(1, $u);
        $this->assertSame(2, $u[0][2]);
        $this->assertContains(100.0, $u[0][3]);   // the recomputed balance (1000 − 900)
    }

    public function test_verification_and_delete_are_mirrored(): void
    {
        $e = $this->add();
        $e->update(['verification' => 'verified']);
        event(new \App\Modules\SalesTracker\Events\TrackerEntryChanged($e, 'verified'));
        $this->assertContains('verified', end($this->g->calls)[3]);
        app(EntryService::class)->delete($e);
        $this->assertContains('Deleted', end($this->g->calls)[3]);
        $this->assertCount(1, $this->g->of('append'));
    }

    public function test_sync_is_off_by_default_and_makes_no_calls(): void
    {
        DB::table('sales_tracker_settings')->where('company_id', 7)->update(['google_sync' => false]);
        $this->add();
        $this->assertSame([], $this->g->calls);
    }

    public function test_a_google_failure_does_not_fail_the_save(): void
    {
        $this->g->failAppend = fn () => throw new \RuntimeException('Google is down');
        $e = $this->add();
        $this->assertNotNull($e->id);
        $this->assertNotNull(TrackerEntry::find($e->id));
        $this->assertNull($e->fresh()->google_row);
    }

    public function test_disconnected_google_switches_the_sync_off(): void
    {
        DB::table('google_integrations')->delete();
        $this->add();
        $this->assertSame([], $this->g->calls);
        $this->assertSame(0, (int) DB::table('sales_tracker_settings')->where('company_id', 7)->value('google_sync'));
    }

    public function test_a_spreadsheet_deleted_on_googles_side_is_recreated_once(): void
    {
        $this->add();                                                        // sheet1 + row 2
        $fails = 1;
        $this->g->failAppend = function () use (&$fails) { if ($fails-- > 0) { throw new \RuntimeException('Requested entity was not found.'); } };
        $b = $this->add(['name' => 'Second']);
        $this->assertCount(2, $this->g->of('create'));                       // sheet2 created
        $this->assertSame('sheet2', $this->sheet()->google_spreadsheet_id);
        $this->assertCount(1, $this->g->of('writeAll'));                     // and everything rewritten into it
        $this->assertNotNull($b->fresh()->google_row);
    }

    public function test_resync_rewrites_everything_and_is_idempotent(): void
    {
        $a = $this->add(); $b = $this->add(['name' => 'Asha C']);
        app(EntryService::class)->delete($b);
        $sync = app(\App\Modules\SalesTracker\Support\TrackerSheetSync::class);
        $sync->resync($this->sheet());
        $first = $this->g->of('writeAll')[0][2];
        $rows1 = TrackerEntry::withTrashed()->orderBy('id')->pluck('google_row')->all();
        $sync->resync($this->sheet());
        $this->assertSame($first, $this->g->of('writeAll')[1][2]);
        $this->assertSame($rows1, TrackerEntry::withTrashed()->orderBy('id')->pluck('google_row')->all());
        $this->assertSame([2, 3], $rows1);
        $this->assertCount(3, $first);                                       // header + both rows (the deleted one is marked, not dropped)
        $this->assertContains('Deleted', $first[2]);
    }

    public function test_the_api_turns_sync_on_only_when_google_is_connected_and_needs_manage(): void
    {
        DB::table('sales_tracker_settings')->delete();
        $this->actAs(['sales_tracker.view']);
        $this->putJson(self::BASE . '/google', ['enabled' => true])->assertForbidden();
        $this->actAs(['sales_tracker.manage']);
        DB::table('google_integrations')->delete();
        $this->putJson(self::BASE . '/google', ['enabled' => true])->assertStatus(422);
        DB::table('google_integrations')->insert(['company_id' => 7, 'is_active' => true, 'google_email' => 'a@b.c']);
        $this->putJson(self::BASE . '/google', ['enabled' => true])->assertOk();
        $r = $this->getJson(self::BASE . '/google')->assertOk();
        $this->assertTrue($r->json('enabled'));
        $this->assertTrue($r->json('available'));
    }

    public function test_resync_endpoint_needs_manage_and_returns_the_link(): void
    {
        $this->add();
        $this->actAs(['sales_tracker.view']);
        $this->postJson(self::BASE . '/months/2027-01/resync')->assertForbidden();
        $this->actAs(['sales_tracker.manage']);
        $r = $this->postJson(self::BASE . '/months/2027-01/resync')->assertOk();
        $this->assertSame('https://docs.test/sheet1', $r->json('google_url'));
    }
}
