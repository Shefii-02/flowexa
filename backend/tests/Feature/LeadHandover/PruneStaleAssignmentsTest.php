<?php

namespace Tests\Feature\LeadHandover;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** leads:prune-stale-assignments — the pile of staff-less pending rows a lead nobody could take used to collect. */
class PruneStaleAssignmentsTest extends HandoverTestCase
{
    public function test_it_reports_then_closes_all_but_the_newest_staffless_pending_row_per_lead(): void
    {
        Schema::create('lead_assignments', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('staff_id')->nullable();
            $t->string('status')->default('pending'); $t->timestamps();
        });
        $a = $this->lead(self::A); $b = $this->lead(self::A);
        foreach (range(1, 5) as $_) { DB::table('lead_assignments')->insert(['company_id' => self::CO, 'lead_id' => $a->id, 'staff_id' => null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]); }
        DB::table('lead_assignments')->insert(['company_id' => self::CO, 'lead_id' => $b->id, 'staff_id' => null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_assignments')->insert(['company_id' => self::CO, 'lead_id' => $b->id, 'staff_id' => self::A, 'status' => 'assigned', 'created_at' => now(), 'updated_at' => now()]);   // reached a person: never touched

        $this->artisan('leads:prune-stale-assignments')->expectsOutputToContain('4 stale pending row(s) across 1 lead(s)')->assertSuccessful();
        $this->assertSame(5, DB::table('lead_assignments')->where('lead_id', $a->id)->where('status', 'pending')->count());   // report only

        $this->artisan('leads:prune-stale-assignments', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, DB::table('lead_assignments')->where('lead_id', $a->id)->where('status', 'pending')->count());   // the newest stays
        $this->assertSame(4, DB::table('lead_assignments')->where('lead_id', $a->id)->where('status', 'dropped')->count());
        $this->assertSame('pending', DB::table('lead_assignments')->where('lead_id', $b->id)->whereNull('staff_id')->value('status'));   // its only row
        $this->assertSame('assigned', DB::table('lead_assignments')->where('lead_id', $b->id)->whereNotNull('staff_id')->value('status'));
    }
}
