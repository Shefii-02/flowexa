<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** list_campaigns, get_campaign_stats, get_dashboard_summary, get_attendance_today, list_leave_requests over real /mcp calls. */
class ReadOnlyToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;
    private int $other;
    private User $admin;      // company-wide HR + campaigns + dashboard
    private User $teamLead;   // HR scope "team": themself + one report
    private User $report;
    private User $outsider;   // same company, not in the team lead's team

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        $this->createCrmTables();
        Schema::table('users', fn (Blueprint $t) => $t->json('accessible_user_ids')->nullable());
        Schema::create('campaigns', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('created_by')->nullable(); $t->unsignedBigInteger('template_id')->nullable();
            $t->unsignedBigInteger('wa_phone_number_id')->nullable(); $t->string('name'); $t->text('description')->nullable(); $t->json('template_variables')->nullable();
            $t->string('target_type')->default('all'); $t->json('target_labels')->nullable(); $t->string('csv_file')->nullable();
            $t->integer('throttle_per_minute')->default(60); $t->integer('daily_limit')->nullable(); $t->boolean('auto_retry')->default(false); $t->integer('max_contacts_override')->nullable();
            $t->string('status')->default('draft'); $t->integer('total_contacts')->default(0);
            $t->integer('sent')->default(0); $t->integer('delivered')->default(0); $t->integer('read')->default(0); $t->integer('failed')->default(0); $t->integer('pending')->default(0);
            $t->integer('wallet_debited')->default(0);
            foreach (['scheduled_at', 'starts_at', 'ends_at', 'started_at', 'launched_at', 'completed_at'] as $c) { $t->timestamp($c)->nullable(); }
            $t->unsignedBigInteger('source_tracking_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('campaign_contacts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('campaign_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->string('phone')->nullable(); $t->string('status')->default('pending');
            $t->string('wa_message_id')->nullable(); $t->string('failed_reason')->nullable(); $t->string('pricing_category')->nullable(); $t->boolean('billable')->default(false);
            $t->timestamp('sent_at')->nullable(); $t->timestamp('delivered_at')->nullable(); $t->timestamp('read_at')->nullable(); $t->timestamps();
        });
        Schema::create('wa_phone_numbers', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('label')->nullable(); $t->string('display_number')->nullable(); $t->string('status')->nullable(); $t->timestamps(); });
        Schema::create('wa_templates', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->nullable(); $t->string('category')->nullable(); $t->string('status')->nullable(); $t->timestamps(); });
        Schema::create('wa_conversations', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->string('phone')->nullable(); $t->timestamps(); });
        Schema::create('wa_messages', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('conversation_id'); $t->string('direction')->nullable(); $t->timestamps(); });
        Schema::create('hr_attendance', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('work_date'); $t->boolean('is_test')->default(false);
            $t->timestamp('clock_in_at')->nullable(); $t->timestamp('clock_out_at')->nullable(); $t->string('clock_in_status')->nullable(); $t->string('work_mode')->nullable();
            $t->integer('late_minutes')->default(0); $t->integer('early_leave_minutes')->default(0); $t->integer('overtime_minutes')->default(0);
            $t->integer('break_minutes')->default(0); $t->integer('worked_minutes')->default(0); $t->boolean('clock_out_auto')->default(false);
            $t->string('status')->default('present'); $t->timestamps();
        });
        Schema::create('hr_leave_types', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->string('color')->nullable(); $t->timestamps(); });
        Schema::create('hr_leave_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->date('start_date'); $t->date('end_date'); $t->decimal('days', 5, 1)->default(1); $t->boolean('half_day')->default(false); $t->string('half_day_session')->nullable();
            $t->text('reason')->nullable(); $t->string('status')->default('pending'); $t->unsignedBigInteger('reviewed_by')->nullable(); $t->timestamp('reviewed_at')->nullable();
            $t->text('review_note')->nullable(); $t->timestamps();
        });

        $plan = $this->makePlan(['hr', 'wa_cloud', 'leads', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->other = $this->makeCompany($plan);
        $this->admin = $this->makeUser($this->company, 'admin', ['hr.manage', 'hr.leave.approve', 'campaigns.view', 'dashboard.view', 'leads.view', 'leads.view_all', 'wa_cloud.view']);
        $this->report = $this->makeUser($this->company, 'staff', ['leads.view']);
        $this->outsider = $this->makeUser($this->company, 'staff', ['leads.view']);
        $this->teamLead = $this->makeUser($this->company, 'team_lead', ['hr.attendance.view_all', 'hr.leave.approve']);
        DB::table('roles')->where('id', $this->teamLead->role_id)->update(['hr_scope' => 'team']);
        DB::table('users')->where('id', $this->teamLead->id)->update(['accessible_user_ids' => json_encode([$this->report->id])]);
        $this->teamLead = User::findOrFail($this->teamLead->id);
    }

    private function campaign(int $companyId, string $name = 'Diwali blast', array $extra = []): int
    {
        return DB::table('campaigns')->insertGetId($extra + ['company_id' => $companyId, 'name' => $name, 'status' => 'completed', 'total_contacts' => 10, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function contactRows(int $campaignId, array $statuses): void
    {
        foreach ($statuses as $s) {
            DB::table('campaign_contacts')->insert(['campaign_id' => $campaignId, 'phone' => '9199' . random_int(10000000, 99999999), 'status' => $s, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function attendance(int $companyId, int $userId, ?string $date = null, string $status = 'present'): int
    {
        return DB::table('hr_attendance')->insertGetId(['company_id' => $companyId, 'user_id' => $userId, 'work_date' => $date ?? today()->toDateString(), 'clock_in_at' => now()->setTime(9, 5), 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function leave(int $companyId, int $userId, string $status = 'pending'): int
    {
        return DB::table('hr_leave_requests')->insertGetId(['company_id' => $companyId, 'user_id' => $userId, 'start_date' => '2026-12-20', 'end_date' => '2026-12-21', 'days' => 2, 'status' => $status, 'reason' => 'trip', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function lead(int $companyId, string $createdAt, string $stage = 'new'): void
    {
        DB::table('leads')->insert(['company_id' => $companyId, 'stage' => $stage, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    // ── campaigns ──────────────────────────────────────────────────────

    public function test_list_campaigns_scoped_to_company_and_filters_status(): void
    {
        $this->campaign($this->company, 'Mine', ['status' => 'completed']);
        $this->campaign($this->company, 'Draft one', ['status' => 'draft']);
        $this->campaign($this->other, 'Foreign');
        $t = $this->bearerFor($this->admin);

        $all = $this->toolJson($this->callTool($t, 'list_campaigns'));
        $this->assertSame(2, $all['total']);
        $this->assertNotContains('Foreign', array_column($all['items'], 'name'));

        $drafts = $this->toolJson($this->callTool($t, 'list_campaigns', ['status' => 'draft']));
        $this->assertSame(['Draft one'], array_column($drafts['items'], 'name'));
    }

    public function test_campaign_stats_shape(): void
    {
        $id = $this->campaign($this->company);
        $this->contactRows($id, ['read', 'delivered', 'sent', 'failed', 'pending']);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'get_campaign_stats', ['id' => $id]));

        $this->assertSame($id, $out['id']);
        $this->assertSame(10, $out['total_contacts']);
        $this->assertSame(3, $out['sent']);
        $this->assertSame(2, $out['delivered']);
        $this->assertSame(1, $out['read']);
        $this->assertSame(1, $out['failed']);
        $this->assertSame(1, $out['pending']);
        foreach (['delivery_rate', 'read_rate', 'fail_rate', 'responded', 'response_rate', 'leads_received', 'leads_by_stage', 'by_status'] as $k) {
            $this->assertArrayHasKey($k, $out);
        }
        $this->assertSame(20.0, (float) $out['delivery_rate']);
    }

    public function test_campaign_stats_of_other_company_is_not_found(): void
    {
        $theirs = $this->campaign($this->other, 'Foreign');

        $this->assertSame('Not found.', $this->toolError($this->callTool($this->bearerFor($this->admin), 'get_campaign_stats', ['id' => $theirs])));
        $this->assertSame('Not found.', $this->toolError($this->callTool($this->bearerFor($this->admin), 'get_campaign_stats', ['id' => 99999])));
    }

    public function test_campaign_tools_need_campaigns_view(): void
    {
        $this->campaign($this->company);
        $text = $this->toolError($this->callTool($this->bearerFor($this->report), 'list_campaigns'));
        $this->assertStringContainsString('permission', $text);
    }

    // ── dashboard ──────────────────────────────────────────────────────

    public function test_dashboard_summary_defaults_to_last_7_days(): void
    {
        $this->lead($this->company, now()->subDays(2)->toDateTimeString());
        $this->lead($this->company, now()->subDays(3)->toDateTimeString());
        $this->lead($this->company, now()->subDays(20)->toDateTimeString());   // outside the window
        $this->lead($this->other, now()->subDays(1)->toDateTimeString());      // other company

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'get_dashboard_summary'));

        $this->assertSame(now()->subDays(7)->toDateString(), $out['from']);
        $this->assertSame(now()->toDateString(), $out['to']);
        $this->assertSame(2, $out['totals']['leads']);
        $this->assertCount(8, $out['series']);

        $custom = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'get_dashboard_summary', [
            'from' => now()->subDays(30)->toDateString(), 'to' => now()->toDateString(),
        ]));
        $this->assertSame(3, $custom['totals']['leads']);
    }

    public function test_dashboard_summary_accepts_exactly_92_days_and_refuses_93(): void
    {
        $t = $this->bearerFor($this->admin);

        $ok = $this->toolJson($this->callTool($t, 'get_dashboard_summary', ['from' => '2026-01-01', 'to' => '2026-04-03']));   // from + 92 days
        $this->assertSame('2026-04-03', $ok['to']);
        $this->assertCount(93, $ok['series']);

        $this->assertSame('Choose a range of at most 92 days.', $this->toolError($this->callTool($t, 'get_dashboard_summary', ['from' => '2026-01-01', 'to' => '2026-04-04'])));
    }

    // ── HR ─────────────────────────────────────────────────────────────

    public function test_hr_team_scope_limits_attendance(): void
    {
        $this->attendance($this->company, $this->report->id);
        $this->attendance($this->company, $this->teamLead->id);
        $this->attendance($this->company, $this->outsider->id);
        $this->attendance($this->other, 9999);

        $lead = $this->toolJson($this->callTool($this->bearerFor($this->teamLead), 'get_attendance_today'));
        $this->assertEqualsCanonicalizing([$this->report->id, $this->teamLead->id], array_column($lead['items'], 'user_id'));

        $admin = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'get_attendance_today'));
        $this->assertCount(3, $admin['items']);
        $this->assertSame(3, $admin['total']);
    }

    public function test_attendance_today_refused_without_hr_permission(): void
    {
        $this->assertStringContainsString('permission', $this->toolError($this->callTool($this->bearerFor($this->report), 'get_attendance_today')));
    }

    public function test_leave_requests_respect_hr_scope(): void
    {
        $a = $this->leave($this->company, $this->report->id);
        $b = $this->leave($this->company, $this->outsider->id);
        $c = $this->leave($this->company, $this->teamLead->id, 'approved');
        $this->leave($this->other, 9999);

        $lead = $this->toolJson($this->callTool($this->bearerFor($this->teamLead), 'list_leave_requests', ['scope' => 'team']));
        $this->assertEqualsCanonicalizing([$a, $c], array_column($lead['items'], 'id'));

        $admin = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'list_leave_requests', ['scope' => 'team']));
        $this->assertEqualsCanonicalizing([$a, $b, $c], array_column($admin['items'], 'id'));

        $pending = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'list_leave_requests', ['scope' => 'team', 'status' => 'pending']));
        $this->assertEqualsCanonicalizing([$a, $b], array_column($pending['items'], 'id'));

        // default scope is the caller's own requests
        $mine = $this->toolJson($this->callTool($this->bearerFor($this->teamLead), 'list_leave_requests'));
        $this->assertSame([$c], array_column($mine['items'], 'id'));
    }

    public function test_tools_are_marked_read_only(): void
    {
        $r = $this->withHeaders(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $this->bearerFor($this->admin)])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $tools = collect($r->json('result.tools'))->keyBy('name');
        foreach (['list_campaigns', 'get_campaign_stats', 'get_dashboard_summary', 'get_attendance_today', 'list_leave_requests'] as $n) {
            $this->assertTrue($tools[$n]['annotations']['readOnlyHint'], $n);
            $this->assertFalse($tools[$n]['annotations']['destructiveHint'], $n);
        }
    }
}
