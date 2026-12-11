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

    // ── Admin Home fixes ──────────────────────────────────────────────────
    public function test_sign_ins_are_recorded_centrally_and_active_today_counts_them(): void
    {
        $this->login('meera')->assertOk();   // any sign-in path that updates last_login_at writes a login event
        $this->assertSame(1, DB::table('login_events')->where('user_id', $this->u['meera']->id)->where('success', true)->count());
        DB::table('users')->where('id', $this->u['fathima']->id)->update(['last_login_at' => now()]);   // a login recorded only by last_login_at (older release) still counts as active today
        $ov = $this->as('owner', 'admin/overview')->assertOk();
        $this->assertSame(2, $ov->json('kpis.active_today'));
    }

    public function test_admin_home_storage_matches_the_package_panel_and_wording_is_singular(): void
    {
        $ov = $this->as('owner', 'admin/overview')->assertOk();
        $pkg = $this->as('owner', 'company-package')->assertOk();
        $this->assertEqualsWithDelta($pkg->json('storage.limit_mb') * 1048576, $ov->json('health.storage.limit_bytes'), 1, 'one storage allowance everywhere');
        DB::table('wallets')->updateOrInsert(['company_id' => $this->co->id], ['balance' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $text = implode('|', array_column($this->as('owner', 'admin/overview')->json('needs'), 'text'));
        $this->assertStringContainsString('(1 message)', $text);
        $this->assertStringNotContainsString('1 messages', $text);
    }

    public function test_one_click_removal_of_the_marketing_view_from_a_sales_agent(): void
    {
        $needs = collect($this->as('owner', 'admin/overview')->json('needs'));
        $item = $needs->firstWhere('key', 'mk_section_' . $this->u['rahul']->id);
        $this->assertNotNull($item, 'Rahul (Sales Agent with the Marketing view) is flagged');
        $this->assertStringContainsString('Remove Marketing view', $item['action']['label']);
        $this->send('rahul', 'POST', 'admin/users/' . $this->u['rahul']->id . '/remove-section', ['section' => 'marketing'])->assertStatus(403);   // not an admin
        $this->send('owner', 'POST', 'admin/users/' . $this->u['rahul']->id . '/remove-section', ['section' => 'sales'])->assertStatus(422);       // never the main section
        $this->send('owner', 'POST', $item['action']['url'] ? ltrim($item['action']['url'], '/') : '', $item['action']['body'])->assertOk();
        $this->assertNotContains('marketing', User::find($this->u['rahul']->id)->accessSectionKeys());
        $this->assertNull(collect($this->as('owner', 'admin/overview')->json('needs'))->firstWhere('key', 'mk_section_' . $this->u['rahul']->id));
        $this->assertStringContainsString('Removed the Marketing Team view', implode('|', array_column($this->as('owner', 'admin/audit-log')->json('data'), 'summary')));
    }

    public function test_staff_access_changes_are_audited(): void
    {
        $this->send('owner', 'PUT', 'staff/' . $this->u['vishnu']->id . '/access', ['main' => 'hr', 'subs' => ['marketing']])->assertOk();
        $this->assertStringContainsString('Access for Vishnu', implode('|', array_column($this->as('owner', 'admin/audit-log?module=staff')->json('data'), 'summary')));
    }

    public function test_admin_widget_and_short_link_pages_are_not_granted_to_every_team(): void
    {
        $c = config('access_sections');
        foreach (['sales', 'hr', 'accounts'] as $team) { $this->assertNotContains('pages.website_widget', $c[$team]['permissions']); $this->assertNotContains('pages.short_links', $c[$team]['permissions']); }
        foreach (['marketing', 'administrators'] as $team) { $this->assertContains('pages.website_widget', $c[$team]['permissions']); }
    }

    // ── Accounts Home, Company Admin home, Integrations overview ─────────
    private function book(): array
    {
        $svc = app(\App\Modules\Accounts\Support\AccountsService::class); $cid = $this->co->id;
        $svc->seedDefaults($cid);
        $cust = \App\Modules\Accounts\Models\AccLedger::create(['company_id' => $cid, 'name' => 'Acme Traders', 'nature' => 'asset', 'group' => 'debtor', 'opening_balance' => 0, 'opening_type' => 'dr']);
        $inv = $svc->saveVoucher($cid, $this->u['owner']->id, ['type' => 'sales', 'date' => today()->subDays(60)->toDateString(), 'due_date' => today()->subDays(40)->toDateString(), 'party_ledger_id' => $cust->id,
            'items' => [['description' => 'Tour package', 'qty' => 1, 'rate' => 10000, 'gst_rate' => 0]]]);
        return [$cust, $inv];
    }

    public function test_accounts_home_reports_money_overdue_and_needs_action(): void
    {
        [$cust, $inv] = $this->book();
        DB::table('acc_bank_lines')->insert(['company_id' => $this->co->id, 'ledger_id' => $cust->id, 'batch' => 'b1', 'line_date' => today()->toDateString(), 'description' => 'NEFT', 'debit' => 0, 'credit' => 500, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('acc_payroll_runs')->insert(['company_id' => $this->co->id, 'period' => today()->format('Y-m'), 'status' => 'draft', 'total_gross' => 90000, 'total_deductions' => 0, 'total_net' => 90000, 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->as('owner', 'accounts/home?period=fy'); $r->assertOk();
        $this->assertEquals(10000, $r->json('kpis.receivable'));
        $this->assertEquals(10000, $r->json('kpis.receivable_overdue'));
        $this->assertEquals(10000, $r->json('kpis.income'));
        $this->assertEquals(10000, $r->json('kpis.profit'));
        $keys = array_column($r->json('needs'), 'key');
        $this->assertContains('overdue_invoices', $keys); $this->assertContains('bank_lines', $keys); $this->assertTrue(count(array_filter($keys, fn ($k) => str_starts_with($k, 'payroll_'))) === 1);
        $this->assertSame('Acme Traders', $r->json('top_customers.0.name'));
        $this->assertEquals(10000, collect($r->json('ageing'))->sum('amount'));
        $this->assertGreaterThan(0, collect($r->json('ageing'))->where('key', '!=', 'current')->sum('amount'), 'a 40-day overdue invoice is in an overdue bucket');
        $this->assertCount(1, $r->json('latest_vouchers'));
        $this->assertSame('draft', $r->json('payroll.status'));
        foreach (['month', 'quarter', 'fy'] as $period) { $this->as('owner', "accounts/home?period=$period")->assertOk(); }
        $this->as('vishnu', 'accounts/home')->assertStatus(403);   // no accounts access
    }

    public function test_company_admin_home_has_one_row_per_team(): void
    {
        $this->book();
        $r = $this->as('owner', 'company/overview'); $r->assertOk();
        $this->assertSame(['sales', 'marketing', 'hr', 'accounts', 'administrators'], array_column($r->json('data'), 'team'));
        foreach ($r->json('data') as $row) { $this->assertNotEmpty($row['metrics'], $row['team'] . ' row has numbers'); }
        $acc = collect($r->json('data'))->firstWhere('team', 'accounts');
        $this->assertEquals(10000, collect($acc['metrics'])->firstWhere('label', 'Receivables')['value']);
        $this->as('rahul', 'company/overview')->assertStatus(403);
        $this->as('fathima', 'company/overview')->assertStatus(403);
    }

    public function test_integrations_overview_lists_every_integration(): void
    {
        $r = $this->as('owner', 'integrations/status'); $r->assertOk();
        $this->assertSame(['google_sheets', 'google_drive', 'google_calendar', 'email', 'meta', 'whatsapp'], array_column($r->json('data'), 'key'));
        $this->assertSame(['not_connected'], array_values(array_unique(array_column($r->json('data'), 'status'))));
        DB::table('email_integrations')->insert(['company_id' => $this->co->id, 'smtp_host' => 'smtp.x', 'smtp_port' => 587, 'smtp_username' => 'u', 'smtp_password' => 'p', 'encryption' => 'tls', 'from_email' => 'a@b.c', 'is_active' => 1, 'is_verified' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('connected', collect($this->as('owner', 'integrations/status')->json('data'))->firstWhere('key', 'email')['status']);
        DB::table('email_integrations')->where('company_id', $this->co->id)->update(['last_error' => 'auth failed']);
        $this->assertSame('error', collect($this->as('owner', 'integrations/status')->json('data'))->firstWhere('key', 'email')['status']);
    }

    // ── Accounts: opening balances, as-on date, GST supplies, one receivable figure ──
    public function test_unbalanced_opening_balances_are_shown_warned_and_fixable(): void
    {
        $svc = app(\App\Modules\Accounts\Support\AccountsService::class); $cid = $this->co->id; $svc->seedDefaults($cid);
        \App\Modules\Accounts\Models\AccLedger::create(['company_id' => $cid, 'name' => 'Opening Stock', 'nature' => 'asset', 'group' => 'stock', 'opening_balance' => 1573000, 'opening_type' => 'dr']);

        $bs = $this->as('owner', 'accounts/reports/balance-sheet')->assertOk()->json();
        $data = $bs['data'] ?? $bs;
        $this->assertEquals(1573000, $data['opening_difference']);
        $this->assertFalse($data['balanced'], 'flagged until fixed');
        $this->assertEquals($data['total_assets'], $data['total_liabilities'], 'both sides tally — the gap is its own visible line');
        $this->assertContains('Opening Balance Difference', array_column($data['liabilities'], 'name'));
        $tb = $this->as('owner', 'accounts/reports/trial-balance')->assertOk()->json(); $tb = $tb['data'] ?? $tb;
        $this->assertEquals(1573000, $tb['opening_difference']);

        $chk = $this->as('owner', 'accounts/opening-balances')->assertOk();
        $this->assertEquals(1573000, $chk->json('difference')); $this->assertFalse($chk->json('balanced'));
        $this->assertContains('opening_difference', array_column($this->as('owner', 'accounts/home')->json('needs'), 'key'), 'Finance Home says so too');

        $this->send('vishnu', 'POST', 'accounts/opening-balances/post-difference')->assertStatus(403);
        $this->send('owner', 'POST', 'accounts/opening-balances/post-difference')->assertOk();
        $this->assertTrue($this->as('owner', 'accounts/opening-balances')->json('balanced'));
        $bs2 = $this->as('owner', 'accounts/reports/balance-sheet')->json(); $bs2 = $bs2['data'] ?? $bs2;
        $this->assertTrue($bs2['balanced']); $this->assertEquals(0, $bs2['opening_difference']);
        $this->assertEquals($bs2['total_assets'], $bs2['total_liabilities']);
        $this->assertNotContains('opening_difference', array_column($this->as('owner', 'accounts/home')->json('needs'), 'key'));
        $this->send('owner', 'POST', 'accounts/opening-balances/post-difference')->assertOk();   // idempotent
        $this->assertTrue($this->as('owner', 'accounts/opening-balances')->json('balanced'));
    }

    public function test_balance_sheet_and_trial_balance_are_never_as_on_a_future_date(): void
    {
        $future = today()->addMonths(6)->toDateString();
        foreach (['balance-sheet', 'trial-balance'] as $name) {
            $d = $this->as('owner', "accounts/reports/$name?to=$future")->assertOk()->json(); $d = $d['data'] ?? $d;
            $this->assertSame(today()->toDateString(), $d['as_on'], "$name reads a future year-end as of today");
        }
    }

    public function test_gst_returns_leave_out_untaxed_other_income_and_one_receivable_figure(): void
    {
        $svc = app(\App\Modules\Accounts\Support\AccountsService::class); $cid = $this->co->id; $svc->seedDefaults($cid);
        \App\Modules\Accounts\Models\AccSetting::where('company_id', $cid)->update(['gst_registered' => true]);
        [$cust, $inv] = $this->book();   // ₹10,000 sales invoice, no GST
        $bank = \App\Modules\Accounts\Models\AccLedger::where('company_id', $cid)->where('group', 'bank')->first() ?? \App\Modules\Accounts\Models\AccLedger::where('company_id', $cid)->where('group', 'cash')->first();
        $svc->saveVoucher($cid, $this->u['owner']->id, ['type' => 'income', 'date' => today()->toDateString(), 'ledger_id' => $svc->sys($cid, 'other_income'), 'account_ledger_id' => $bank->id, 'amount' => 1500, 'description' => 'Interest received']);

        [$from, $to] = $svc->fyRange($cid);
        $g = $svc->gst($cid, $from, $to);
        $this->assertEquals(10000, $g['summary']['outward']['taxable'], 'only the sales invoice is an outward supply — the ₹1,500 interest is not');
        $this->assertCount(1, $g['b2c']->concat($g['b2b']), 'one outward document in the register');

        $dash = $this->as('owner', 'accounts/dashboard')->assertOk();
        $rcv = $this->as('owner', 'accounts/payments/receivable')->assertOk()->json();
        $this->assertEquals($rcv['total_outstanding'] ?? $rcv['data']['total_outstanding'] ?? 10000, $dash->json('receivable'), 'To receive = the Receivable page');
        $this->assertArrayHasKey('receivable_net', $dash->json()); $this->assertArrayHasKey('receivable_advances', $dash->json());
        $this->assertEquals(10000, $this->as('owner', 'accounts/home')->json('kpis.receivable'));
    }

    public function test_finance_home_periods_change_cash_flow_and_both_ageings(): void
    {
        $this->book();
        foreach (['month', 'last_month', 'quarter', 'fy'] as $p) { $this->as('owner', "accounts/home?period=$p")->assertOk(); }
        $r = $this->as('owner', 'accounts/home?period=custom&from=' . today()->subDays(90)->toDateString() . '&to=' . today()->toDateString())->assertOk();
        $this->assertSame(today()->subDays(90)->toDateString(), $r->json('from'));
        $this->assertArrayHasKey('profit', $r->json('kpis.change')); $this->assertNotNull($r->json('previous.from'));
        $this->assertCount(5, $r->json('ageing')); $this->assertCount(5, $r->json('ageing_payable'));
        $this->assertIsArray($r->json('cash_flow')); $this->assertIsArray($r->json('accounts')); $this->assertIsArray($r->json('top_suppliers'));
    }

    public function test_finance_home_hides_payroll_from_someone_without_accounts_payroll(): void
    {
        DB::table('acc_payroll_runs')->insert(['company_id' => $this->co->id, 'period' => today()->format('Y-m'), 'status' => 'draft', 'total_gross' => 50000, 'total_deductions' => 0, 'total_net' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        $this->u['meera']->update(['extra_permissions' => ['accounts.read']]);   // can open Accounts, but not payroll posting
        $r = $this->as('meera', 'accounts/home')->assertOk();
        $this->assertFalse($r->json('can_payroll')); $this->assertNull($r->json('payroll'));
        $this->assertEmpty(array_filter(array_column($r->json('needs'), 'key'), fn ($k) => str_starts_with($k, 'payroll_')), 'no payroll action that would lead to a 403');
        $this->as('meera', 'accounts/payroll/runs')->assertStatus(403);   // and the page really is closed to them

        $o = $this->as('owner', 'accounts/home')->assertOk();
        $this->assertTrue($o->json('can_payroll')); $this->assertSame('draft', $o->json('payroll.status'));
    }

    // ── GST filing calendar ───────────────────────────────────────────────
    private function gstBook(array $settings = []): void
    {
        $svc = app(\App\Modules\Accounts\Support\AccountsService::class); $svc->seedDefaults($this->co->id);
        \App\Modules\Accounts\Models\AccSetting::where('company_id', $this->co->id)->update(['gst_registered' => true, 'gstin' => '32ABCDE1234F1Z5', 'state_code' => '32'] + $settings);
        $this->book();   // first transaction 60 days ago
    }

    public function test_gst_calendar_uses_the_configured_due_days_and_standard_defaults(): void
    {
        $this->gstBook();
        $r = $this->as('owner', 'accounts/gst-calendar')->assertOk();
        $this->assertSame(['gst_filing' => 'monthly', 'gstr1_due_day' => 11, 'gstr3b_due_day' => 20], array_intersect_key($r->json('settings'), array_flip(['gst_filing', 'gstr1_due_day', 'gstr3b_due_day'])));
        $first = \Illuminate\Support\Carbon::today()->subDays(60)->startOfMonth()->format('Y-m');
        $row = collect($r->json('items'))->first(fn ($i) => $i['return'] === 'GSTR-1' && $i['period'] === $first);
        $this->assertSame(\Illuminate\Support\Carbon::createFromFormat('Y-m', $first)->addMonthNoOverflow()->day(11)->toDateString(), $row['due_date']);
        $this->assertSame('overdue', $row['status'], 'a return for a month that ended long ago and was never filed');

        $this->send('owner', 'PUT', 'accounts/settings', ['gstr1_due_day' => 15, 'gstr3b_due_day' => 22])->assertOk();
        $row2 = collect($this->as('owner', 'accounts/gst-calendar')->json('items'))->first(fn ($i) => $i['return'] === 'GSTR-1' && $i['period'] === $first);
        $this->assertSame(\Illuminate\Support\Carbon::createFromFormat('Y-m', $first)->addMonthNoOverflow()->day(15)->toDateString(), $row2['due_date'], 'your filing day, not the standard 11th');
        $this->send('vishnu', 'POST', 'accounts/gst-filings', ['return' => 'GSTR-1', 'period' => $first, 'filed_on' => today()->toDateString()])->assertStatus(403);
    }

    public function test_quarterly_filers_get_one_return_per_quarter(): void
    {
        $this->gstBook(['gst_filing' => 'quarterly']);
        $items = $this->as('owner', 'accounts/gst-calendar')->assertOk()->json('items');
        foreach ($items as $i) { $this->assertContains((int) substr($i['period'], 5, 2), [3, 6, 9, 12], 'only quarter-end months'); }
        $this->assertSame(13, $this->as('owner', 'accounts/gst-calendar')->json('settings.gstr1_due_day'));
        $this->assertSame(22, $this->as('owner', 'accounts/gst-calendar')->json('settings.gstr3b_due_day'));
    }

    public function test_a_government_extension_changes_one_due_date_and_resets(): void
    {
        $this->gstBook();
        $p = collect($this->as('owner', 'accounts/gst-calendar')->json('items'))->firstWhere('return', 'GSTR-3B')['period'];
        $ext = today()->addDays(10)->toDateString();
        $this->send('owner', 'POST', 'accounts/gst-due-date', ['return' => 'GSTR-3B', 'period' => $p, 'due_date' => $ext])->assertOk();
        $row = collect($this->as('owner', 'accounts/gst-calendar')->json('items'))->first(fn ($i) => $i['return'] === 'GSTR-3B' && $i['period'] === $p);
        $this->assertSame($ext, $row['due_date']); $this->assertTrue($row['overridden']); $this->assertNotSame($ext, $row['standard_due_date']);
        $this->send('owner', 'POST', 'accounts/gst-due-date', ['return' => 'GSTR-3B', 'period' => $p, 'due_date' => null])->assertOk();
        $this->assertFalse(collect($this->as('owner', 'accounts/gst-calendar')->json('items'))->first(fn ($i) => $i['return'] === 'GSTR-3B' && $i['period'] === $p)['overridden']);
    }

    public function test_filing_a_return_marks_it_and_can_close_the_books(): void
    {
        $this->gstBook(['gst_lock_on_filing' => true]);
        $svc = app(\App\Modules\Accounts\Support\AccountsService::class);
        $first = \Illuminate\Support\Carbon::today()->subDays(60)->startOfMonth()->format('Y-m');
        $this->send('owner', 'POST', 'accounts/gst-filings', ['return' => 'GSTR-1', 'period' => $first, 'filed_on' => today()->toDateString(), 'arn' => 'AA3212345678901'])->assertOk();
        $this->assertNull($this->as('owner', 'accounts/gst-calendar')->json('settings.locked_until'), 'GSTR-1 alone does not close the books');
        $r = $this->send('owner', 'POST', 'accounts/gst-filings', ['return' => 'GSTR-3B', 'period' => $first, 'filed_on' => today()->toDateString()])->assertOk();
        $end = \Illuminate\Support\Carbon::createFromFormat('Y-m', $first)->endOfMonth()->toDateString();
        $this->assertSame($end, $r->json('locked_until'));
        $this->assertSame('filed', collect($this->as('owner', 'accounts/gst-calendar')->json('items'))->first(fn ($i) => $i['return'] === 'GSTR-3B' && $i['period'] === $first)['status']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);   // posting into the filed month is refused
        $svc->assertOpen($this->co->id, $end);
    }

    public function test_finance_home_gst_alerts_follow_the_real_schedule(): void
    {
        $this->gstBook();
        $r = $this->as('owner', 'accounts/home')->assertOk();
        $gst = array_filter(array_column($r->json('needs'), 'key'), fn ($k) => str_starts_with($k, 'gst_'));
        $this->assertNotEmpty($gst, 'overdue returns are listed');
        $this->assertNotNull($r->json('gst_due.date'));
        $first = \Illuminate\Support\Carbon::today()->subDays(60)->startOfMonth()->format('Y-m');
        foreach (['GSTR-1', 'GSTR-3B'] as $ret) { $this->send('owner', 'POST', 'accounts/gst-filings', ['return' => $ret, 'period' => $first, 'filed_on' => today()->toDateString()])->assertOk(); }
        $after = array_column($this->as('owner', 'accounts/home')->json('needs'), 'key');
        $this->assertNotContains("gst_GSTR-1_$first", $after, 'a filed return stops nagging');
        \App\Modules\Accounts\Models\AccSetting::where('company_id', $this->co->id)->update(['gst_registered' => false]);
        $this->assertEmpty(array_filter(array_column($this->as('owner', 'accounts/home')->json('needs'), 'key'), fn ($k) => str_starts_with($k, 'gst_')), 'no GST alerts for an unregistered business');
    }

    // ── Accounts extras: cash flow, parties, cheques, approvals, recurring, reminders, POs, exports ──
    private function bankLedger(): \App\Modules\Accounts\Models\AccLedger
    {
        $cid = $this->co->id;
        return \App\Modules\Accounts\Models\AccLedger::where('company_id', $cid)->where('group', 'bank')->first() ?? \App\Modules\Accounts\Models\AccLedger::where('company_id', $cid)->where('group', 'cash')->first();
    }

    public function test_cash_flow_statement_groups_money_and_reconciles(): void
    {
        [$cust, $inv] = $this->book();
        $pay = app(\App\Modules\Accounts\Support\PaymentService::class); $bank = $this->bankLedger();
        $pay->save($this->co->id, $this->u['owner']->id, ['type' => 'receipt', 'date' => today()->toDateString(), 'party_ledger_id' => $cust->id, 'account_ledger_id' => $bank->id, 'amount' => 4000, 'auto_allocate' => true]);
        $d = $this->as('owner', 'accounts/reports/cash-flow')->assertOk()->json(); $d = $d['data'] ?? $d;
        $rec = collect($d['sections']['operating'])->firstWhere('label', 'Receipts from customers');
        $this->assertEquals(4000, $rec['in']);
        $this->assertTrue($d['reconciles'], 'opening + net change = the cash and bank balances in the books');
        $this->assertEquals(4000, $d['totals']['operating']);
    }

    public function test_customers_and_suppliers_pages(): void
    {
        $this->book();
        $r = $this->as('owner', 'accounts/parties?kind=customer')->assertOk();
        $row = collect($r->json('data'))->firstWhere('name', 'Acme Traders');
        $this->assertEquals(10000, $row['due']); $this->assertEquals(10000, $row['overdue']); $this->assertSame(1, $row['transactions']);
        $this->assertSame([], $this->as('owner', 'accounts/parties?kind=supplier')->json('data'));
        $this->assertCount(1, $this->as('owner', 'accounts/parties?kind=customer&search=acme')->json('data'));
        $this->assertCount(0, $this->as('owner', 'accounts/parties?kind=customer&search=zzz')->json('data'));
        $this->as('vishnu', 'accounts/parties')->assertStatus(403);
    }

    public function test_cheque_register_clearing_books_the_receipt_and_bounces_do_not(): void
    {
        [$cust] = $this->book(); $bank = $this->bankLedger();
        $mk = fn (string $n, float $amt, int $days) => $this->send('owner', 'POST', 'accounts/cheques', ['direction' => 'received', 'number' => $n, 'bank_name' => 'SBI', 'party_ledger_id' => $cust->id, 'bank_ledger_id' => $bank->id, 'amount' => $amt, 'cheque_date' => today()->addDays($days)->toDateString()])->assertStatus(201)->json('data.id');
        $c1 = $mk('000111', 4000, 5); $c2 = $mk('000222', 1000, -1);
        $list = $this->as('owner', 'accounts/cheques')->assertOk();
        $this->assertTrue(collect($list->json('data'))->firstWhere('id', $c1)['post_dated'], 'dated in the future = post-dated');
        $this->assertEquals(5000, $list->json('summary.received_pending')); $this->assertSame(1, $list->json('summary.post_dated'));
        $this->assertEquals(10000, $this->as('owner', 'accounts/home')->json('kpis.receivable'), 'nothing is booked until a cheque clears');

        $this->send('owner', 'POST', "accounts/cheques/$c1/deposit")->assertOk();
        $this->send('owner', 'POST', "accounts/cheques/$c1/clear")->assertOk();
        $this->assertEquals(6000, $this->as('owner', 'accounts/home')->json('kpis.receivable'), 'the cleared cheque settled ₹4,000 of the invoice');
        $this->assertNotNull(DB::table('acc_cheques')->where('id', $c1)->value('voucher_id'));
        $this->send('owner', 'POST', "accounts/cheques/$c1/bounce")->assertStatus(422);     // already cleared
        $this->send('owner', 'POST', "accounts/cheques/$c2/bounce")->assertOk();
        $this->assertEquals(6000, $this->as('owner', 'accounts/home')->json('kpis.receivable'), 'a bounced cheque books nothing');
        $this->assertContains('cheques_bounced', array_column($this->as('owner', 'accounts/home')->json('needs'), 'key'));
        $this->send('owner', 'DELETE', "accounts/cheques/$c1")->assertStatus(422);          // a cleared cheque has a voucher behind it
        $this->send('vishnu', 'POST', 'accounts/cheques', ['direction' => 'received'])->assertStatus(403);
    }

    public function test_voucher_approval_threshold_holds_big_vouchers_from_people_who_cannot_approve(): void
    {
        $cid = $this->co->id; $svc = app(\App\Modules\Accounts\Support\AccountsService::class); $svc->seedDefaults($cid);
        \App\Modules\Accounts\Models\AccSetting::where('company_id', $cid)->update(['approval_threshold' => 5000]);
        $this->u['meera']->update(['extra_permissions' => ['accounts.read', 'accounts.manage']]);   // can make vouchers, cannot approve
        $cust = \App\Modules\Accounts\Models\AccLedger::create(['company_id' => $cid, 'name' => 'Big Client', 'nature' => 'asset', 'group' => 'debtor', 'opening_balance' => 0, 'opening_type' => 'dr']);
        $payload = fn (float $rate) => ['type' => 'sales', 'date' => today()->toDateString(), 'party_ledger_id' => $cust->id, 'items' => [['description' => 'Service', 'qty' => 1, 'rate' => $rate, 'gst_rate' => 0]]];

        $small = $this->send('meera', 'POST', 'accounts/vouchers', $payload(1000))->assertStatus(201);
        $this->assertSame('approved', $small->json('voucher.approval_status'), 'below the threshold: no approval needed');
        $big = $this->send('meera', 'POST', 'accounts/vouchers', $payload(8000))->assertStatus(201);
        $this->assertSame('pending', $big->json('voucher.approval_status')); $id = $big->json('voucher.id');
        $this->assertStringContainsString('waiting for approval', $big->json('message'));
        $this->assertSame('approved', $this->send('owner', 'POST', 'accounts/vouchers', $payload(9000))->json('voucher.approval_status'), 'an approver is never held up');

        $q = $this->as('owner', 'accounts/approvals')->assertOk(); $this->assertCount(1, $q->json('data')); $this->assertTrue($q->json('can_approve'));
        $this->assertContains('approvals', array_column($this->as('owner', 'accounts/home')->json('needs'), 'key'));
        $this->send('meera', 'POST', "accounts/vouchers/$id/approve")->assertStatus(403);          // the maker cannot approve
        $this->send('owner', 'POST', "accounts/vouchers/$id/approve")->assertOk();
        $this->assertSame('approved', DB::table('acc_vouchers')->where('id', $id)->value('approval_status'));

        $r = $this->send('meera', 'POST', 'accounts/vouchers', $payload(7000))->json('voucher.id');
        $this->send('owner', 'POST', "accounts/vouchers/$r/reject")->assertOk();
        $this->assertSame(1, (int) DB::table('acc_vouchers')->where('id', $r)->value('is_cancelled'), 'a rejected voucher is cancelled out of the books');
        $this->assertCount(0, $this->as('owner', 'accounts/approvals')->json('data'));
    }

    public function test_recurring_invoices_are_created_when_due_and_catch_up(): void
    {
        [$cust] = $this->book();
        $id = $this->send('owner', 'POST', 'accounts/recurring', ['kind' => 'sales', 'title' => 'Monthly retainer', 'party_ledger_id' => $cust->id, 'frequency' => 'monthly', 'next_date' => today()->subMonths(2)->toDateString(),
            'template' => ['items' => [['description' => 'Retainer', 'qty' => 1, 'rate' => 3000, 'gst_rate' => 0]]]])->assertStatus(201)->json('data.id');
        $before = DB::table('acc_vouchers')->where('company_id', $this->co->id)->count();
        \Illuminate\Support\Facades\Artisan::call('accounts:run-recurring', ['--company' => $this->co->id]);
        $this->assertSame($before + 3, DB::table('acc_vouchers')->where('company_id', $this->co->id)->count(), 'three missed months are caught up');
        $t = DB::table('acc_recurring')->find($id);
        $this->assertGreaterThan(today()->toDateString(), $t->next_date); $this->assertNotNull($t->last_voucher_id);
        \Illuminate\Support\Facades\Artisan::call('accounts:run-recurring', ['--company' => $this->co->id]);
        $this->assertSame($before + 3, DB::table('acc_vouchers')->where('company_id', $this->co->id)->count(), 'nothing more until the next date');
        $this->send('owner', 'PATCH', "accounts/recurring/$id", ['is_active' => false])->assertOk();
        $this->send('owner', 'POST', "accounts/recurring/$id/run")->assertStatus(422);              // paused
        $this->send('owner', 'PATCH', "accounts/recurring/$id", ['is_active' => true])->assertOk();
        $this->send('owner', 'POST', "accounts/recurring/$id/run")->assertOk();
    }

    public function test_payment_reminders_are_drafted_and_nothing_goes_without_approval(): void
    {
        [$cust] = $this->book();
        DB::table('acc_ledgers')->where('id', $cust->id)->update(['phone' => '9876543210']);
        $r = $this->send('owner', 'POST', 'accounts/reminders/suggest')->assertOk(); $this->assertSame(1, $r->json('drafted'));
        $this->assertSame(0, $this->send('owner', 'POST', 'accounts/reminders/suggest')->json('drafted'), 'no duplicate while one is pending');
        $list = $this->as('owner', 'accounts/reminders')->assertOk()->json('data'); $this->assertCount(1, $list);
        $this->assertSame('pending', $list[0]['status']); $this->assertNull($list[0]['whatsapp_url'], 'no send link before approval');
        $this->assertStringContainsString('Acme Traders', $list[0]['message']); $this->assertStringContainsString('10,000.00', $list[0]['message']);
        $this->assertContains('reminders', array_column($this->as('owner', 'accounts/home')->json('needs'), 'key'));
        $id = $list[0]['id'];
        $this->send('owner', 'POST', "accounts/reminders/$id/sent")->assertStatus(422);            // cannot be sent before it is approved
        $this->send('owner', 'PATCH', "accounts/reminders/$id", ['message' => 'Hello Acme, please pay.'])->assertOk();
        $ok = $this->send('owner', 'POST', "accounts/reminders/$id/approve")->assertOk();
        $this->assertStringStartsWith('https://wa.me/919876543210?text=', $ok->json('whatsapp_url'));
        $this->send('owner', 'POST', "accounts/reminders/$id/sent")->assertOk();
        $this->assertSame(0, $this->send('owner', 'POST', 'accounts/reminders/suggest')->json('drafted'), 'not reminded again within a week');
        $this->send('vishnu', 'POST', 'accounts/reminders/suggest')->assertStatus(403);
    }

    public function test_purchase_order_becomes_a_bill(): void
    {
        $cid = $this->co->id; app(\App\Modules\Accounts\Support\AccountsService::class)->seedDefaults($cid);
        $sup = \App\Modules\Accounts\Models\AccLedger::create(['company_id' => $cid, 'name' => 'Paper Mart', 'nature' => 'liability', 'group' => 'creditor', 'opening_balance' => 0, 'opening_type' => 'cr']);
        $this->send('owner', 'POST', 'accounts/purchase-orders', ['party_ledger_id' => $this->u['rahul']->id, 'date' => today()->toDateString(), 'items' => [['description' => 'x', 'qty' => 1, 'rate' => 1]]])->assertStatus(422);   // not a supplier
        $po = $this->send('owner', 'POST', 'accounts/purchase-orders', ['party_ledger_id' => $sup->id, 'date' => today()->toDateString(), 'items' => [['description' => 'A4 paper', 'qty' => 10, 'rate' => 250, 'gst_rate' => 12]]])->assertStatus(201);
        $this->assertSame('PO-0001', $po->json('data.number')); $this->assertEquals(2800, $po->json('data.total'));   // 2500 + 12%
        $id = $po->json('data.id');
        $this->send('owner', 'POST', "accounts/purchase-orders/$id/status", ['status' => 'sent'])->assertOk();
        $this->send('owner', 'POST', "accounts/purchase-orders/$id/receive")->assertOk();
        $this->assertSame('received', DB::table('acc_purchase_orders')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('acc_vouchers')->where('company_id', $cid)->where('type', 'purchase')->where('reference_no', 'PO-0001')->count());
        $this->assertEquals(2800, $this->as('owner', 'accounts/home')->json('kpis.payable'), 'the bill is now payable to the supplier');
        $this->send('owner', 'POST', "accounts/purchase-orders/$id/receive")->assertStatus(422);
        $this->assertSame('PO-0002', $this->send('owner', 'POST', 'accounts/purchase-orders', ['party_ledger_id' => $sup->id, 'date' => today()->toDateString(), 'items' => [['description' => 'Pens', 'qty' => 1, 'rate' => 10]]])->json('data.number'));
    }

    public function test_voucher_export_to_excel_and_tally(): void
    {
        $this->book();
        $x = $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->u['owner'])])->get('/api/v1/accounts/export/vouchers?format=xlsx');
        $x->assertOk(); $this->assertStringContainsString('spreadsheetml', (string) $x->headers->get('Content-Type'));
        $t = $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->u['owner'])])->get('/api/v1/accounts/export/vouchers?format=tally');
        $t->assertOk(); $xml = $t->getContent();
        $this->assertStringContainsString('<VOUCHER VCHTYPE="Sales"', $xml); $this->assertStringContainsString('<LEDGERNAME>Acme Traders</LEDGERNAME>', $xml);
        $this->assertStringContainsString('<ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-10000.00</AMOUNT>', $xml, 'the customer is debited: Tally deems a debit positive with a negative amount');
        $this->assertNotFalse(simplexml_load_string($xml), 'well-formed XML');
        $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->u['vishnu'])])->get('/api/v1/accounts/export/vouchers')->assertStatus(403);
    }

    // ── Expired plan: nothing runs for the company, and everything resumes on renewal ──
    public function test_an_expired_plan_switches_off_lead_capture_apis_and_automation_queries_until_renewed(): void
    {
        $co = $this->co;
        $this->assertNull(\App\Support\CompanyLock::reason($co->id), 'an active company runs');

        // within the grace days after the plan ends: still running
        $co->forceFill(['status' => 'active', 'plan_expires_at' => now()->subDay()])->save(); \App\Support\CompanyLock::forget();
        $this->assertNull(\App\Support\CompanyLock::reason($co->id), 'a plan that ended yesterday is inside the grace window');

        // lead API: a token works while the plan runs
        [$plain] = \App\Models\LeadApiToken::generate();
        $token = \App\Models\LeadApiToken::create(['company_id' => $co->id, 'name' => 't', 'token_hash' => \App\Models\LeadApiToken::hash($plain), 'token_prefix' => substr($plain, 0, 8), 'scopes' => ['leads:read', 'leads:write'], 'is_active' => true, 'created_by' => $this->u['owner']->id]);
        $api = fn () => $this->withHeaders(['Authorization' => 'Bearer ' . $plain, 'Accept' => 'application/json'])->getJson('/api/v1/public/leads/meta');
        $api()->assertOk();

        // plan ended past the grace window
        $co->forceFill(['plan_expires_at' => now()->subDays(10)])->save(); \App\Support\CompanyLock::forget();
        $this->assertSame('expired', \App\Support\CompanyLock::reason($co->id));
        $this->assertContains($co->id, \App\Support\CompanyLock::lockedIds());
        $r = $api(); $r->assertStatus(402); $this->assertStringContainsString('plan has ended', $r->json('message'));

        // every source goes through LeadIntake: no contact, no lead
        $before = [DB::table('leads')->where('company_id', $co->id)->count(), DB::table('contacts')->where('company_id', $co->id)->count()];
        $out = app(\App\Modules\Catalog\LeadIntake::class)->capture($co->fresh(), ['name' => 'Walk In', 'phone' => '9876501234'], 'website_widget');
        $this->assertTrue($out['blocked'] ?? false); $this->assertNull($out['lead']); $this->assertNull($out['contact']);
        $this->assertSame($before, [DB::table('leads')->where('company_id', $co->id)->count(), DB::table('contacts')->where('company_id', $co->id)->count()]);

        // engines refuse before doing anything
        $this->assertFalse(app(\App\Modules\WaChat\Services\Agent\ConversationalAgentService::class)->handle(new \App\Modules\WaChat\Services\Agent\AgentInbound(companyId: $co->id, text: 'hi', sessionRef: 'x', phone: '9876501234', channel: 'open_wa')));
        \Illuminate\Support\Facades\Artisan::call('accounts:run-recurring', ['--company' => $co->id]);   // does not blow up, creates nothing
        $this->assertFalse(DB::table('acc_recurring')->where('company_id', $co->id)->whereNotNull('last_voucher_id')->exists());

        // renewed: it all comes back at once
        $co->forceFill(['status' => 'active', 'plan_expires_at' => now()->addMonth()])->save(); \App\Support\CompanyLock::forget();
        $this->assertNull(\App\Support\CompanyLock::reason($co->id)); $this->assertNotContains($co->id, \App\Support\CompanyLock::lockedIds());
        $api()->assertOk();
        $ok = app(\App\Modules\Catalog\LeadIntake::class)->capture($co->fresh(), ['name' => 'Walk In', 'phone' => '9876501234'], 'website_widget');
        $this->assertNotNull($ok['lead'] ?? null, 'lead capture resumes after renewal');

        // suspended and cancelled lock too; a trial that ended locks like a plan
        foreach (['suspended', 'cancelled'] as $st) { $co->forceFill(['status' => $st])->save(); \App\Support\CompanyLock::forget(); $this->assertSame($st, \App\Support\CompanyLock::reason($co->id)); }
        $co->forceFill(['status' => 'trial', 'plan_expires_at' => null, 'trial_ends_at' => now()->subDays(9)])->save(); \App\Support\CompanyLock::forget();
        $this->assertSame('expired', \App\Support\CompanyLock::reason($co->id));
    }

    public function test_events_received_while_the_plan_had_ended_are_held_and_replayed_after_renewal(): void
    {
        $co = $this->co; $held = fn (string $st = 'pending') => DB::table('held_inbound_events')->where('company_id', $co->id)->where('status', $st)->count();
        // Meta lead-form webhook while expired → held, not lost
        $co->forceFill(['status' => 'active', 'plan_expires_at' => now()->subDays(10)])->save(); \App\Support\CompanyLock::forget();
        \App\Support\HeldEvents::hold($co->id, 'meta_lead', ['leadgen_id' => 'LG1', 'page_id' => 'P1']);
        \App\Support\HeldEvents::hold($co->id, 'wa_chat', ['event' => 'session.status', 'session' => 'nope']);
        $this->assertSame(2, $held());

        // still expired: replay does nothing
        $this->assertSame(0, \App\Support\HeldEvents::replay($co->id)['replayed']); $this->assertSame(2, $held());
        \Illuminate\Support\Facades\Artisan::call('events:replay-held'); $this->assertSame(2, $held());
        $this->assertNotContains($co->id, \App\Support\HeldEvents::companiesReady());

        // an event older than the window is dropped as expired, not replayed
        DB::table('held_inbound_events')->insert(['company_id' => $co->id, 'channel' => 'meta_lead', 'payload' => json_encode(['leadgen_id' => 'OLD']), 'status' => 'pending', 'received_at' => now()->subDays(20)]);

        // renewed → the scheduler command replays them, oldest first, once
        $co->forceFill(['plan_expires_at' => now()->addMonth()])->save(); \App\Support\CompanyLock::forget();
        $this->assertContains($co->id, \App\Support\HeldEvents::companiesReady());
        \Illuminate\Support\Facades\Artisan::call('events:replay-held');
        $this->assertSame(0, $held()); $this->assertSame(2, $held('replayed')); $this->assertSame(1, $held('expired'));
        \Illuminate\Support\Facades\Artisan::call('events:replay-held'); $this->assertSame(2, $held('replayed'), 'never replayed twice');
        $this->assertSame(0, $held('failed'));
    }

    public function test_a_whatsapp_cloud_message_to_an_expired_company_is_held_through_the_real_webhook(): void
    {
        $co = $this->co;
        $co->forceFill(['status' => 'expired', 'plan_expires_at' => now()->subDays(10), 'wa_phone_id' => 'PNID-EXP'])->save(); \App\Support\CompanyLock::forget();
        $body = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'W1', 'changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => 'PNID-EXP', 'display_phone_number' => '1'], 'contacts' => [['profile' => ['name' => 'Asha'], 'wa_id' => '919800000001']],
            'messages' => [['from' => '919800000001', 'id' => 'wamid.X1', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'Hello']]]]]]]]];
        $this->postJson('/api/v1/webhook/whatsapp', $body)->assertOk();
        $row = DB::table('held_inbound_events')->where('company_id', $co->id)->where('channel', 'wa_cloud')->first();
        $this->assertNotNull($row, 'the message was kept, not dropped');
        $this->assertSame('wamid.X1', json_decode($row->payload, true)['entry'][0]['changes'][0]['value']['messages'][0]['id']);
        $this->assertSame(0, DB::table('contacts')->where('company_id', $co->id)->where('phone', '919800000001')->count(), 'nothing was processed while expired');
        $co->forceFill(['status' => 'active', 'plan_expires_at' => now()->addMonth()])->save(); \App\Support\CompanyLock::forget();
        \Illuminate\Support\Facades\Artisan::call('events:replay-held', ['--company' => $co->id]);
        $this->assertSame('replayed', DB::table('held_inbound_events')->where('id', $row->id)->value('status'));
        $this->assertGreaterThan(0, DB::table('webhook_logs')->where('company_id', $co->id)->where('status', 'processed')->count(), 'replayed through the normal webhook code');
    }

    public function test_the_api_services_answer_402_while_the_plan_has_ended(): void
    {
        $co = $this->co;
        $tok = 'svc_' . bin2hex(random_bytes(8));
        $cols = \Illuminate\Support\Facades\Schema::getColumnListing('openwa_otp_services');
        $row = array_intersect_key(['company_id' => $co->id, 'name' => 'OTP', 'api_token' => $tok, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()], array_flip($cols));
        DB::table('openwa_otp_services')->insert($row);
        $co->forceFill(['status' => 'active', 'plan_expires_at' => now()->addMonth(), 'wa_chat_token' => 'tokX' . $co->id])->save(); \App\Support\CompanyLock::forget();
        $call = fn () => $this->withHeaders(['Authorization' => 'Bearer ' . $tok, 'Accept' => 'application/json'])->postJson("/api/v1/tokX{$co->id}/otp/send", ['phone' => '9876500000']);
        $this->assertNotSame('plan_expired', $call()->json('error_code'), 'a running company reaches the controller');
        $co->forceFill(['plan_expires_at' => now()->subDays(10)])->save(); \App\Support\CompanyLock::forget();
        $r = $call(); $r->assertStatus(402); $this->assertSame('plan_expired', $r->json('error_code'));
        $co->forceFill(['plan_expires_at' => now()->addMonth()])->save(); \App\Support\CompanyLock::forget();
        $this->assertNotSame('plan_expired', $call()->json('error_code'), 'back after renewal');
    }
}
