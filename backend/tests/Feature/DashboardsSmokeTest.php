<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanySetupService;
use Database\Seeders\PermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * End-to-end check of the Sales, HR and Marketing dashboards against a REAL migrated MySQL schema, as the different kinds of people who open them.
 * Needs a scratch database (never the live one):   DASHBOARD_SMOKE_DB=teamzo_dashtest php artisan test --filter=DashboardsSmokeTest
 * Everything runs inside a transaction that is rolled back.
 */
class DashboardsSmokeTest extends TestCase
{
    private Company $co;
    private array $u = [];
    private int $phoneSeq = 0;   // unique, deterministic contact phone numbers

    protected function setUp(): void
    {
        parent::setUp();
        $db = env('DASHBOARD_SMOKE_DB');
        if (!$db) { $this->markTestSkipped('Set DASHBOARD_SMOKE_DB to a migrated scratch database to run the dashboard smoke test.'); }
        config(['database.default' => 'mysql', 'database.connections.mysql.database' => $db, 'database.connections.mysql.strict' => false, 'database.connections.mysql.modes' => ['NO_ENGINE_SUBSTITUTION']]);
        DB::purge('mysql');
        DB::beginTransaction();
        try { $this->seedWorld(); } catch (\Throwable $e) { file_put_contents('/tmp/smoke_trace.txt', get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString()); throw $e; }
    }

    protected function tearDown(): void
    {
        if (env('DASHBOARD_SMOKE_DB')) { DB::rollBack(); }
        parent::tearDown();
    }

    // ── world ──────────────────────────────────────────────────────────────
    private function user(string $key, string $name, ?string $role, array $sections = [], array $extra = []): User
    {
        $r = $role ? Role::where('company_id', $this->co->id)->where('name', $role)->firstOrFail() : null;
        $u = User::create(['company_id' => $this->co->id, 'role_id' => $r?->id, 'name' => $name, 'email' => "$key@scratch.test", 'password' => bcrypt('x'), 'is_active' => true, 'joined_on' => '2025-01-10'] + $extra);
        foreach ($sections as $i => $s) { DB::table('staff_access_sections')->insert(['company_id' => $this->co->id, 'user_id' => $u->id, 'section_key' => $s, 'is_main' => $i === 0, 'created_at' => now(), 'updated_at' => now()]); }
        DB::table('hr_staff_profiles')->insert(['company_id' => $this->co->id, 'user_id' => $u->id, 'duty_start' => '09:00:00', 'duty_end' => '18:00:00', 'weekly_off' => json_encode([0]), 'monthly_salary' => 30000, 'is_active' => true, 'pf_applicable' => $key === 'rahul', 'created_at' => now(), 'updated_at' => now()]);
        return $this->u[$key] = $u;
    }

