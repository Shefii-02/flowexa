<?php

namespace Tests\Feature\LeadHandover;

use App\Services\OpenLeadResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A repeat request from the same customer — through another channel — is kept on the lead they already have. */
class RepeatEnquiryTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('leads', fn (Blueprint $t) => $t->string('source')->nullable());
        Schema::table('lead_activities', function (Blueprint $t) { $t->string('kind')->default('note'); $t->string('direction')->default('outgoing'); $t->boolean('is_first_contact')->default(false); });
    }

    public function test_another_channel_is_recorded_on_the_timeline_and_in_the_activity_table_once(): void
    {
        $lead = $this->lead(self::A); $lead->forceFill(['source' => 'wa_chat'])->save();
        DB::table('lead_activities')->insert(['company_id' => self::CO, 'lead_id' => $lead->id, 'user_id' => self::A, 'notes' => 'called', 'happened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        OpenLeadResolver::noteRepeat($lead->fresh(), 'website', ['origin' => 'Contact form']);
        OpenLeadResolver::noteRepeat($lead->fresh(), 'website', ['origin' => 'Contact form']);   // the same request again within minutes: once

        $this->assertSame(1, DB::table('lead_events')->where('lead_id', $lead->id)->where('event', 'repeat_enquiry')->count());
        $note = DB::table('lead_activities')->where('lead_id', $lead->id)->where('notes', 'like', '%New request%')->value('notes');
        $this->assertStringContainsString('website (Contact form)', $note);
        $this->assertStringContainsString('first came in via wa chat', $note);
        OpenLeadResolver::noteRepeat($lead->fresh(), 'meta_ads', ['campaign' => 'Diwali']);      // a different channel is a new entry
        $this->assertSame(2, DB::table('lead_events')->where('lead_id', $lead->id)->where('event', 'repeat_enquiry')->count());
    }

    public function test_an_untouched_new_lead_still_counts_as_untouched(): void
    {
        $lead = $this->lead(self::A, 'new'); $lead->forceFill(['source' => 'wa_chat'])->save();
        OpenLeadResolver::noteRepeat($lead->fresh(), 'website');
        $this->assertSame(1, DB::table('lead_events')->where('lead_id', $lead->id)->where('event', 'repeat_enquiry')->count());   // the timeline has it
        $this->assertSame(0, DB::table('lead_activities')->where('lead_id', $lead->id)->count());                                    // the activity table stays empty: no "touched" flip
    }
}
