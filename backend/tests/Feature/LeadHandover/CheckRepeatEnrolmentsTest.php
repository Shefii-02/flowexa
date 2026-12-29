<?php

namespace Tests\Feature\LeadHandover;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** leads:check-repeat-enrolments — one enrolment per customer per product; open repeats fold into it, a second enrolment is reported. */
class CheckRepeatEnrolmentsTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('leads', function (Blueprint $t) { $t->string('source')->nullable(); $t->string('origin_label')->nullable(); $t->unsignedBigInteger('listing_id')->nullable(); $t->decimal('sale_value', 12, 2)->nullable(); $t->string('delete_reason')->nullable(); $t->timestamp('verified_at')->nullable(); $t->timestamp('verification_rejected_at')->nullable(); });
        Schema::table('lead_activities', function (Blueprint $t) { $t->string('kind')->default('note'); $t->string('direction')->default('outgoing'); $t->boolean('is_first_contact')->default(false); });
        Schema::table('crm_tasks', fn (Blueprint $t) => $t->dateTime('cancelled_at')->nullable()->after('id') && $t->string('cancel_reason')->nullable());
        Schema::create('listings', function (Blueprint $t) { $t->id(); $t->string('title'); });
        DB::table('listings')->insert(['id' => 5, 'title' => 'Full-stack course']);
    }

    private function mk(int $contact, string $stage, string $source, ?int $item = 5, array $extra = [])
    {
        $l = $this->lead(self::A, $stage); $l->forceFill(['contact_id' => $contact, 'source' => $source, 'listing_id' => $item] + $extra)->save();
        return $l;
    }

    public function test_it_reports_then_folds_only_the_open_repeat_and_reports_a_second_enrolment(): void
    {
        $enrolled = $this->mk(7, 'enrolled', 'wa_chat'); $second = $this->mk(7, 'enrolled', 'manual'); $open = $this->mk(7, 'follow_up', 'website');
        $task = $this->task($open, self::A);
        DB::table('lead_activities')->insert(['company_id' => self::CO, 'lead_id' => $open->id, 'user_id' => self::A, 'notes' => 'called', 'happened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $other = $this->mk(8, 'follow_up', 'website', 6);                                              // another product, nothing enrolled: untouched

        $this->artisan('leads:check-repeat-enrolments')->expectsOutputToContain('1 open repeat(s) would be folded')->assertSuccessful();
        $this->assertNull($open->fresh()->deleted_at);                                                  // report only

        $this->artisan('leads:check-repeat-enrolments', ['--fix' => true])->expectsOutputToContain('1 second enrolment(s) for a person to decide')->assertSuccessful();
        $this->assertNotNull(\App\Models\Lead::withTrashed()->find($open->id)->deleted_at);
        $this->assertNull($enrolled->fresh()->deleted_at);
        $this->assertNull($second->fresh()->deleted_at);                                                // money: never auto-merged
        $this->assertNull($other->fresh()->deleted_at);
        $this->assertSame('cancelled', $task->fresh()->status);                                         // nothing left to follow up
        $this->assertSame($enrolled->id, (int) DB::table('lead_activities')->where('notes', 'called')->value('lead_id'));   // history moved to the enrolled lead
        $note = DB::table('lead_activities')->where('lead_id', $enrolled->id)->where('notes', 'like', '%New request%')->value('notes');
        $this->assertStringContainsString('website', $note);                                            // its source is on the enrolled lead's activities
    }
}