    private function seedWorld(): void
    {
        \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => PermissionsSeeder::class, '--force' => true]);
        $this->co = Company::create(['name' => 'Scratch Co', 'slug' => 'scratch-co-' . uniqid(), 'email' => 'owner@scratch.test', 'status' => 'active']);
        app(CompanySetupService::class)->setup($this->co);
        Role::create(['company_id' => $this->co->id, 'name' => 'owner', 'label' => 'Owner', 'permissions' => [], 'is_active' => true, 'is_system' => true]);

        $this->user('owner', 'test', 'owner', ['company_admin']);
        $this->user('fathima', 'Fathima', 'Manager', ['hr']);                  // HR manager
        $this->user('vishnu', 'Vishnu', 'Support Agent', []);                  // ordinary staff: only his own HR record
        $this->user('rahul', 'Rahul', 'Sales Agent', ['sales', 'marketing']);  // a sales role with the Marketing view switched on
        $this->user('meera', 'Meera', 'Marketing Executive', ['marketing']);

        $team = Role::create(['company_id' => $this->co->id, 'name' => 'hr_team_lead', 'label' => 'HR Team Lead', 'permissions' => ['hr.manage'], 'is_active' => true, 'hr_scope' => 'team', 'access_main' => 'hr']);
        $this->user('lead', 'Lead', 'hr_team_lead', [], ['accessible_user_ids' => [$this->u['vishnu']->id]]);

        // leads: Rahul owns 9 (3 won ₹10k each); others own 72 (6 won ₹20k)
        $contact = fn ($i) => DB::table('contacts')->insertGetId(['company_id' => $this->co->id, 'phone' => '9199' . str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'name' => "C$i", 'created_at' => now(), 'updated_at' => now()]);
        $mk = fn (int $count, int $owner, int $won, float $value, string $source) => collect(range(1, $count))->each(function ($i) use ($contact, $owner, $won, $value, $source) { DB::table('leads')->insert([
            'company_id' => $this->co->id, 'contact_id' => $contact(++$this->phoneSeq), 'assigned_to' => $owner, 'stage' => $i <= $won ? 'enrolled' : 'new', 'source' => $source,
            'sale_value' => $i <= $won ? $value : null, 'created_at' => now()->subDays(2), 'updated_at' => now()]); });
        $mk(9, $this->u['rahul']->id, 3, 10000, 'wa_chat');
        $mk(72, $this->u['fathima']->id, 6, 20000, 'meta_ads');

        // campaigns: one by Meera, one by Fathima
        foreach ([['Meera promo', $this->u['meera']->id, 120], ['Other promo', $this->u['fathima']->id, 900]] as [$n, $by, $sent]) {
            DB::table('openwa_message_sender_jobs')->insert(['company_id' => $this->co->id, 'campaign_name' => $n, 'status' => 'done', 'total' => $sent, 'sent' => $sent, 'failed' => 0, 'created_by' => $by, 'created_at' => now()->subDay(), 'updated_at' => now()]);
        }
    }

    private function as(string $key, string $uri)
    {
        try {
            return $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->u[$key]), 'Accept' => 'application/json'])->getJson('/api/v1/' . ltrim($uri, '/'));
        } catch (\Throwable $e) { file_put_contents("/tmp/smoke_trace.txt", get_class($e) . ': ' . $e->getMessage() . "\n" . implode("\n", array_slice(explode("\n", $e->getTraceAsString()), 0, 8)) . "\n"); throw $e; }
    }

    private function send(string $key, string $method, string $uri, array $data = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->u[$key]), 'Accept' => 'application/json'])->json($method, '/api/v1/' . ltrim($uri, '/'), $data);
    }

    // ── marketing ──────────────────────────────────────────────────────────
    public function test_marketing_home_shows_a_sales_agent_only_their_own_work(): void
    {
        $r = $this->as('rahul', 'marketing/overview?days=30');
        $r->assertOk();
        $this->assertSame('mine', $r->json('scope'));
        $this->assertSame(9, $r->json('kpis.leads.value'), 'Rahul owns 9 leads — not the company\'s 81');
        $this->assertSame(3, $r->json('kpis.sales.converted'));
        $this->assertEquals(30000, $r->json('kpis.sales.revenue'), 'only his own revenue');
        $this->assertNull($r->json('health.wallet_balance'));
        $this->assertSame([], $r->json('heatmap'));
        $this->assertSame(0, array_sum(array_column($r->json('campaigns'), 'sent')), 'none of the company campaigns are his');
    }

    public function test_marketing_home_company_view_for_the_owner_and_my_work_toggle(): void
    {
        $all = $this->as('owner', 'marketing/overview?days=30');
        $all->assertOk(); $this->assertSame('company', $all->json('scope')); $this->assertSame(81, $all->json('kpis.leads.value'));
        $this->assertTrue($all->json('can_see_company'));
        $mine = $this->as('owner', 'marketing/overview?days=30&mine=1');
        $this->assertSame('mine', $mine->json('scope')); $this->assertSame(0, $mine->json('kpis.leads.value'), 'the owner owns no leads');
    }

    public function test_marketing_executive_sees_only_their_campaigns(): void
    {
        $r = $this->as('meera', 'marketing/overview?days=30');
        $r->assertOk();
        $names = array_column($r->json('campaigns'), 'name');
        $this->assertSame(['Meera promo'], $names);
        $this->assertSame(120, $r->json('kpis.sent.value'));
    }

    // ── HR ─────────────────────────────────────────────────────────────────
    public function test_day_reports_no_longer_500_when_nobody_has_sent_one(): void
    {
        $r = $this->as('fathima', 'hr/day-reports');
        $r->assertOk();
        $this->assertCount(5, $r->json('rows'), 'every employee is listed; the owner is not an employee');
        $this->assertFalse($r->json('rows.0.sent'));
    }

    public function test_hr_home_for_an_hr_manager_excludes_the_owner_and_scopes_a_plain_staff_member(): void
    {
        $r = $this->as('fathima', 'hr/overview');
        $r->assertOk();
        $names = array_column($r->json('board'), 'name');
        $this->assertNotContains('test', $names, 'the owner is not an employee');
        $this->assertSame('company', $r->json('scope'));
        $mine = $this->as('vishnu', 'hr/overview');
        $mine->assertOk(); $this->assertSame('mine', $mine->json('scope')); $this->assertCount(1, $mine->json('board'));
    }

    public function test_team_only_role_sees_only_their_people_and_no_payroll(): void
    {
        $r = $this->as('lead', 'hr/overview');
        $r->assertOk();
        $names = array_column($r->json('board'), 'name');
        sort($names);
        $this->assertSame(['Lead', 'Vishnu'], $names);
        $this->as('lead', 'hr/payroll/runs')->assertStatus(403);
    }

    public function test_plain_staff_are_refused_the_manager_hr_endpoints(): void
    {
        foreach (['hr/day-reports', 'hr/payroll/runs', 'hr/loans', 'hr/checklists'] as $uri) {
            $this->as('vishnu', $uri)->assertStatus(403);
        }
    }

    // ── sales ──────────────────────────────────────────────────────────────
    public function test_sales_home_loads_for_a_sales_agent(): void
    {
        $r = $this->as('rahul', 'home/sales'); $r->assertOk();
        $this->assertSame(9, $r->json('kpis.leads.total'));
        $this->assertSame(9, $r->json('cards.my_leads.total'));
        $this->assertSame(9, $r->json('kpis.contacts.total'), 'the contacts of HIS leads — not the company\'s 81');
        $byStage = collect($r->json('leads_by_stage'))->pluck('count', 'key');
        $this->assertSame(6, $byStage['new']); $this->assertSame(3, $byStage['enrolled']);
        $this->assertSame(81, $this->as('fathima', 'home/sales')->json('kpis.contacts.total'), 'a manager sees the whole book');
        $this->as('rahul', 'home/marketing')->assertOk();
    }

    // ── HR depth ───────────────────────────────────────────────────────────
    private function attendance(string $key, array $over = []): int
    {
        return DB::table('hr_attendance')->insertGetId(array_merge(['company_id' => $this->co->id, 'user_id' => $this->u[$key]->id, 'work_date' => today()->toDateString(), 'status' => 'present',
            'clock_in_at' => today()->setTime(9, 40), 'clock_out_at' => today()->setTime(18, 5), 'late_minutes' => 40, 'worked_minutes' => 505, 'source' => 'web', 'is_test' => false,
            'created_at' => now(), 'updated_at' => now()], $over));
    }

    public function test_late_chart_table_and_strip_use_the_same_rule(): void
    {
        $this->attendance('rahul', ['source' => 'admin']);                                   // a real, admin-corrected late day: counts
        $this->attendance('vishnu', ['is_test' => true, 'late_minutes' => 840]);             // a test entry: left out everywhere
        $r = $this->as('fathima', 'hr/overview'); $r->assertOk();
        $table = collect($r->json('latecomers'));
        $this->assertSame(['Rahul'], $table->pluck('name')->all(), 'admin-entered real days count; test entries do not');
        $this->assertSame(1, $table->first()['days']);
        $today = collect($r->json('trend'))->firstWhere('date', today()->toDateString());
        $this->assertSame(1, $today['late'], 'the chart agrees with the table');
        $this->assertSame(0, $today['present'] ?? 0);
    }

    public function test_evening_status_is_absent_after_shift_end_and_no_clock_in_on_weekly_off(): void
    {
        \Illuminate\Support\Carbon::setTestNow(today()->setTime(18, 40));
        try {
            $board = collect($this->as('fathima', 'hr/overview')->json('board'))->keyBy('name');
            $off = (int) now()->dayOfWeek === 0;
            $this->assertSame($off ? 'weekly_off' : 'absent', $board['Rahul']['status'], 'no clock-in after 18:00 + grace');
        } finally { \Illuminate\Support\Carbon::setTestNow(); }
    }

    public function test_leave_balances_respect_gender_eligibility(): void
    {
        $ty = fn (string $n, ?string $g) => DB::table('hr_leave_types')->insertGetId(['company_id' => $this->co->id, 'name' => $n, 'is_paid' => true, 'max_days_per_year' => 12, 'requires_approval' => true, 'color' => 'info', 'sort_order' => 1, 'is_active' => true, 'eligible_gender' => $g, 'created_at' => now(), 'updated_at' => now()]);
        $casual = $ty('Casual', null); $mat = $ty('Maternity', 'female');
        foreach (['meera' => 'female', 'rahul' => 'male'] as $k => $g) { DB::table('staff_personal_details')->insert(['company_id' => $this->co->id, 'user_id' => $this->u[$k]->id, 'gender' => $g, 'created_at' => now(), 'updated_at' => now()]); }
        $rows = collect($this->as('fathima', 'hr/leave-balances')->json('rows'))->keyBy('name');
        $has = fn (string $who, int $type) => collect($rows[$who]['types'])->pluck('type_id')->contains($type);
        $this->assertTrue($has('Meera', $mat)); $this->assertFalse($has('Rahul', $mat), 'a man does not see maternity leave');
        $this->assertFalse($has('Vishnu', $mat), 'no gender on file → not offered');
        $this->assertTrue($has('Rahul', $casual)); $this->assertArrayNotHasKey('test', $rows->all(), 'owner is not an employee');
    }

    public function test_loans_goals_and_checklists(): void
    {
        $this->send('fathima', 'POST', 'hr/loans', ['user_id' => $this->u['rahul']->id, 'kind' => 'advance', 'amount' => 5000, 'monthly_deduction' => 2000])->assertStatus(201);
        $this->assertCount(1, $this->as('fathima', 'hr/loans')->json('data'));
        $this->send('vishnu', 'POST', 'hr/loans', ['user_id' => $this->u['vishnu']->id, 'kind' => 'loan', 'amount' => 1, 'monthly_deduction' => 1])->assertStatus(403);

        $g = $this->send('vishnu', 'POST', 'hr/goals', ['title' => 'Close 10 enrolments'])->assertStatus(201)->json('data.id');
        $this->send('vishnu', 'PATCH', "hr/goals/$g", ['progress' => 40])->assertOk();
        $this->send('vishnu', 'PATCH', "hr/goals/$g", ['rating' => 5])->assertStatus(403);   // only a manager reviews
        $this->send('fathima', 'PATCH', "hr/goals/$g", ['rating' => 4, 'review_note' => 'good'])->assertOk();
        $this->assertSame(4, (int) DB::table('hr_goals')->where('id', $g)->value('rating'));

        $c = $this->send('fathima', 'POST', 'hr/checklists', ['user_id' => $this->u['meera']->id, 'kind' => 'onboarding'])->assertStatus(201)->json('data.id');
        $items = json_decode(DB::table('hr_checklists')->where('id', $c)->value('items'), true);
        $this->assertGreaterThan(8, count($items));
        $this->send('fathima', 'PATCH', "hr/checklists/$c", ['items' => array_map(fn ($i) => ['label' => $i['label'], 'done' => true], $items)])->assertOk();
        $this->assertSame('done', DB::table('hr_checklists')->where('id', $c)->value('status'));
    }

    public function test_full_and_final_settlement_loan_recovery_and_statutory_files(): void
    {
        $rahul = $this->u['rahul'];
        DB::table('hr_staff_profiles')->where('user_id', $rahul->id)->update(['uan' => '100200300400', 'esi_ip_number' => '5500112233', 'esi_applicable' => true]);
        $this->send('fathima', 'POST', 'hr/loans', ['user_id' => $rahul->id, 'kind' => 'advance', 'amount' => 5000, 'monthly_deduction' => 2000])->assertStatus(201);
        $lastDay = today()->subMonth()->endOfMonth()->startOfDay();   // a finished month — payroll refuses the current one
        $this->attendance('rahul', ['work_date' => $lastDay->toDateString(), 'late_minutes' => 0, 'clock_in_at' => $lastDay->copy()->setTime(9, 0), 'clock_out_at' => $lastDay->copy()->setTime(18, 5)]);

        $last = $lastDay->toDateString();
        $exit = $this->send('fathima', 'POST', 'hr/checklists', ['user_id' => $rahul->id, 'kind' => 'exit', 'due_on' => $last])->assertStatus(201)->json('data.id');
        $r = $this->send('fathima', 'POST', "hr/checklists/$exit/settlement")->assertOk();
        $runId = $r->json('run_id');
        $this->assertGreaterThanOrEqual(0, $r->json('net_pay'));
        $this->send('fathima', 'POST', "hr/checklists/$exit/settlement")->assertStatus(422);   // not twice

        $item = DB::table('hr_payroll_items')->where('payroll_run_id', $runId)->first();
        $computed = json_decode($item->computed, true);
        $this->assertTrue($computed['final_settlement']);
        $recovered = array_sum(array_column($computed['loan_recoveries'] ?? [], 'amount'));
        $this->assertLessThanOrEqual(5000, $recovered);
        $this->assertGreaterThan(0, $recovered, 'the loan is recovered through the settlement');

        // the regular run for the month skips someone who has a settlement
        $this->send('fathima', 'POST', 'hr/payroll/runs', ['period' => $lastDay->format('Y-m')])->assertSuccessful();
        $regular = DB::table('hr_payroll_runs')->where('company_id', $this->co->id)->where('seq', 0)->first();
        $this->assertFalse(DB::table('hr_payroll_items')->where('payroll_run_id', $regular->id)->where('user_id', $rahul->id)->exists(), 'not paid twice');

        // release → balance drops; reopen → balance comes back
        $before = (float) DB::table('hr_loans')->where('user_id', $rahul->id)->value('balance');
        $this->send('fathima', 'POST', "hr/payroll/runs/$runId/release")->assertOk();
        $after = (float) DB::table('hr_loans')->where('user_id', $rahul->id)->value('balance');
        $this->assertEqualsWithDelta($before - $recovered, $after, 0.01);
        $this->send('fathima', 'POST', "hr/payroll/runs/$runId/reopen")->assertOk();
        $this->assertEqualsWithDelta($before, (float) DB::table('hr_loans')->where('user_id', $rahul->id)->value('balance'), 0.01, 'reopen gives the instalment back');

        // statutory exports
        $stat = $this->as('fathima', "hr/payroll/runs/$runId/statutory")->assertOk();
        $this->assertArrayHasKey('missing_ids', $stat->json());
        $this->assertNull($this->as('fathima', "hr/payroll/runs/$runId/ecr")->assertOk()->headers->get('X-Skipped-No-UAN') ?: null);
        $this->as('fathima', "hr/payroll/runs/$runId/esi")->assertOk();
        $this->as('vishnu', "hr/payroll/runs/$runId/ecr")->assertStatus(403);
    }

    public function test_salary_raise_backdated_into_a_paid_month_creates_pending_arrears_for_the_next_run(): void
    {
        $rahul = $this->u['rahul']; $month = today()->subMonth()->format('Y-m');
        $run = DB::table('hr_payroll_runs')->insertGetId(['company_id' => $this->co->id, 'period' => $month, 'seq' => 0, 'status' => 'released', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_payroll_items')->insert(['payroll_run_id' => $run, 'company_id' => $this->co->id, 'user_id' => $rahul->id, 'base_pay' => 30000, 'gross_pay' => 30000, 'net_pay' => 30000, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Modules\Hr\Support\StaffCompensation::class)->setSalary($this->co->id, $rahul->id, 36000, null, $month, $this->u['fathima']->id, 'raise');
        $arrears = DB::table('hr_arrears')->where('user_id', $rahul->id)->get();
        $this->assertCount(1, $arrears);
        $this->assertEquals(6000, $arrears[0]->amount);
        $this->assertSame('pending', $arrears[0]->status);
    }

    public function test_hr_home_extras_payday_step_and_missing_dates(): void
    {
        DB::table('hr_settings')->updateOrInsert(['company_id' => $this->co->id], ['payday_dom' => 28, 'probation_months' => 3, 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->as('fathima', 'hr/overview'); $r->assertOk();
        $this->assertNotNull($r->json('next_payday.date'));
        $this->assertArrayHasKey('missing_dates', $r->json());
        $this->assertGreaterThan(0, $r->json('missing_dates.dob'), 'nobody has a birth date in the seed → prompt');
        $run = DB::table('hr_payroll_runs')->insertGetId(['company_id' => $this->co->id, 'period' => today()->format('Y-m'), 'seq' => 0, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_payroll_items')->insert(['payroll_run_id' => $run, 'company_id' => $this->co->id, 'user_id' => $this->u['rahul']->id, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, $this->as('fathima', 'hr/overview')->json('payroll.step'));
        $this->send('fathima', 'POST', "hr/payroll/runs/$run/review", ['reviewed' => true])->assertOk();
        $this->assertSame(2, $this->as('fathima', 'hr/overview')->json('payroll.step'), 'reviewed → the Review step is done');
    }

    public function test_every_user_can_open_their_own_attendance(): void
    {
        foreach (['vishnu', 'rahul', 'meera', 'owner'] as $who) { $this->as($who, 'hr/attendance/me')->assertOk(); }
    }

    /** The dashboards run every block under a "never break the page" guard, which can also hide a broken query. Seed data for each block and insist nothing was reported. */
    public function test_no_dashboard_block_silently_fails_when_it_has_data(): void
    {
        $fake = \Illuminate\Support\Facades\Exceptions::fake();
        $cid = $this->co->id; $rahul = $this->u['rahul']->id; $now = now();

        // HR blocks: leave this week, birthday soon, probation ending, expiring document, pending approvals, a loan-bearing payroll draft
        $type = DB::table('hr_leave_types')->insertGetId(['company_id' => $cid, 'name' => 'Casual', 'is_paid' => true, 'max_days_per_year' => 12, 'requires_approval' => true, 'color' => 'info', 'sort_order' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('hr_leave_requests')->insert(['company_id' => $cid, 'user_id' => $rahul, 'leave_type_id' => $type, 'start_date' => today(), 'end_date' => today()->addDay(), 'days' => 2, 'status' => 'approved', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('hr_leave_requests')->insert(['company_id' => $cid, 'user_id' => $this->u['meera']->id, 'leave_type_id' => $type, 'start_date' => today()->addDays(5), 'end_date' => today()->addDays(5), 'days' => 1, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('staff_personal_details')->insert(['company_id' => $cid, 'user_id' => $this->u['meera']->id, 'dob' => today()->addDays(3)->subYears(30)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('hr_staff_profiles')->where('user_id', $this->u['vishnu']->id)->update(['probation_ends_on' => today()->addDays(10)->toDateString(), 'work_location' => 'Kochi']);
        DB::table('hr_staff_documents')->insert(['company_id' => $cid, 'user_id' => $rahul, 'title' => 'Contract', 'category' => 'contract', 'path' => 'x', 'expires_on' => today()->addDays(12)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('hr_regularizations')->insert(['company_id' => $cid, 'user_id' => $rahul, 'work_date' => today()->subDay()->toDateString(), 'reason' => 'forgot', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
        $this->attendance('rahul', ['overtime_minutes' => 90, 'overtime_status' => 'pending']);
        $this->attendance('meera', ['clock_out_at' => null, 'work_date' => today()->subDay()->toDateString(), 'clock_in_at' => today()->subDay()->setTime(9, 0), 'late_minutes' => 0]);   // missed clock-out
        DB::table('users')->where('id', $this->u['vishnu']->id)->update(['joined_on' => today()->subYears(2)->addDays(4)->toDateString()]);   // anniversary soon

        $hr = $this->as('fathima', 'hr/overview?range=month&location=Kochi'); $hr->assertOk();
        $all = $this->as('fathima', 'hr/overview'); $all->assertOk();
        $this->assertNotEmpty($all->json('leave_week'), 'leave this week'); $this->assertNotEmpty($all->json('leave_split'));
        $this->assertNotEmpty($all->json('birthdays')); $this->assertNotEmpty($all->json('probation')); $this->assertNotEmpty($all->json('documents_expiring')); $this->assertNotEmpty($all->json('anniversaries'));
        $this->assertSame(1, $all->json('needs.corrections')); $this->assertSame(1, $all->json('needs.overtime')); $this->assertSame(1, $all->json('needs.missed_clock_outs')); $this->assertSame(1, $all->json('needs.leave_pending'));
        $this->assertSame(['Kochi'], $all->json('locations'));
        $this->assertSame(['Vishnu'], array_column($hr->json('board'), 'name'), 'the location filter narrows every block');

        // marketing blocks: ad spend, messages (both directions), templates, blacklist
        $acct = DB::table('meta_ad_accounts')->insertGetId(['company_id' => $cid, 'ad_account_id' => 'act_1', 'access_token' => 'x', 'created_at' => $now, 'updated_at' => $now]);
        $camp = DB::table('meta_campaigns')->insertGetId(['company_id' => $cid, 'meta_ad_account_id' => $acct, 'name' => 'Diwali', 'objective' => 'LEADS', 'status' => 'ACTIVE', 'created_by' => $this->u['owner']->id, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('meta_insights')->insert(['company_id' => $cid, 'object_type' => 'campaign', 'object_id' => $camp, 'date' => today()->toDateString(), 'spend' => 900, 'impressions' => 1000, 'clicks' => 50, 'leads' => 9, 'created_at' => $now, 'updated_at' => $now]);
        $log = ['company_id' => $cid, 'type' => 'text', 'phone' => '919800000001', 'status' => 'delivered', 'channel' => 'wa_chat', 'created_at' => $now, 'updated_at' => $now];
        DB::table('message_logs')->insert($log + ['direction' => 'outbound', 'delivered_at' => $now]);
        DB::table('message_logs')->insert($log + ['direction' => 'inbound']);
        // a campaign recipient whose message was delivered and read → the campaign table shows 1 / 1
        $jobId = DB::table('openwa_message_sender_jobs')->where('campaign_name', 'Meera promo')->value('id');
        DB::table('openwa_message_logs')->insert(['company_id' => $cid, 'job_id' => $jobId, 'campaign_name' => 'Meera promo', 'recipient_phone' => '919800000009', 'recipient_type' => 'csv', 'message_type' => 'text', 'status' => 'sent', 'waha_message_id' => 'wamid-1', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('message_logs')->insert($log + ['direction' => 'outbound', 'wa_message_id' => 'wamid-1', 'delivered_at' => $now, 'read_at' => $now, 'phone' => '919800000009']);
        $meera = $this->as('meera', 'marketing/overview?days=30'); $meera->assertOk();
        $row = collect($meera->json('campaigns'))->firstWhere('name', 'Meera promo');
        $this->assertSame(1, $row['delivered']); $this->assertSame(1, $row['read']);

        $mk = $this->as('owner', 'marketing/overview?days=7'); $mk->assertOk();
        $this->assertSame(2, $mk->json('kpis.sent.value')); $this->assertEquals(900, $mk->json('kpis.cost_per_lead.spend')); $this->assertNotEmpty($mk->json('heatmap')); $this->assertNotEmpty($mk->json('sources'));
        $this->as('owner', 'marketing/overview?days=30&channel=wa_cloud')->assertOk();
        $this->as('owner', 'marketing/overview?days=90&channel=ads')->assertOk();

        $msgs = array_map(fn ($e) => mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 330), $fake->reported());
        $this->assertSame([], $msgs, 'a dashboard block swallowed an error');
    }

    /** 09:05 on a 09:00 shift with 10 minutes' grace is on time; 09:25 is 25 late (counted from the start, not from the end of the grace). */
    public function test_late_grace_period_is_applied_on_a_real_clock_in(): void
    {
        DB::table('hr_settings')->updateOrInsert(['company_id' => $this->co->id], ['grace_minutes' => 10, 'selfie_required_clock_in' => false, 'late_note_mode' => 'off', 'created_at' => now(), 'updated_at' => now()]);
        $monday = \Illuminate\Support\Carbon::parse('next monday');
        foreach ([['09:05', 0], ['09:10', 0], ['09:11', 11], ['09:25', 25]] as [$at, $expect]) {
            DB::table('hr_attendance')->where('user_id', $this->u['rahul']->id)->delete();
            \Illuminate\Support\Carbon::setTestNow($monday->copy()->setTimeFromTimeString($at));
            try {
                $r = $this->send('rahul', 'POST', 'hr/attendance/clock-in', []);
                $this->assertContains($r->status(), [200, 201], "clock-in at $at failed: " . $r->getContent());
                $row = DB::table('hr_attendance')->where('user_id', $this->u['rahul']->id)->first();
                $this->assertSame($expect, (int) $row->late_minutes, "clocked in at $at → $expect late minutes");
            } finally { \Illuminate\Support\Carbon::setTestNow(); }
        }
    }

    // ── combined inbox ────────────────────────────────────────────────────
    public function test_combined_inbox_merges_channels_newest_first_and_respects_permissions(): void
    {
        $cid = $this->co->id; $now = now();
        DB::table('wa_conversations')->insert([
            ['company_id' => $cid, 'phone' => '919800000010', 'contact_name' => 'Anu', 'status' => 'open', 'last_message_at' => $now->copy()->subMinutes(30), 'unread_count' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['company_id' => $cid, 'phone' => '919800000011', 'contact_name' => 'Bala', 'status' => 'closed', 'last_message_at' => $now, 'unread_count' => 0, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $acct = DB::table('instagram_accounts')->insertGetId(['company_id' => $cid, 'channel' => 'instagram', 'ig_user_id' => 'ig1', 'username' => 'shop', 'access_token' => 'x', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('instagram_conversations')->insert(['company_id' => $cid, 'instagram_account_id' => $acct, 'participant_id' => 'p1', 'participant_username' => 'chitra', 'status' => 'open', 'unread_count' => 1, 'last_message_preview' => 'Price?', 'last_message_at' => $now->copy()->subMinutes(5), 'created_at' => $now, 'updated_at' => $now]);
        $w = DB::table('chat_widgets')->insertGetId(['company_id' => $cid, 'name' => 'Site', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('widget_conversations')->insert(['chat_widget_id' => $w, 'company_id' => $cid, 'session_token' => 'tok-1', 'visitor_name' => 'Dev', 'status' => 'active', 'case_status' => 'unread', 'last_message_at' => $now->copy()->subMinutes(10), 'created_at' => $now, 'updated_at' => $now]);

        $r = $this->as('owner', 'inbox/conversations'); $r->assertOk();
        $names = array_column($r->json('data'), 'name');
        $this->assertSame(['@chitra', 'Dev', 'Anu'], $names, 'one list, newest activity first; the closed WhatsApp chat is not an open conversation');
        $this->assertSame(4, $r->json('total_unread'));
        $this->assertSame(['@chitra'], array_column($this->as('owner', 'inbox/conversations?channel=instagram')->json('data'), 'name'));
        $this->assertSame(['Anu'], array_column($this->as('owner', 'inbox/conversations?search=anu')->json('data'), 'name'));
        $this->assertCount(3, $this->as('owner', 'inbox/conversations?unread=1')->json('data'));

        $this->assertSame([], $this->as('vishnu', 'inbox/conversations')->assertOk()->json('data'), 'staff without channel access see nothing from those channels');
        $meera = array_column($this->as('meera', 'inbox/conversations')->assertOk()->json('data'), 'channel');   // the Marketing section grants WA Cloud, Instagram, widget review
        $this->assertContains('wa_cloud', $meera); $this->assertContains('instagram', $meera);
    }

    // ── short links ───────────────────────────────────────────────────────
    public function test_short_links_use_the_branded_domain_and_accept_a_custom_slug(): void
    {
        $this->send('owner', 'POST', 'short-links', ['target_url' => 'https://example.com/pricing', 'slug' => 'qa-pricing'])->assertSuccessful();
        $link = $this->as('owner', 'short-links')->json('data.0');
        $this->assertSame('qa-pricing', $link['code'], 'the custom slug is used, not a random code');
        $this->assertStringStartsNotWith('https://go.scratch.test', $link['short_url']);

        $this->send('rahul', 'PUT', 'short-links/domain', ['domain' => 'go.scratch.test'])->assertStatus(403);               // not an admin
        $this->send('owner', 'PUT', 'short-links/domain', ['domain' => 'https://go.scratch.test/x'])->assertStatus(422);     // a bare hostname only
        $this->send('owner', 'PUT', 'short-links/domain', ['domain' => 'Go.Scratch.Test'])->assertOk();
        \App\Models\ShortLink::forgetDomain($this->co->id);
        $this->assertSame('https://go.scratch.test/s/qa-pricing', $this->as('owner', 'short-links')->json('data.0.short_url'));
        $this->send('owner', 'PUT', 'short-links/domain', ['domain' => ''])->assertOk();                                       // back to the default
        \App\Models\ShortLink::forgetDomain($this->co->id);
        $this->assertStringNotContainsString('go.scratch.test', $this->as('owner', 'short-links')->json('data.0.short_url'));
    }

    public function test_audit_finds_a_sales_agent_who_has_the_marketing_view(): void
    {
        \Illuminate\Support\Facades\Artisan::call('marketing:audit-access', ['--company' => $this->co->id]);
        $out = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('Rahul', $out);
        $this->assertStringContainsString('extra section', $out);
        $this->assertStringNotContainsString('#' . $this->u['meera']->id . ' Meera', $out, 'a Marketing Executive is not flagged');
        $this->assertStringNotContainsString('#' . $this->u['owner']->id . ' test', $out);
    }

    // ── Administrators view ───────────────────────────────────────────────
    private function login(string $key, string $password = 'x')
    {
        return $this->withHeaders(['X-Client' => 'mobile', 'Accept' => 'application/json'])->postJson('/api/v1/auth/login', ['email' => "$key@scratch.test", 'password' => $password]);
    }

    public function test_admin_endpoints_are_for_admins_only(): void
    {
        foreach (['admin/overview', 'admin/audit-log', 'admin/login-activity', 'admin/sessions', 'admin/security-policy', 'admin/org-units'] as $uri) {
            $this->as('owner', $uri)->assertOk();
            $this->as('rahul', $uri)->assertStatus(403);
            $this->as('vishnu', $uri)->assertStatus(403);
        }
    }

    public function test_audit_log_records_role_and_staff_changes_and_exports(): void
    {
        $this->actingAsOwnerForObservers();
        $role = Role::create(['company_id' => $this->co->id, 'name' => 'Auditor', 'label' => 'Auditor', 'permissions' => ['dashboard.view'], 'is_active' => true]);
        $role->update(['permissions' => ['dashboard.view', 'reports.view', 'contacts.view']]);
        $this->u['vishnu']->update(['is_active' => false]);
        $r = $this->as('owner', 'admin/audit-log'); $r->assertOk();
        $text = implode(' | ', array_column($r->json('data'), 'summary'));
        $this->assertStringContainsString('Role “Auditor” created', $text);
        $this->assertStringContainsString('2 permission(s) added', $text);
        $this->assertStringContainsString('Vishnu: disabled', $text);
        $this->assertContains('roles', $r->json('modules')); $this->assertContains('staff', $r->json('modules'));
        $only = $this->as('owner', 'admin/audit-log?module=roles'); $this->assertSame(['roles'], array_values(array_unique(array_column($only->json('data'), 'module'))));
        $x = $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->u['owner'])])->get('/api/v1/admin/audit-log/export');
        $x->assertOk(); $this->assertStringContainsString('spreadsheetml', (string) $x->headers->get('Content-Type'));
    }

    private function actingAsOwnerForObservers(): void { auth()->setUser($this->u['owner']); }

    public function test_login_events_failed_and_successful_show_in_activity_and_the_overview(): void
    {
        $this->login('rahul')->assertOk();
        $this->login('rahul', 'wrong')->assertStatus(401);
        $a = $this->as('owner', 'admin/login-activity'); $a->assertOk();
        $this->assertEquals([0, 1], array_column($a->json('data'), 'success'), 'newest first: the failed attempt, then the good one');
        $this->assertCount(1, $this->as('owner', 'admin/login-activity?success=0')->json('data'));
        $ov = $this->as('owner', 'admin/overview'); $ov->assertOk();
        $this->assertSame(1, $ov->json('kpis.failed_logins_24h'));
        $today = collect($ov->json('logins'))->firstWhere('date', today()->toDateString());
        $this->assertSame(1, $today['mobile']); $this->assertSame(1, $today['failed']);
    }

    public function test_log_out_everywhere_kills_existing_tokens(): void
    {
        $token = $this->login('meera')->assertOk()->json('data.token.access_token') ?? $this->login('meera')->json('token') ?? JWTAuth::fromUser($this->u['meera']);
        $meera = fn () => $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'])->getJson('/api/v1/hr/attendance/me');
        $meera()->assertOk();
        \Illuminate\Support\Carbon::setTestNow(now()->addSeconds(5));   // the revoke moment must be later than the token's issue second
        try {
            $this->send('owner', 'POST', 'admin/users/' . $this->u['meera']->id . '/logout-all')->assertOk();
            $meera()->assertStatus(401);
        } finally { \Illuminate\Support\Carbon::setTestNow(); }
        $this->assertStringContainsString('Signed Meera out of every device', implode('|', array_column($this->as('owner', 'admin/audit-log')->json('data'), 'summary')));
    }

    public function test_security_policy_password_rules_allowlist_and_lockout_guard(): void
    {
        $this->send('owner', 'PUT', 'admin/security-policy', ['min_password_length' => 12, 'require_password_complexity' => true])->assertOk();
        $new = ['name' => 'New Hire', 'email' => 'new@scratch.test', 'password' => 'short1', 'password_confirmation' => 'short1', 'role_id' => $this->u['vishnu']->role_id];
        $this->send('owner', 'POST', 'staff', $new)->assertStatus(422);
        $weak = $this->send('owner', 'POST', 'staff', ['password' => 'alllowercase12', 'password_confirmation' => 'alllowercase12'] + $new); $weak->assertStatus(422);
        $this->assertStringContainsString('upper-case', json_encode($weak->json()));

        // an allowlist that would lock the saver out is refused; one that includes their address is accepted
        $this->send('owner', 'PUT', 'admin/security-policy', ['ip_allowlist' => ['10.1.2.3']])->assertStatus(422);
        $this->send('owner', 'PUT', 'admin/security-policy', ['ip_allowlist' => ['not an ip']])->assertStatus(422);
        $this->send('owner', 'PUT', 'admin/security-policy', ['ip_allowlist' => ['127.0.0.1', '10.0.0.0/8']])->assertOk();
        $this->assertTrue(\App\Support\SecurityPolicy::ipAllowed($this->co->fresh(), '10.9.9.9'));
        $this->assertFalse(\App\Support\SecurityPolicy::ipAllowed($this->co->fresh(), '11.0.0.1'));
        $this->assertStringContainsString('Security policy changed', implode('|', array_column($this->as('owner', 'admin/audit-log?module=security')->json('data'), 'summary')));
    }

    public function test_session_timeout_signs_an_idle_token_out(): void
    {
        $this->send('owner', 'PUT', 'admin/security-policy', ['session_timeout_minutes' => 15])->assertOk();
        $token = JWTAuth::fromUser($this->u['meera']);
        $call = fn () => $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'])->getJson('/api/v1/hr/attendance/me');
        $call()->assertOk();
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(30));
        try { $call()->assertStatus(401); } finally { \Illuminate\Support\Carbon::setTestNow(); }
    }

    public function test_departments_and_branches(): void
    {
        $this->send('owner', 'POST', 'admin/org-units', ['kind' => 'department', 'name' => 'Sales'])->assertStatus(201);
        $this->send('owner', 'POST', 'admin/org-units', ['kind' => 'department', 'name' => 'sales'])->assertStatus(422);   // duplicate, any case
        $this->send('owner', 'POST', 'admin/org-units', ['kind' => 'branch', 'name' => 'Kochi'])->assertStatus(201);
        $this->u['rahul']->update(['department' => 'Sales']);
        $list = collect($this->as('owner', 'admin/org-units')->json('data'))->keyBy('name');
        $this->assertSame(1, $list['Sales']['people']);
        $this->send('owner', 'DELETE', 'admin/org-units/' . $list['Sales']['id'])->assertStatus(422);       // someone is still in it
        $this->send('owner', 'DELETE', 'admin/org-units/' . $list['Kochi']['id'])->assertOk();
    }

    public function test_handing_over_a_leaving_persons_work_and_disabling_them(): void
    {
        $rahul = $this->u['rahul']; $meera = $this->u['meera'];
        $p = $this->as('owner', 'admin/users/' . $rahul->id . '/handover')->assertOk()->json('data');
        $this->assertSame(9, $p['leads']);
        $this->send('owner', 'POST', 'admin/users/' . $rahul->id . '/transfer', ['to_user_id' => $rahul->id])->assertStatus(422);        // not to themselves
        $this->send('owner', 'POST', 'admin/users/' . $this->u['owner']->id . '/transfer', ['to_user_id' => $meera->id, 'disable' => true])->assertStatus(422);   // never the owner
        $r = $this->send('owner', 'POST', 'admin/users/' . $rahul->id . '/transfer', ['to_user_id' => $meera->id, 'disable' => true])->assertOk();
        $this->assertSame(9, $r->json('moved.leads'));
        $this->assertSame(9, DB::table('leads')->where('assigned_to', $meera->id)->count());
        $this->assertSame(0, DB::table('leads')->where('assigned_to', $rahul->id)->count());
        $this->assertFalse((bool) $rahul->fresh()->is_active);
        $this->login('rahul')->assertStatus(403);   // a disabled account cannot sign in ("account deactivated")
        $this->assertStringContainsString('Handed Rahul', implode('|', array_column($this->as('owner', 'admin/audit-log?module=staff')->json('data'), 'summary')));
    }

    public function test_admin_export_downloads_a_workbook(): void
    {
        $x = $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->u['owner'])])->postJson('/api/v1/admin/export', ['datasets' => ['contacts', 'leads', 'staff', 'attendance']]);
        $x->assertOk(); $this->assertStringContainsString('spreadsheetml', (string) $x->headers->get('Content-Type'));
        $this->send('owner', 'POST', 'admin/export', ['datasets' => ['everything']])->assertStatus(422);
        $this->send('rahul', 'POST', 'admin/export', ['datasets' => ['contacts']])->assertStatus(403);
    }

    public function test_admin_overview_blocks(): void
    {
        $this->u['vishnu']->update(['department' => null, 'phone' => null]);
        DB::table('roles')->where('company_id', $this->co->id)->where('name', 'Sales Agent')->update(['permissions' => json_encode(['leads.view', 'campaigns.manage', 'meta_ads.manage'])]);
        $r = $this->as('owner', 'admin/overview'); $r->assertOk();
        $this->assertSame(['health', 'kpis', 'needs', 'users', 'usage', 'roles', 'integrations', 'audit', 'logins', 'billing'], array_keys($r->json()) === ['health', 'kpis', 'needs', 'users', 'usage', 'roles', 'integrations', 'audit', 'logins', 'billing'] ? ['health', 'kpis', 'needs', 'users', 'usage', 'roles', 'integrations', 'audit', 'logins', 'billing'] : array_keys($r->json()));
        $this->assertSame(6, $r->json('kpis.total_users'));
        $keys = array_column($r->json('needs'), 'key');
        $this->assertContains('no_dept', $keys); $this->assertContains('no_phone', $keys);
        $sales = collect($r->json('roles'))->firstWhere('name', 'Sales Agent');
        $this->assertStringContainsString('marketing tools', (string) $sales['warning'], 'a sales role with marketing manage rights is surfaced');
        $this->assertCount(6, $r->json('integrations'));
        $this->assertSame('not_connected', collect($r->json('integrations'))->firstWhere('key', 'meta')['status']);
        $this->assertCount(30, $r->json('logins'));
        $this->assertNotEmpty($r->json('users'));
    }

    public function test_lead_funnel_is_in_stage_order_with_won_and_lost_last(): void
    {
        $cid = $this->co->id; $now = now();
        \App\Modules\Lead\Services\LeadStageService::ensure($cid);
        foreach ([['demo_booked', 'Demo Booked', 'open', 25], ['proposal_sent', 'Proposal Sent', 'open', 26], ['payment_pending', 'Payment Pending', 'open', 27]] as [$k, $l, $t, $sort]) {
            DB::table('lead_stages')->updateOrInsert(['company_id' => $cid, 'key' => $k], ['label' => $l, 'color' => '#999999', 'type' => $t, 'sort' => $sort, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (['lost', 'proposal_sent', 'enrolled', 'demo_booked', 'new', 'payment_pending'] as $i => $stage) {   // deliberately not in funnel order
            DB::table('leads')->insert(['company_id' => $cid, 'contact_id' => DB::table('contacts')->insertGetId(['company_id' => $cid, 'phone' => '9188' . $i . '00001', 'name' => "F$i", 'created_at' => $now, 'updated_at' => $now]), 'stage' => $stage, 'created_at' => $now, 'updated_at' => $now]);
        }
        $resp = $this->as('owner', 'leads/analytics')->assertOk(); file_put_contents('/tmp/an.json', $resp->getContent());
        $keys = array_keys((array) ($resp->json('analytics.by_stage') ?? []));
        $pos = array_flip($keys);
        $this->assertLessThan($pos['demo_booked'], $pos['new']);
        $this->assertLessThan($pos['enrolled'], $pos['payment_pending'], 'open stages come before Enrolled');
        $this->assertLessThan($pos['lost'], $pos['enrolled'], 'Lost is last, not mid-funnel');
    }

    public function test_attendance_card_counters_add_up_including_absent(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(19, 0));   // after the 18:00 shift end
        try {
            $r = $this->as('owner', 'analytics/team-members?section=hr'); $r->assertOk();
            $s = $r->json('summary');
            $this->assertSame(5, $s['total'], 'five employees — the owner is not a team member');
            $this->assertSame(5, $s['absent'], 'nobody clocked in and the shift is over → all absent, and the card says so');
            $this->assertSame($s['total'], $s['working'] + $s['out'] + $s['on_leave'] + $s['not_in'] + $s['absent'] + $s['weekly_off'], 'the counters add up to the total');
            $this->assertSame(['absent'], array_values(array_unique(array_column($r->json('members'), 'state'))));
        } finally { \Illuminate\Support\Carbon::setTestNow(); }
    }
}
