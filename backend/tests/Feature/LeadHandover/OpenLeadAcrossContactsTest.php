<?php

namespace Tests\Feature\LeadHandover;

use App\Services\OpenLeadResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One customer = one number, however many contact rows hold it: an open lead on any of them stops a second lead being created. */
class OpenLeadAcrossContactsTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('contacts', function (Blueprint $t) { $t->softDeletes(); $t->string('wa_id')->nullable(); });
    }

    private function contact(string $phone, ?string $waId = null): int
    {
        return (int) DB::table('contacts')->insertGetId(['company_id' => self::CO, 'phone' => $phone, 'wa_id' => $waId, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function leadOn(int $contact, string $stage = 'new')
    {
        $l = $this->lead(self::A, $stage); $l->forceFill(['contact_id' => $contact])->save();

        return $l;
    }

    public function test_a_lead_on_the_other_contact_row_of_the_same_number_counts_as_open(): void
    {
        $a = $this->contact('918590920592'); $b = $this->contact('+91 8590920592');
        $marketing = $this->leadOn($a);

        $this->assertSame($marketing->id, OpenLeadResolver::open(self::CO, $b)?->id);                    // asked from the OTHER row: still found
        [$lead, $created] = OpenLeadResolver::createOnce(self::CO, $b, fn () => $this->leadOn($b));     // the WhatsApp message arrives on that row
        $this->assertFalse($created);
        $this->assertSame($marketing->id, $lead->id);
        $this->assertSame(1, \App\Models\Lead::where('company_id', self::CO)->whereIn('contact_id', [$a, $b])->count());
    }

    public function test_a_finished_lead_or_another_number_does_not_block_a_new_one(): void
    {
        $a = $this->contact('918590920592'); $b = $this->contact('09 8590920592'); $other = $this->contact('919000000001');
        $this->leadOn($a, 'lost');
        $this->leadOn($other);

        $this->assertNull(OpenLeadResolver::open(self::CO, $b));                                         // lost: a new enquiry may open a lead
        [, $created] = OpenLeadResolver::createOnce(self::CO, $b, fn () => $this->leadOn($b));
        $this->assertTrue($created);
    }

    public function test_the_manual_and_api_create_path_also_sees_the_other_contact_row(): void
    {
        $a = $this->contact('918590920592'); $b = $this->contact('8590920592');
        $first = $this->leadOn($a);

        $found = app(\App\Modules\Lead\Repositories\LeadRepository::class)->findOpenForItem($b, self::CO, null);
        $this->assertSame($first->id, $found?->id);
    }
}
