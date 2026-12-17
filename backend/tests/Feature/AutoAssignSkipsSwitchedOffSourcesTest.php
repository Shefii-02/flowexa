<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Services\LeadAssignment\ScheduledAutoAssigner;
use App\Services\LeadSourceGate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Mcp\BuildsCrmTables;
use Tests\Feature\Mcp\BuildsGateTables;
use Tests\TestCase;

/** Leads from a switched-off source or account are skipped on purpose by auto-assign, and the run says so instead of reporting "0 checked". */
class AutoAssignSkipsSwitchedOffSourcesTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCrmTables();
        Schema::create('lead_source_settings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('source'); $t->boolean('is_enabled')->default(true); $t->string('review_mode')->nullable(); $t->timestamps(); });
        Schema::create('lead_account_switches', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('origin_type'); $t->unsignedBigInteger('origin_id'); $t->boolean('is_enabled')->default(true); $t->timestamps(); });
        Schema::table('lead_assignment_rules', function (Blueprint $t) {   // the shared builder makes a slim table: add what the run reads and writes
            $t->string('notification_mode')->default('auto'); $t->boolean('assign_outside_hours')->default(true);
            $t->timestamp('auto_assign_last_run_at')->nullable(); $t->integer('auto_assign_last_run_count')->nullable();
            $t->boolean('rr_check_available')->default(true); $t->boolean('rr_check_load')->default(true); $t->boolean('rr_check_idle')->default(true); $t->boolean('use_staff_weightage')->default(true);
        });
        Schema::create('staff_availability', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('staff_id'); $t->boolean('is_online')->default(false); $t->boolean('is_available')->default(true); $t->timestamp('last_seen_at')->nullable();
            $t->integer('current_leads_count')->default(0); $t->integer('today_leads_count')->default(0); $t->integer('today_conversions')->default(0); $t->integer('total_conversions')->default(0);
            $t->float('avg_response_time_minutes')->default(0); $t->float('conversion_rate')->default(0); $t->float('performance_score')->default(0); $t->string('status')->default('online'); $t->timestamps();
        });
        $this->company = $this->makeCompany($this->makePlan(null));
        DB::table('lead_assignment_rules')->insert(['company_id' => $this->company, 'auto_assign_enabled' => true, 'notification_mode' => 'auto', 'created_at' => now(), 'updated_at' => now()]);
        LeadSourceGate::forgetMemo();
    }

    private function lead(?string $source, ?string $originType = null, ?int $originId = null): int
    {
        return DB::table('leads')->insertGetId(['company_id' => $this->company, 'stage' => 'new', 'source' => $source, 'origin_type' => $originType, 'origin_id' => $originId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_off_constraint_finds_leads_of_an_off_source_and_of_an_off_account_and_nothing_else(): void
    {
        DB::table('lead_source_settings')->insert(['company_id' => $this->company, 'source' => 'wa_chat', 'is_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_account_switches')->insert(['company_id' => $this->company, 'origin_type' => 'phone_number', 'origin_id' => 7, 'is_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        $waChat = $this->lead('wa_chat', 'wa_session', 1);
        $offNumber = $this->lead('whatsapp_cloud', 'phone_number', 7);
        $this->lead('whatsapp_cloud', 'phone_number', 8);   // another number: on
        $this->lead('instagram');                            // on
        $this->lead(null);                                   // no source at all: never "off"

        $constraint = LeadSourceGate::offConstraint($this->company);
        $off = Lead::where('company_id', $this->company)->where($constraint)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$waChat, $offNumber], $off);
    }

    public function test_nothing_switched_off_means_no_constraint(): void
    {
        $this->assertNull(LeadSourceGate::offConstraint($this->company));
    }

    public function test_the_run_skips_off_source_leads_and_says_how_many(): void
    {
        DB::table('lead_source_settings')->insert(['company_id' => $this->company, 'source' => 'wa_chat', 'is_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        foreach (range(1, 3) as $_) { $this->lead('wa_chat', 'wa_session', 1); }

        $r = app(ScheduledAutoAssigner::class)->runForCompany(\App\Models\Company::findOrFail($this->company), true);

        $this->assertSame(3, $r['skipped_off_source']);   // reported, not hidden
        $this->assertSame(0, $r['found']);                // none were worked on
        $this->assertSame(0, $r['routed']);
        $this->assertSame(3, $r['still_unassigned']);     // they stay unassigned
        $this->assertSame(0, DB::table('lead_assignments')->count() ?? 0);
    }

    public function test_leads_with_no_source_are_still_picked_up(): void
    {
        DB::table('lead_source_settings')->insert(['company_id' => $this->company, 'source' => 'wa_chat', 'is_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->lead('wa_chat');   // off
        $this->lead(null);        // organic: must stay in the batch (a "NOT (source IN …)" would have dropped it)

        $q = Lead::where('company_id', $this->company)->whereNull('assigned_to');
        $leads = (new Lead)->getTable();
        $q->whereNotIn("{$leads}.id", fn ($sub) => $sub->select('id')->from($leads)->where('company_id', $this->company)->where(LeadSourceGate::offConstraint($this->company)));

        $this->assertSame(1, $q->count());
        $this->assertNull($q->first()->source);
    }

    public function test_the_breakdown_names_the_switched_off_source_and_account(): void
    {
        DB::table('lead_source_settings')->insert(['company_id' => $this->company, 'source' => 'wa_chat', 'is_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        foreach (range(1, 3) as $_) { DB::table('leads')->insert(['company_id' => $this->company, 'stage' => 'new', 'source' => 'wa_chat', 'origin_type' => 'wa_session', 'origin_id' => 1, 'origin_label' => 'co3-1pm8aaayes', 'created_at' => now(), 'updated_at' => now()]); }
        $this->lead('instagram');   // a source that is on: not in the breakdown

        $unassigned = Lead::where('company_id', $this->company)->whereNull('assigned_to')->whereNotIn('stage', ['enrolled', 'lost']);

        $this->assertSame([['source' => 'WA Chat', 'account' => 'co3-1pm8aaayes', 'count' => 3]], LeadSourceGate::offBreakdown($this->company, $unassigned));
    }

    public function test_round_robin_never_ends_up_with_no_condition_at_all(): void
    {
        DB::table('lead_assignment_rules')->where('company_id', $this->company)->update(['rr_check_available' => false, 'rr_check_load' => false, 'rr_check_idle' => false]);

        $c = \App\Models\LeadAssignmentRule::rrChecks($this->company);

        $this->assertTrue($c['load']);      // falls back to least-loaded, so the turns still rotate
        $this->assertFalse($c['available']);
        $this->assertFalse($c['idle']);
    }
}
