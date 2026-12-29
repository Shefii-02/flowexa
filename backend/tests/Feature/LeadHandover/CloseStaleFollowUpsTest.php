<?php

namespace Tests\Feature\LeadHandover;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** leads:close-stale-followups — enrolled / lost leads (and company-defined won / lost stages) keep no open follow-ups. */
class CloseStaleFollowUpsTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('crm_tasks', function (Blueprint $t) { $t->dateTime('cancelled_at')->nullable(); $t->string('cancel_reason')->nullable(); });
        Schema::create('calendar_events', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->string('type')->default('followup'); $t->string('status')->default('scheduled'); $t->timestamps(); });
        DB::table('lead_stages')->insert(['company_id' => self::CO, 'key' => 'admitted', 'label' => 'Admitted', 'type' => 'won', 'sort' => 9, 'is_default' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_it_cross_checks_then_cancels_follow_ups_of_closed_leads_only(): void
    {
        $enrolled = $this->lead(self::A, 'enrolled'); $custom = $this->lead(self::A, 'admitted'); $open = $this->lead(self::A, 'follow_up');
        $t1 = $this->task($enrolled, self::A); $t2 = $this->task($custom, self::B); $t3 = $this->task($open, self::A);
        DB::table('calendar_events')->insert(['company_id' => self::CO, 'lead_id' => $enrolled->id, 'type' => 'callback', 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('leads:close-stale-followups', ['--dry-run' => true])->expectsOutputToContain('2 open')->assertSuccessful();
        $this->assertSame('open', $t1->fresh()->status);                                              // dry run changes nothing

        $this->artisan('leads:close-stale-followups')->assertSuccessful();
        $this->assertSame('cancelled', $t1->fresh()->status);                                         // enrolled
        $this->assertSame('cancelled', $t2->fresh()->status);                                         // the company's own won stage
        $this->assertSame('open', $t3->fresh()->status);                                              // a live lead keeps its follow-up
        $this->assertSame('cancelled', DB::table('calendar_events')->value('status'));
        $this->assertSame('Lead closed', DB::table('crm_tasks')->where('id', $t1->id)->value('cancel_reason'));
    }
}
