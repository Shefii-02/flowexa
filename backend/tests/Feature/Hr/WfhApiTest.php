<?php

namespace Tests\Feature\Hr;

use App\Models\Role;
use App\Models\User;
use App\Modules\Hr\Support\HrNotifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WfhApiTest extends TestCase
{
    private const B = '/api/v1/hr/wfh';
    private object $sent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-03-10 10:00'));
        (require database_path('migrations/2027_02_04_000002_create_hr_wfh_requests.php'))->up();
        Schema::create('hr_settings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedSmallInteger('wfh_days_per_month')->nullable(); $t->json('leave_request_notify_user_ids')->nullable(); $t->timestamps(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('start_date'); $t->date('end_date'); $t->string('status'); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->string('avatar')->nullable(); $t->unsignedBigInteger('company_id')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('staff_access_sections', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('section_key'); $t->boolean('is_main')->default(false); $t->timestamps(); });
        DB::table('hr_settings')->insert(['company_id' => 7, 'leave_request_notify_user_ids' => json_encode([50, 51]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->insert([['id' => 1, 'name' => 'Asha', 'company_id' => 7], ['id' => 2, 'name' => 'Ben', 'company_id' => 7], ['id' => 9, 'name' => 'Hema HR', 'company_id' => 7]]);
        $this->sent = new \stdClass(); $this->sent->list = [];
        $sent = $this->sent;
        app()->instance(HrNotifier::class, new class($sent) extends HrNotifier {
            public function __construct(private object $sent) {}
            public function notify(?array $userIds, string $type, string $title, string $body, array $data = []): void { $this->sent->list[] = [$userIds, $type, $title, $body]; }
        });
        $this->withoutMiddleware();
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function as(int $id, array $perms = [], string $role = 'staff'): void
    {
        $u = new User(); $u->forceFill(['id' => $id, 'company_id' => 7, 'name' => "U$id"]);
        $u->setRelation('role', new Role(['name' => $role, 'permissions' => $perms])); $u->setRelation('company', null);
        $this->actingAs($u);
    }

    public function test_staff_send_several_dates_in_one_request_and_the_approvers_are_told(): void
    {
        $this->as(1);
        $r = $this->postJson(self::B, ['dates' => ['2027-03-12', '2027-03-11', '2027-03-15'], 'reason' => 'Renovation'])->assertCreated();
        $this->assertSame('pending', $r->json('data.status'));
        $this->assertSame(['2027-03-11', '2027-03-12', '2027-03-15'], array_column($r->json('data.dates'), 'date'));
        $this->assertSame([50, 51], $this->sent->list[0][0]);
        $this->assertSame('hr_wfh_request', $this->sent->list[0][1]);
        $this->assertStringContainsString('U1', $this->sent->list[0][3]);
        $this->assertStringContainsString('3 days', $this->sent->list[0][3]);
    }

    public function test_a_request_over_the_monthly_limit_is_refused_with_the_reason(): void
    {
        DB::table('hr_settings')->update(['wfh_days_per_month' => 2]);
        $this->as(1);
        $this->postJson(self::B, ['dates' => ['2027-03-11', '2027-03-12', '2027-03-15']])->assertStatus(422)->assertJsonValidationErrors('dates');
        $this->assertSame([], $this->sent->list, 'nobody is notified about a request that was refused');
        $s = $this->getJson(self::B . '/summary?month=2027-03')->assertOk();
        $this->assertSame(['limit' => 2, 'used' => 0, 'remaining' => 2, 'month' => '2027-03'], $s->json('summary'));
    }

    public function test_the_summary_lists_my_days_so_the_calendar_can_mark_them(): void
    {
        $this->as(1);
        $this->postJson(self::B, ['dates' => ['2027-03-11']])->assertCreated();
        $this->as(2);
        $this->postJson(self::B, ['dates' => ['2027-03-12']])->assertCreated();
        $this->as(1);
        $days = $this->getJson(self::B . '/summary?month=2027-03')->json('days');
        $this->assertSame([['date' => '2027-03-11', 'status' => 'pending']], $days);
        $this->getJson(self::B . '/summary?month=bogus')->assertStatus(422);
    }

    public function test_you_see_your_own_requests_and_only_approvers_can_see_the_teams(): void
    {
        $this->as(1); $this->postJson(self::B, ['dates' => ['2027-03-11']]);
        $this->as(2); $this->postJson(self::B, ['dates' => ['2027-03-12']]);
        $this->as(2);
        $this->assertCount(1, $this->getJson(self::B)->json('data'));
        $this->assertCount(1, $this->getJson(self::B . '?scope=team')->json('data'), 'staff asking for the team list still get only their own');
        $this->as(9, ['hr.leave.approve']);
        $team = $this->getJson(self::B . '?scope=team')->json('data');
        $this->assertCount(2, $team);
        $this->assertSame('Asha', collect($team)->firstWhere('user_id', 1)['user']['name']);
        $this->assertCount(1, $this->getJson(self::B . '?scope=team&status=pending&user_id=2')->json('data'));
    }

    public function test_only_approvers_can_decide_and_the_requester_is_told(): void
    {
        $this->as(1);
        $id = $this->postJson(self::B, ['dates' => ['2027-03-11', '2027-03-12']])->json('data.id');
        $this->postJson(self::B . "/$id/review", ['decision' => 'approved'])->assertForbidden();
        $this->as(9, ['hr.leave.approve']);
        $r = $this->postJson(self::B . "/$id/review", ['decision' => 'approved', 'note' => 'Fine'])->assertOk();
        $this->assertSame('approved', $r->json('data.status'));
        $this->assertSame(['approved', 'approved'], array_column($r->json('data.dates'), 'status'));
        $last = end($this->sent->list);
        $this->assertSame([1], $last[0]);
        $this->assertSame('hr_wfh_reviewed', $last[1]);
        $this->postJson(self::B . "/$id/review", ['decision' => 'rejected'])->assertStatus(422);
    }

    public function test_decisions_must_be_approve_or_reject(): void
    {
        $this->as(1);
        $id = $this->postJson(self::B, ['dates' => ['2027-03-11']])->json('data.id');
        $this->as(9, ['hr.manage']);
        $this->postJson(self::B . "/$id/review", ['decision' => 'maybe'])->assertStatus(422);
    }

    public function test_you_can_cancel_your_own_request_but_not_someone_elses(): void
    {
        $this->as(1);
        $id = $this->postJson(self::B, ['dates' => ['2027-03-11']])->json('data.id');
        $this->as(2);
        $this->postJson(self::B . "/$id/cancel")->assertStatus(422);
        $this->as(1);
        $this->postJson(self::B . "/$id/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_a_request_from_another_company_is_not_found(): void
    {
        $this->as(1);
        $id = $this->postJson(self::B, ['dates' => ['2027-03-11']])->json('data.id');
        DB::table('hr_wfh_requests')->where('id', $id)->update(['company_id' => 99]);
        $this->as(9, ['hr.manage']);
        $this->postJson(self::B . "/$id/review", ['decision' => 'approved'])->assertNotFound();
        $this->as(1);
        $this->postJson(self::B . "/$id/cancel")->assertNotFound();
    }

    public function test_dates_are_required_and_must_be_a_list(): void
    {
        $this->as(1);
        $this->postJson(self::B, [])->assertStatus(422);
        $this->postJson(self::B, ['dates' => '2027-03-11'])->assertStatus(422);
        $this->postJson(self::B, ['dates' => ['2027-03-11'], 'reason' => str_repeat('x', 501)])->assertStatus(422);
    }
}
