<?php

namespace Tests\Feature\Hr;

use App\Modules\Hr\Support\WfhService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Work-from-home requests: several dates in one request, a monthly limit HR sets, an approver who accepts or rejects, and approved days that mean "home". */
class WfhServiceTest extends TestCase
{
    private const C = 7, U = 1;
    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::parse('2027-03-10');
        Carbon::setTestNow($this->today);
        (require database_path('migrations/2027_02_04_000002_create_hr_wfh_requests.php'))->up();
        Schema::create('hr_settings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedSmallInteger('wfh_days_per_month')->nullable(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('start_date'); $t->date('end_date'); $t->string('status'); });
        DB::table('hr_settings')->insert(['company_id' => self::C, 'wfh_days_per_month' => null]);
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function svc(): WfhService { return app(WfhService::class); }
    private function limit(?int $n): void { DB::table('hr_settings')->where('company_id', self::C)->update(['wfh_days_per_month' => $n]); }
    private function ask(array $dates, int $user = self::U, ?string $reason = null) { return $this->svc()->request(self::C, $user, $dates, $reason); }
    private function fails(callable $f, string $contains): void
    {
        try { $f(); $this->fail("expected a validation error containing “{$contains}”"); }
        catch (ValidationException $e) { $this->assertStringContainsString($contains, collect($e->errors())->flatten()->implode(' ')); }
    }

    // ── choosing dates ────────────────────────────────────────────────────────

    public function test_several_dates_go_in_one_request_sorted_and_without_repeats(): void
    {
        $r = $this->ask(['2027-03-16', '2027-03-12', '2027-03-12', '2027-03-11'], self::U, 'Plumber visit');
        $this->assertSame('pending', $r->status);
        $this->assertSame(['2027-03-11', '2027-03-12', '2027-03-16'], $r->dates->pluck('date')->map(fn ($d) => $d->toDateString())->all());
        $this->assertSame('Plumber visit', $r->reason);
    }

    public function test_today_is_allowed_but_a_past_date_is_not(): void
    {
        $this->assertSame(1, $this->ask(['2027-03-10'])->dates->count());
        $this->fails(fn () => $this->ask(['2027-03-09']), 'past');
    }

    public function test_no_dates_a_bad_date_and_too_many_dates_are_refused(): void
    {
        $this->fails(fn () => $this->ask([]), 'Choose at least one date');
        $this->fails(fn () => $this->ask(['not-a-date']), 'valid date');
        $this->fails(fn () => $this->ask(array_map(fn ($i) => Carbon::parse('2027-03-10')->addDays($i)->toDateString(), range(0, 63))), 'at most');
    }

    // ── the monthly limit ─────────────────────────────────────────────────────

    public function test_no_limit_means_any_number_of_days(): void
    {
        $this->limit(null);
        $this->assertSame(20, $this->ask(array_map(fn ($i) => Carbon::parse('2027-03-11')->addDays($i)->toDateString(), range(0, 19)))->dates->count());
    }

    public function test_the_monthly_limit_counts_waiting_and_approved_days_and_says_how_many_are_left(): void
    {
        $this->limit(3);
        $this->ask(['2027-03-11', '2027-03-12']);
        $this->fails(fn () => $this->ask(['2027-03-15', '2027-03-16']), '1 day left');
        $this->assertSame(1, $this->ask(['2027-03-15'])->dates->count(), 'exactly the last day is fine');
        $this->assertSame(['limit' => 3, 'used' => 3, 'remaining' => 0, 'month' => '2027-03'], $this->svc()->summary(self::C, self::U, '2027-03'));
    }

    public function test_a_limit_of_zero_means_work_from_home_is_not_offered(): void
    {
        $this->limit(0);
        $this->fails(fn () => $this->ask(['2027-03-11']), 'not allowed');
    }

    public function test_dates_are_counted_in_the_month_they_fall_in(): void
    {
        $this->limit(2);
        $this->assertSame(4, $this->ask(['2027-03-30', '2027-03-31', '2027-04-01', '2027-04-02'])->dates->count());
        $this->fails(fn () => $this->ask(['2027-04-05']), 'April 2027');
    }

    public function test_the_limit_is_per_person(): void
    {
        $this->limit(1);
        $this->ask(['2027-03-11'], 1);
        $this->assertSame(1, $this->ask(['2027-03-11'], 2)->dates->count());
    }

    public function test_rejected_and_cancelled_days_give_the_quota_back(): void
    {
        $this->limit(1);
        $r = $this->ask(['2027-03-11']);
        $this->svc()->review($r, 'rejected', 'busy week', 99);
        $this->assertSame(0, $this->svc()->summary(self::C, self::U, '2027-03')['used']);
        $again = $this->ask(['2027-03-11']);
        $this->svc()->cancel($again, self::U);
        $this->assertSame(1, $this->ask(['2027-03-12'])->dates->count());
    }

    // ── clashes ───────────────────────────────────────────────────────────────

    public function test_a_day_already_requested_or_approved_cannot_be_requested_again(): void
    {
        $this->ask(['2027-03-11']);
        $this->fails(fn () => $this->ask(['2027-03-11', '2027-03-12']), '11 Mar');
    }

    public function test_a_day_of_leave_cannot_also_be_work_from_home(): void
    {
        DB::table('hr_leave_requests')->insert(['company_id' => self::C, 'user_id' => self::U, 'start_date' => '2027-03-15', 'end_date' => '2027-03-17', 'status' => 'approved']);
        $this->fails(fn () => $this->ask(['2027-03-16']), 'leave');
        DB::table('hr_leave_requests')->insert(['company_id' => self::C, 'user_id' => self::U, 'start_date' => '2027-03-20', 'end_date' => '2027-03-20', 'status' => 'rejected']);
        $this->assertSame(1, $this->ask(['2027-03-20'])->dates->count(), 'a rejected leave does not block');
    }

    // ── the decision ──────────────────────────────────────────────────────────

    public function test_approving_makes_every_date_an_approved_home_day(): void
    {
        $r = $this->ask(['2027-03-11', '2027-03-12']);
        $r = $this->svc()->review($r, 'approved', 'ok', 99);
        $this->assertSame(['approved', 99, 'ok'], [$r->status, $r->reviewed_by, $r->review_note]);
        $this->assertTrue($this->svc()->isApprovedDay(self::C, self::U, Carbon::parse('2027-03-12')));
        $this->assertFalse($this->svc()->isApprovedDay(self::C, self::U, Carbon::parse('2027-03-13')));
        $this->assertFalse($this->svc()->isApprovedDay(self::C, 2, Carbon::parse('2027-03-12')), 'someone else');
    }

    public function test_a_waiting_or_rejected_day_is_not_a_home_day(): void
    {
        $this->ask(['2027-03-11']);
        $this->assertFalse($this->svc()->isApprovedDay(self::C, self::U, Carbon::parse('2027-03-11')));
        $r = $this->ask(['2027-03-12']);
        $this->svc()->review($r, 'rejected', null, 99);
        $this->assertFalse($this->svc()->isApprovedDay(self::C, self::U, Carbon::parse('2027-03-12')));
    }

    public function test_a_decision_is_made_once(): void
    {
        $r = $this->ask(['2027-03-11']);
        $this->svc()->review($r, 'rejected', null, 99);
        $this->fails(fn () => $this->svc()->review($r->fresh(), 'approved', null, 99), 'already rejected');
    }

    public function test_approval_cannot_push_a_month_over_the_limit_hr_has_since_lowered(): void
    {
        $this->limit(3);
        $r = $this->ask(['2027-03-11', '2027-03-12', '2027-03-15']);
        $this->limit(2);   // HR lowers it while the request waits
        $this->fails(fn () => $this->svc()->review($r, 'approved', null, 99), 'limit');
        $this->assertSame('pending', $r->fresh()->status);
        $this->svc()->review($r->fresh(), 'rejected', 'limit is now 2', 99);   // rejecting is always possible
    }

    // ── what an approved day means for clock-in ───────────────────────────────

    public function test_an_approved_day_makes_the_work_mode_home_unless_the_person_says_otherwise(): void
    {
        $day = Carbon::parse('2027-03-12');
        $this->svc()->review($this->ask(['2027-03-12']), 'approved', null, 99);
        $mode = fn (?string $requested, ?string $existing, string $profile) => $this->svc()->workMode(self::C, self::U, $day, $requested, $existing, $profile);
        $this->assertSame('wfh', $mode(null, null, 'wfo'), 'an approved home day defaults to home');
        $this->assertSame('wfo', $mode('wfo', null, 'wfo'), 'choosing the office on that day is allowed');
        $this->assertSame('wfo', $mode(null, 'wfo', 'wfo'), 'a day already started keeps its mode');
        $this->assertSame('wfh', $mode(null, null, 'wfh'));
    }

    public function test_an_ordinary_day_keeps_the_persons_usual_work_mode(): void
    {
        $this->svc()->review($this->ask(['2027-03-12']), 'approved', null, 99);
        $this->assertSame('wfo', $this->svc()->workMode(self::C, self::U, Carbon::parse('2027-03-13'), null, null, 'wfo'));
        $this->ask(['2027-03-15']);   // waiting, not approved yet
        $this->assertSame('wfo', $this->svc()->workMode(self::C, self::U, Carbon::parse('2027-03-15'), null, null, 'wfo'));
    }

    // ── cancelling ────────────────────────────────────────────────────────────

    public function test_you_can_cancel_your_own_waiting_or_future_approved_request(): void
    {
        $a = $this->ask(['2027-03-11']);
        $this->assertSame('cancelled', $this->svc()->cancel($a, self::U)->status);
        $b = $this->svc()->review($this->ask(['2027-03-15']), 'approved', null, 99);
        $this->assertSame('cancelled', $this->svc()->cancel($b, self::U)->status);
        $this->assertFalse($this->svc()->isApprovedDay(self::C, self::U, Carbon::parse('2027-03-15')));
    }

    public function test_a_request_that_has_started_or_is_someone_elses_cannot_be_cancelled(): void
    {
        $started = $this->svc()->review($this->ask(['2027-03-10', '2027-03-12']), 'approved', null, 99);
        $this->fails(fn () => $this->svc()->cancel($started, self::U), 'started');
        $other = $this->ask(['2027-03-18'], 2);
        $this->fails(fn () => $this->svc()->cancel($other, self::U), 'your own');
    }
}
