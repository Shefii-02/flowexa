<?php

namespace Tests\Feature\Payout;

use App\Models\User;
use App\Modules\Lead\Services\LedgerService;
use App\Modules\Lead\Services\PayoutPolicy;
use App\Modules\Lead\Services\PayoutReports;
use App\Modules\Lead\Services\TabularExport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class PayoutReportsTest extends ApprovalTestCase
{
    private const B = 12;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert(['id' => self::B, 'company_id' => self::CO, 'name' => 'B, "the" second', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('crm_tasks', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->string('title')->default('x'); $t->dateTime('due_at')->nullable(); $t->dateTime('completed_at')->nullable(); $t->timestamps(); });
        foreach (['2027_01_17_000001_create_lead_handovers', '2027_01_18_000001_add_return_to_to_lead_handovers', '2027_01_20_000001_create_lead_roles', '2027_01_21_000001_create_admission_snapshots', '2027_01_22_000001_create_payout_tables'] as $m) { (require base_path("database/migrations/{$m}.php"))->up(); }
        (new PayoutPolicy())->publish(self::CO, ['points_enabled' => true, 'commission_enabled' => true], 1);
    }

    private function entry(int $user, float $points, float $amount, string $status, string $role = 'owner', ?string $ref = 'inst:1', ?string $date = null, ?int $lead = null)
    {
        return app(LedgerService::class)->post(['company_id' => self::CO, 'user_id' => $user, 'lead_id' => $lead ?? $this->lead(true)->id, 'role' => $role, 'txn_type' => 'credit', 'points' => $points, 'amount' => $amount,
            'payment_ref' => $ref, 'base_amount' => $amount * 10, 'txn_date' => $date ?? today()->toDateString(), 'status' => $status, 'policy_version' => 1, 'mode' => 'both']);
    }

    public function test_every_report_runs_and_returns_its_columns(): void
    {
        $e = $this->entry(self::STAFF, 10, 0, 'approved'); $this->entry(self::B, 0, 500, 'earned', 'closer');
        app(LedgerService::class)->reverse($this->entry(self::STAFF, 0, 200, 'approved'), 1, 'refund', 50);
        foreach (PayoutReports::KEYS as $key) {
            $r = (new PayoutReports())->run(self::CO, $key, []);
            $this->assertNotEmpty($r['columns'], $key);
            foreach ($r['rows'] as $row) { $this->assertCount(count($r['columns']), $row, $key); }
        }
    }

    public function test_filters_narrow_the_rows(): void
    {
        $this->entry(self::STAFF, 0, 100, 'earned', 'owner', 'inst:1', today()->toDateString());
        $this->entry(self::B, 0, 300, 'paid', 'closer', 'inst:2', today()->subMonths(3)->toDateString());
        $rep = new PayoutReports();
        $this->assertCount(1, $rep->run(self::CO, 'staff_commission', ['staff' => self::STAFF])['rows']);
        $this->assertCount(1, $rep->run(self::CO, 'staff_commission', ['from' => today()->subDay()->toDateString(), 'to' => today()->toDateString()])['rows']);
        $this->assertCount(1, $rep->run(self::CO, 'staff_commission', ['role' => 'closer'])['rows']);
        $this->assertCount(1, $rep->run(self::CO, 'staff_commission', ['commission_status' => 'paid'])['rows']);
        $this->assertCount(2, $rep->run(self::CO, 'staff_commission', ['course' => 1])['rows']);
        $this->assertCount(0, $rep->run(self::CO, 'staff_commission', ['course' => 99])['rows']);
        $this->assertCount(2, $rep->run(self::CO, 'staff_commission', ['admission_status' => 'approved'])['rows']);
        $this->assertCount(0, $rep->run(self::CO, 'staff_commission', ['admission_status' => 'awaiting'])['rows']);
        $this->assertCount(2, $rep->run(self::CO, 'staff_commission', ['payment_status' => 'collected'])['rows']);
    }

    public function test_a_reversal_shows_in_the_refund_report_and_the_audit_report(): void
    {
        $e = $this->entry(self::STAFF, 0, 400, 'approved');
        app(LedgerService::class)->reverse($e, 1, 'student refund', 100);
        app(LedgerService::class)->adjust(self::CO, self::STAFF, 0, 25, 'goodwill', 1, true);
        $rep = new PayoutReports();
        $this->assertSame(-100.0, (float) $rep->run(self::CO, 'refund_reversal', [])['rows'][0][array_search('Amount', $rep->run(self::CO, 'refund_reversal', [])['columns'])]);
        $this->assertGreaterThanOrEqual(2, count($rep->run(self::CO, 'adjustment_audit', [])['rows']));
    }

    public function test_one_company_never_sees_anothers_rows(): void
    {
        $this->entry(self::STAFF, 0, 100, 'earned');
        DB::table('companies')->insert(['id' => 2, 'name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], (new PayoutReports())->run(2, 'staff_commission', [])['rows']);
    }

    public function test_csv_has_a_bom_and_escapes_commas_and_quotes(): void
    {
        $csv = TabularExport::csv(['Name', 'Amount'], [['B, "the" second', 12.5]]);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"B, ""the"" second",12.5', $csv);
    }

    public function test_excel_export_is_well_formed_xml_with_one_row_per_record(): void
    {
        $xml = TabularExport::xls('Report', ['Name', 'Amount'], [['A & B <x>', 12.5], ['C', 3]]);
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml));
        $this->assertSame(3, $doc->getElementsByTagName('Row')->length);   // header + 2
        $this->assertStringContainsString('A &amp; B &lt;x&gt;', $xml);
    }

    public function test_exports_and_unknown_reports_are_refused_over_http(): void
    {
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => self::LEAD_BOSS, 'company_id' => self::CO]); $this->actingAs($u);
        $this->entry(self::STAFF, 0, 100, 'earned');
        $this->getJson('/api/v1/leads/payout/reports/nope')->assertNotFound();
        $this->getJson('/api/v1/leads/payout/reports/staff_commission')->assertOk()->assertJsonStructure(['columns', 'rows']);
        $this->get('/api/v1/leads/payout/reports/staff_commission?format=csv')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        (new PayoutPolicy())->publish(self::CO, ['commission_enabled' => true, 'advanced' => ['exports' => false]], 1);
        $this->get('/api/v1/leads/payout/reports/staff_commission?format=csv')->assertStatus(403);
        $this->getJson('/api/v1/leads/payout/reports/staff_commission')->assertOk();   // viewing is still allowed
    }
}
