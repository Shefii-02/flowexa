<?php

namespace Tests\Feature\LeadHandover;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use App\Services\LeadAssignment\LeadAssignmentEngine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A customer whose earlier lead was marked Lost comes back: the same staff member, no rules asked. */
class ReturningCustomerTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('users', function (Blueprint $t) { $t->unsignedBigInteger('role_id')->nullable(); $t->json('extra_permissions')->nullable(); });
        (require base_path('database/migrations/2026_10_23_000001_create_staff_access_sections.php'))->up();
        DB::table('users')->update(['extra_permissions' => json_encode(['leads.view'])]);
        Schema::table('contacts', fn (Blueprint $t) => $t->softDeletes());
    }

    private function prev(string $stage, int $owner = self::A): array
    {
        $cid = DB::table('contacts')->insertGetId(['company_id' => self::CO, 'name' => 'Ravi', 'phone' => '9000000001', 'created_at' => now(), 'updated_at' => now()]);
        $old = $this->lead($owner, $stage); $old->forceFill(['contact_id' => $cid])->save();
        $new = $this->lead(self::C, 'new'); $new->forceFill(['contact_id' => $cid, 'assigned_to' => null])->save();   // the new lead has no owner yet
        return [Contact::find($cid), $new, Company::find(self::CO)];
    }

    public function test_a_returning_customer_whose_earlier_lead_was_lost_gets_the_same_staff_member(): void
    {
        [$contact, $new, $co] = $this->prev('lost');
        $this->assertSame(self::A, app(LeadAssignmentEngine::class)->returningStaffFor($co, $contact, $new)?->id);
    }

    public function test_it_only_applies_to_a_lost_lead_to_an_active_person_and_when_the_company_has_it_on(): void
    {
        $engine = app(LeadAssignmentEngine::class);
        [$c1, $n1, $co] = $this->prev('follow_up');                                                       // earlier lead still open → the normal rules decide
        $this->assertNull($engine->returningStaffFor($co, $c1, $n1));

        [$c2, $n2] = $this->prev('lost', self::B);
        DB::table('users')->where('id', self::B)->update(['is_active' => false]);                          // the person has left
        $this->assertNull($engine->returningStaffFor($co, $c2, $n2));

        DB::table('users')->where('id', self::B)->update(['is_active' => true]);
        DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => ['lost_returns_to_same_staff' => false]])]);
        $this->assertNull($engine->returningStaffFor($co, $c2, $n2));                                       // switched off in Leads Settings
    }

    public function test_only_the_last_lead_counts_an_older_lost_lead_behind_a_later_enrolled_one_does_not(): void
    {
        [$contact, $new, $co] = $this->prev('lost');                                                         // earlier: lost with Staff A
        $enrolled = $this->lead(self::B, 'enrolled'); $enrolled->forceFill(['contact_id' => $contact->id])->save();   // later: converted by Staff B
        $this->assertNull(app(LeadAssignmentEngine::class)->returningStaffFor($co, $contact, $new));         // the last lead was not lost → normal rules
        $lostAgain = $this->lead(self::D, 'lost'); $lostAgain->forceFill(['contact_id' => $contact->id])->save();   // then lost again with Staff D
        $this->assertSame(self::D, app(LeadAssignmentEngine::class)->returningStaffFor($co, $contact, $new)?->id);   // the LAST lead's staff, not the first
    }
}
