<?php

namespace Tests\Feature\LeadHandover;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** leads:merge-duplicates — a customer's several open leads for the same product become one, with every source kept on it. */
class MergeDuplicateLeadsTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('leads', function (Blueprint $t) { $t->string('source')->nullable(); $t->string('category')->nullable(); $t->text('notes')->nullable(); $t->string('origin_label')->nullable(); $t->unsignedBigInteger('listing_id')->nullable(); $t->decimal('sale_value', 12, 2)->nullable(); $t->string('delete_reason')->nullable(); $t->unsignedBigInteger('deleted_by')->nullable(); });
        Schema::table('lead_activities', function (Blueprint $t) { $t->string('kind')->default('note'); $t->string('direction')->default('outgoing'); $t->boolean('is_first_contact')->default(false); });
        Schema::table('crm_tasks', fn (Blueprint $t) => $t->dateTime('cancelled_at')->nullable());
        Schema::table('contacts', function (Blueprint $t) { $t->softDeletes(); $t->string('wa_id')->nullable(); });
    }

    protected function tearDown(): void
    {
        $f = new \ReflectionProperty(\App\Models\Lead::class, 'linksTable'); $f->setAccessible(true); $f->setValue(null, null);   // never leave a cached "the links table exists" for the next test
        parent::tearDown();
    }

    private function mk(int $contact, string $source, int $owner = self::A, string $stage = 'follow_up', array $extra = [])
    {
        $l = $this->lead($owner, $stage); $l->forceFill(['contact_id' => $contact, 'source' => $source] + $extra)->save();
        return $l;
    }

    public function test_dry_run_lists_then_it_folds_the_extra_open_lead_into_the_kept_one(): void
    {
        $kept = $this->mk(7, 'wa_chat'); $dup = $this->mk(7, 'website');
        $closed = $this->mk(7, 'manual', self::A, 'enrolled');                                            // history: untouched
        $task = $this->task($dup, self::A);
        DB::table('lead_activities')->insert(['company_id' => self::CO, 'lead_id' => $dup->id, 'user_id' => self::A, 'notes' => 'called', 'happened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lead_activities')->insert(['company_id' => self::CO, 'lead_id' => $kept->id, 'user_id' => self::A, 'notes' => 'hello', 'happened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('leads:merge-duplicates', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($dup->fresh()->deleted_at);                                                    // dry run lists, changes nothing

        $this->artisan('leads:merge-duplicates')->assertSuccessful();
        $this->assertNotNull(\App\Models\Lead::withTrashed()->find($dup->id)->deleted_at);
        $this->assertSame("Merged into lead #{$kept->id}", \App\Models\Lead::withTrashed()->find($dup->id)->delete_reason);
        $this->assertNull($kept->fresh()->deleted_at);
        $this->assertNull($closed->fresh()->deleted_at);
        $this->assertSame($kept->id, (int) $task->fresh()->lead_id);                                     // follow-ups moved
        $this->assertSame(2, DB::table('lead_activities')->where('lead_id', $kept->id)->where('notes', 'not like', '%New request%')->count());   // activities moved
        $note = DB::table('lead_activities')->where('lead_id', $kept->id)->where('notes', 'like', '%New request%')->value('notes');
        $this->assertStringContainsString('website', $note);                                              // the other source is kept on its activity table
        $this->assertStringContainsString('first came in via wa chat', $note);
    }

    public function test_a_lead_with_a_sale_is_not_merged_and_the_product_does_not_matter(): void
    {
        $kept = $this->mk(8, 'wa_chat'); $sold = $this->mk(8, 'manual', self::A, 'follow_up', ['sale_value' => 5000]);
        $a = $this->mk(9, 'wa_chat', self::A, 'follow_up', ['listing_id' => 1]); $b = $this->mk(9, 'website', self::A, 'follow_up', ['listing_id' => 2]);   // another product: still one open lead
        $this->artisan('leads:merge-duplicates')->assertSuccessful();
        $this->assertNull($sold->fresh()->deleted_at);
        $this->assertNull($a->fresh()->deleted_at);
        $this->assertNotNull(\App\Models\Lead::withTrashed()->find($b->id)->deleted_at);                 // another product does not keep a second open lead
    }

    /** The same number saved as two contact rows (older data): a lead on each is still one customer. */
    private function contactRow(string $phone): int
    {
        return (int) DB::table('contacts')->insertGetId(['company_id' => self::CO, 'phone' => $phone, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_customer_saved_as_two_contact_rows_under_different_spellings_is_one_customer(): void
    {
        $a = $this->contactRow('918590920592'); $b = $this->contactRow('+91 8590920592'); $other = $this->contactRow('919000000001');
        $kept = $this->mk($a, 'manual', self::A, 'follow_up', ['origin_label' => 'Marketing']);
        $dup  = $this->mk($b, 'wa_chat', self::A, 'follow_up');
        $stranger = $this->mk($other, 'wa_chat', self::A, 'follow_up');

        $this->artisan('leads:merge-duplicates', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($dup->fresh()->deleted_at);

        $this->artisan('leads:merge-duplicates')->assertSuccessful();
        $this->assertNull($kept->fresh()->deleted_at);                                                                   // the older lead stays
        $this->assertNotNull(\App\Models\Lead::withTrashed()->find($dup->id)->deleted_at);                               // the other source folds in
        $this->assertNull($stranger->fresh()->deleted_at);                                                                // a different number is a different customer
        $note = DB::table('lead_activities')->where('lead_id', $kept->id)->where('notes', 'like', '%New request%')->value('notes');
        $this->assertStringContainsString('wa chat', $note);                                                             // its source is kept on the lead
    }

    public function test_the_categories_of_the_folded_lead_go_onto_the_kept_one(): void
    {
        Schema::create('lead_category_links', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id'); $t->string('name'); $t->timestamps(); });
        $f = new \ReflectionProperty(\App\Models\Lead::class, 'linksTable'); $f->setAccessible(true); $f->setValue(null, null);   // the table exists now: forget the cached "no"
        $c = $this->contactRow('919111111111');
        $kept = $this->mk($c, 'manual', self::A, 'new', ['category' => 'Admission']);
        $dup  = $this->mk($c, 'website', self::A, 'new', ['category' => 'Fees']);

        $this->artisan('leads:merge-duplicates')->assertSuccessful();

        $this->assertNull($kept->fresh()->deleted_at);
        $this->assertNotNull(\App\Models\Lead::withTrashed()->find($dup->id)->deleted_at);                               // another category does not keep a second open lead
        $this->assertEqualsCanonicalizing(['Admission', 'Fees'], $kept->fresh()->categoryNames());
    }
}
