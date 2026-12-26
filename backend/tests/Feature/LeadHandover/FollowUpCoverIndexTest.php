<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use App\Modules\Lead\Http\Controllers\FollowUpCoverController;
use App\Modules\Lead\Services\LeadHandoverService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FollowUpCoverIndexTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('hr_attendance', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('work_date'); $t->dateTime('clock_in_at')->nullable(); $t->timestamps(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('start_date'); $t->date('end_date'); $t->boolean('half_day')->default(false); $t->string('status')->default('approved'); $t->timestamps(); });
        $this->withoutMiddleware();
        $this->app->bind(FollowUpCoverController::class, fn () => new class extends FollowUpCoverController { protected function canOpenLeads(int $userId): bool { return true; } });
        $u = new User(); $u->forceFill(['id' => self::D, 'company_id' => self::CO]); $this->actingAs($u);
        DB::table('hr_attendance')->insert(['company_id' => self::CO, 'user_id' => self::C, 'work_date' => today()->toDateString(), 'clock_in_at' => now(), 'created_at' => now(), 'updated_at' => now()]);   // C is in
        DB::table('hr_leave_requests')->insert(['company_id' => self::CO, 'user_id' => self::B, 'start_date' => today()->toDateString(), 'end_date' => today()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);   // B is on leave
    }

    public function test_staff_who_have_not_clocked_in_and_staff_on_leave_are_listed_with_todays_follow_ups(): void
    {
        $la = $this->lead(self::A); $lb = $this->lead(self::B); $lc = $this->lead(self::C);
        foreach ([[$la, self::A], [$lb, self::B], [$lc, self::C]] as [$l, $o]) { $this->task($l, $o)->update(['due_at' => now()->setTime(23, 0)]); }
        $r = $this->getJson('/api/v1/leads/follow-up-cover?date=' . today()->toDateString() . '&from_time=')->assertOk();
        $absent = collect($r->json('absent'))->keyBy('user_id');
        $this->assertEqualsCanonicalizing([self::A, self::B], $absent->keys()->all());                     // C is clocked in: not listed
        $this->assertFalse($absent[self::A]['on_leave']);
        $this->assertTrue($absent[self::B]['on_leave']);
        $this->assertSame([self::C], collect($r->json('present'))->pluck('id')->all());                    // only C can take over
    }

    public function test_already_switched_leads_stay_listed_under_the_absent_person_with_their_cover_and_can_be_recalled(): void
    {
        $lead = $this->lead(self::A); $this->task($lead, self::A)->update(['due_at' => now()->setTime(23, 0)]);
        $h = app(LeadHandoverService::class)->temporary($lead, self::C, now()->addDays(2), 'staff_absent', null, self::D);
        $r = $this->getJson('/api/v1/leads/follow-up-cover?date=' . today()->toDateString())->assertOk();
        $this->assertSame([], collect($r->json('absent'))->pluck('user_id')->all());                       // nothing left to switch for A…
        $sw = collect($r->json('switched'))->keyBy('user_id');
        $this->assertSame([self::A], $sw->keys()->all());                                                  // …but the switched lead is still shown under A
        $this->assertSame([$h->id], collect($sw[self::A]['covers'])->pluck('id')->all());
        $this->assertSame(self::C, $sw[self::A]['covers'][0]['to']['id']);
        $this->assertFalse($sw[self::A]['on_leave']);
        $this->postJson("/api/v1/leads/handovers/{$h->id}/recall")->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/leads/follow-up-cover?date=' . today()->toDateString())->json('switched'));
    }

    public function test_a_cover_for_someone_who_is_present_is_not_listed_and_leave_is_labelled(): void
    {
        $present = $this->lead(self::C); $leave = $this->lead(self::B);
        $svc = app(LeadHandoverService::class);
        $svc->temporary($present, self::A, now()->addDays(2), 'workload', null, self::D);                 // C is in today: not an absence cover
        $svc->temporary($leave, self::A, now()->addDays(2), 'staff_on_leave', null, self::D);
        $sw = collect($this->getJson('/api/v1/leads/follow-up-cover?date=' . today()->toDateString())->json('switched'));
        $this->assertSame([self::B], $sw->pluck('user_id')->all());
        $this->assertTrue($sw[0]['on_leave']);
    }
}
