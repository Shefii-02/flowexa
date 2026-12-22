<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Lead;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MergePhoneDuplicateContactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('contacts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('phone'); $t->string('name')->nullable(); $t->string('email')->nullable(); $t->string('wa_id')->nullable();
            $t->boolean('opted_in')->default(true); $t->timestamp('opted_out_at')->nullable(); $t->timestamp('last_message_at')->nullable(); $t->unsignedBigInteger('current_assignment_id')->nullable();
            $t->unsignedInteger('total_leads_count')->default(0); $t->json('custom_fields')->nullable(); $t->json('phone_aliases')->nullable(); $t->timestamps(); $t->softDeletes();
            $t->unique(['company_id', 'phone']);
        });
        Schema::create('contact_labels', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->nullable(); $t->timestamps(); });
        Schema::create('contact_label_pivot', function (Blueprint $t) { $t->unsignedBigInteger('contact_id'); $t->unsignedBigInteger('contact_label_id'); });
        Schema::create('leads', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->string('category')->nullable();
            $t->string('stage')->default('new'); $t->unsignedBigInteger('assigned_to')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('lead_events', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('event'); $t->json('payload')->nullable(); $t->timestamps();
        });
        Contact::unguard(); Lead::unguard(); Contact::forgetAliasMemo();
    }

    protected function tearDown(): void { Contact::reguard(); Lead::reguard(); parent::tearDown(); }

    public function test_spellings_of_one_number_merge_into_the_91_contact_and_leads_follow(): void
    {
        $a = Contact::create(['company_id' => 1, 'phone' => '9876543210']);
        $b = Contact::create(['company_id' => 1, 'phone' => '919876543210']);
        $c = Contact::create(['company_id' => 1, 'phone' => '+919876543210']);
        $other = Contact::create(['company_id' => 2, 'phone' => '9876543210']);   // another company: untouched in merge, renamed to 91…
        $l = Lead::create(['company_id' => 1, 'contact_id' => $a->id, 'assigned_to' => 7]);

        $this->artisan('contacts:merge-phone-duplicates', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(4, Contact::count());   // dry run changes nothing

        $this->artisan('contacts:merge-phone-duplicates')->assertSuccessful();

        $this->assertSame([$b->id, $other->id], Contact::orderBy('id')->pluck('id')->all());
        $this->assertSame($b->id, (int) Lead::find($l->id)->contact_id);      // the lead (and its staff) moved to the survivor
        $this->assertSame(7, (int) Lead::find($l->id)->assigned_to);
        $this->assertSame('919876543210', Contact::find($other->id)->phone);  // lone 10-digit number stored as 91…
        $this->assertSame($b->id, Contact::findByPhone(1, '9876543210')->id); // any spelling now finds the one contact
    }
}
