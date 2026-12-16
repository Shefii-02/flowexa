<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** list_deals, move_deal_stage, list_tasks, create_task, complete_task, list_events, create_event over real /mcp calls. */
class CrmTaskToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;
    private int $other;
    private User $manager;   // company-wide (leads.view_all), role "admin" so it monitors every task
    private User $staff;     // narrow: own work only

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        $this->createCrmTables();
        Schema::table('plans', fn (Blueprint $t) => $t->boolean('calendar_enabled')->default(true));
        Schema::drop('crm_tasks');
        Schema::create('crm_tasks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('deal_id')->nullable();
            $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('synced_task_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable(); $t->string('title'); $t->text('description')->nullable(); $t->string('type')->default('todo');
            $t->string('priority')->default('medium'); $t->string('status')->default('open'); $t->timestamp('due_at')->nullable(); $t->timestamp('completed_at')->nullable();
            $t->timestamp('cancelled_at')->nullable(); $t->string('cancel_reason')->nullable(); $t->unsignedBigInteger('replaced_by_id')->nullable(); $t->timestamp('reminder_sent_at')->nullable();
            $t->timestamps();
        });
        Schema::create('crm_deals', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedBigInteger('incentive_rule_id')->nullable(); $t->string('title'); $t->decimal('value', 14, 2)->default(0); $t->string('currency', 3)->default('INR');
            $t->string('stage')->default('new'); $t->string('status')->default('open'); $t->date('expected_close_date')->nullable(); $t->string('source')->nullable();
            $t->string('lost_reason')->nullable(); $t->text('notes')->nullable(); $t->integer('sort_order')->default(0); $t->timestamp('closed_at')->nullable(); $t->timestamps();
        });
        Schema::create('calendar_events', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('lead_id')->nullable();
            $t->unsignedBigInteger('crm_task_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->unsignedBigInteger('created_by')->nullable();
            $t->string('title'); $t->text('description')->nullable(); $t->string('location')->nullable(); $t->string('meet_link')->nullable();
            $t->dateTime('starts_at'); $t->dateTime('ends_at'); $t->string('timezone')->default('Asia/Kolkata'); $t->string('type')->default('appointment');
            $t->string('status')->default('scheduled'); $t->string('google_event_id')->nullable(); $t->text('google_sync_error')->nullable();
            $t->timestamp('reminder_sent_at')->nullable(); $t->timestamps();
        });
        Schema::create('hr_incentives', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('incentive_rule_id')->nullable();
            $t->string('source_type')->nullable(); $t->unsignedBigInteger('source_id')->nullable(); $t->string('status')->default('pending'); $t->timestamps();
        });
        Schema::create('google_integrations', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->boolean('is_active')->default(false); $t->timestamps(); });

        $plan = $this->makePlan(['leads', 'crm', 'tasks', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->other = $this->makeCompany($plan);
        $this->manager = $this->makeUser($this->company, 'admin', ['leads.view', 'leads.view_all', 'contacts.view', 'tasks.view', 'tasks.manage', 'calendar.view_all', 'calendar.manage_all']);
        $this->staff = $this->makeUser($this->company, 'counsellor', ['leads.view', 'contacts.view', 'tasks.view', 'tasks.manage']);
    }

    private function deal(int $companyId, string $title = 'Big deal', string $stage = 'new'): int
    {
        return DB::table('crm_deals')->insertGetId(['company_id' => $companyId, 'title' => $title, 'stage' => $stage, 'status' => 'open', 'value' => 5000, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function task(int $companyId, string $title, ?int $assignedTo = null, ?int $createdBy = null, string $status = 'open', ?string $due = null): int
    {
        return DB::table('crm_tasks')->insertGetId(['company_id' => $companyId, 'title' => $title, 'assigned_to' => $assignedTo, 'created_by' => $createdBy, 'status' => $status, 'due_at' => $due, 'type' => 'todo', 'priority' => 'medium', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function event(int $companyId, string $title, string $start, string $end, ?int $assignedTo = null, ?int $createdBy = null): int
    {
        return DB::table('calendar_events')->insertGetId(['company_id' => $companyId, 'title' => $title, 'starts_at' => $start, 'ends_at' => $end, 'assigned_to' => $assignedTo, 'created_by' => $createdBy, 'type' => 'appointment', 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()]);
    }

    // ── deals ──────────────────────────────────────────────────────────

    public function test_list_deals_refused_for_non_company_wide_staff(): void
    {
        $this->deal($this->company);

        $text = $this->toolError($this->callTool($this->bearerFor($this->staff), 'list_deals'));

        $this->assertStringContainsString('company-wide', $text);
        $this->assertStringNotContainsString('Big deal', $text);
    }

    public function test_list_deals_returns_own_company_for_managers_and_filters(): void
    {
        $mine = $this->deal($this->company, 'Alpha', 'new');
        $this->deal($this->company, 'Beta', 'won');
        $this->deal($this->other, 'Foreign', 'new');
        $t = $this->bearerFor($this->manager);

        $all = $this->toolJson($this->callTool($t, 'list_deals'));
        $this->assertSame(2, $all['total']);
        $this->assertNotContains('Foreign', array_column($all['items'], 'title'));

        $one = $this->toolJson($this->callTool($t, 'list_deals', ['stage' => 'new']));
        $this->assertSame([$mine], array_column($one['items'], 'id'));
        $this->assertEquals(5000, $one['items'][0]['value']);
    }

    public function test_move_deal_stage(): void
    {
        $id = $this->deal($this->company);
        $t = $this->bearerFor($this->manager);

        $out = $this->toolJson($this->callTool($t, 'move_deal_stage', ['id' => $id, 'stage' => 'won']));

        $this->assertSame('won', $out['stage']);
        $this->assertSame('won', $out['status']);
        $this->assertDatabaseHas('crm_deals', ['id' => $id, 'stage' => 'won', 'status' => 'won']);
        $this->assertNotNull(DB::table('crm_deals')->where('id', $id)->value('closed_at'));

        // lost needs a reason, like the portal
        $this->assertStringContainsString('why the deal was lost', $this->toolError($this->callTool($t, 'move_deal_stage', ['id' => $id, 'stage' => 'lost'])));
        $this->assertSame('lost', $this->toolJson($this->callTool($t, 'move_deal_stage', ['id' => $id, 'stage' => 'lost', 'lost_reason' => 'Too dear']))['stage']);
        $this->toolError($this->callTool($t, 'move_deal_stage', ['id' => $id, 'stage' => 'nonsense']));
    }

    public function test_move_deal_stage_refused_for_non_company_wide_staff_and_other_company(): void
    {
        $id = $this->deal($this->company);
        $theirs = $this->deal($this->other);

        $this->assertStringContainsString('company-wide', $this->toolError($this->callTool($this->bearerFor($this->staff), 'move_deal_stage', ['id' => $id, 'stage' => 'won'])));
        $this->assertSame('Not found.', $this->toolError($this->callTool($this->bearerFor($this->manager), 'move_deal_stage', ['id' => $theirs, 'stage' => 'won'])));
        $this->assertSame('new', DB::table('crm_deals')->where('id', $id)->value('stage'));
        $this->assertSame('new', DB::table('crm_deals')->where('id', $theirs)->value('stage'));
    }

    // ── tasks ──────────────────────────────────────────────────────────

    public function test_create_task_assigned_to_self_by_default(): void
    {
        $out = $this->toolJson($this->callTool($this->bearerFor($this->staff), 'create_task', ['title' => 'Call Asha', 'due_at' => '2026-12-20T10:00:00+05:30']));

        $this->assertSame($this->staff->id, $out['assigned_to']['id']);
        $this->assertSame('todo', $out['type']);
        $this->assertDatabaseHas('crm_tasks', ['id' => $out['id'], 'company_id' => $this->company, 'assigned_to' => $this->staff->id, 'created_by' => $this->staff->id, 'status' => 'open']);
    }

    public function test_create_task_can_assign_to_a_colleague_but_not_to_another_company(): void
    {
        $foreign = $this->makeUser($this->other, 'counsellor', ['tasks.view']);
        $t = $this->bearerFor($this->manager);

        $out = $this->toolJson($this->callTool($t, 'create_task', ['title' => 'For staff', 'assigned_to' => $this->staff->id]));
        $this->assertSame($this->staff->id, $out['assigned_to']['id']);

        $this->toolError($this->callTool($t, 'create_task', ['title' => 'For stranger', 'assigned_to' => $foreign->id]));
        $this->assertSame(0, DB::table('crm_tasks')->where('assigned_to', $foreign->id)->count());
    }

    public function test_create_task_needs_write_scope_and_permission(): void
    {
        $this->assertStringContainsString('permission to make changes', $this->toolError($this->callTool($this->bearerFor($this->staff, ['teamzo.read']), 'create_task', ['title' => 'x'])));

        $viewer = $this->makeUser($this->company, 'viewer', ['tasks.view']);
        $this->assertStringContainsString('permission', $this->toolError($this->callTool($this->bearerFor($viewer), 'create_task', ['title' => 'x'])));
        $this->assertSame(0, DB::table('crm_tasks')->count());
    }

    public function test_list_tasks_is_scoped_like_the_portal(): void
    {
        $mine = $this->task($this->company, 'Mine', $this->staff->id, $this->manager->id);
        $created = $this->task($this->company, 'Created by me', $this->manager->id, $this->staff->id);
        $this->task($this->company, 'Colleague', $this->manager->id, $this->manager->id);
        $this->task($this->other, 'Foreign', null, null);

        $own = $this->toolJson($this->callTool($this->bearerFor($this->staff), 'list_tasks'));
        $this->assertEqualsCanonicalizing([$mine, $created], array_column($own['items'], 'id'));

        $all = $this->toolJson($this->callTool($this->bearerFor($this->manager), 'list_tasks'));
        $this->assertSame(3, $all['total']);   // a monitor sees the company's tasks, never another company's

        $this->assertSame(2, $this->toolJson($this->callTool($this->bearerFor($this->manager), 'list_tasks', ['mine' => true]))['total']);
    }

    public function test_complete_task(): void
    {
        $id = $this->task($this->company, 'Call back', $this->staff->id, $this->manager->id);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->staff), 'complete_task', ['id' => $id]));

        $this->assertSame('done', $out['status']);
        $this->assertDatabaseHas('crm_tasks', ['id' => $id, 'status' => 'done']);
        $this->assertNotNull(DB::table('crm_tasks')->where('id', $id)->value('completed_at'));
    }

    public function test_complete_task_of_other_company_is_not_found(): void
    {
        $theirs = $this->task($this->other, 'Secret task', null, null);

        $text = $this->toolError($this->callTool($this->bearerFor($this->manager), 'complete_task', ['id' => $theirs]));

        $this->assertSame('Not found.', $text);
        $this->assertSame('open', DB::table('crm_tasks')->where('id', $theirs)->value('status'));
    }

    public function test_complete_task_of_a_colleague_is_not_found_for_narrow_staff(): void
    {
        $id = $this->task($this->company, 'Not yours', $this->manager->id, $this->manager->id);

        $this->assertSame('Not found.', $this->toolError($this->callTool($this->bearerFor($this->staff), 'complete_task', ['id' => $id])));
        $this->assertSame('open', DB::table('crm_tasks')->where('id', $id)->value('status'));
    }

    // ── calendar ───────────────────────────────────────────────────────

    public function test_list_events_in_range(): void
    {
        $inside = $this->event($this->company, 'Demo', '2026-12-18 10:00:00', '2026-12-18 11:00:00', $this->manager->id);
        $this->event($this->company, 'Later', '2027-02-01 10:00:00', '2027-02-01 11:00:00', $this->manager->id);
        $this->event($this->other, 'Foreign', '2026-12-18 10:00:00', '2026-12-18 11:00:00');

        $out = $this->toolJson($this->callTool($this->bearerFor($this->manager), 'list_events', ['from' => '2026-12-17', 'to' => '2026-12-20']));

        $this->assertSame(1, $out['total']);
        $this->assertSame($inside, $out['items'][0]['id']);
        $this->assertSame('Demo', $out['items'][0]['title']);
        $this->assertSame('scheduled', $out['items'][0]['status']);
    }

    public function test_list_events_without_view_all_shows_only_own(): void
    {
        $mine = $this->event($this->company, 'Mine', '2026-12-18 10:00:00', '2026-12-18 11:00:00', $this->staff->id);
        $this->event($this->company, 'Colleague', '2026-12-18 12:00:00', '2026-12-18 13:00:00', $this->manager->id, $this->manager->id);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->staff), 'list_events', ['from' => '2026-12-17', 'to' => '2026-12-20']));

        $this->assertSame([$mine], array_column($out['items'], 'id'));
    }

    public function test_create_event_books_for_the_caller_and_stores_in_company(): void
    {
        $contact = $this->crmContact($this->company);
        $lead = $this->crmLead($this->company, $contact, $this->staff->id);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->staff), 'create_event', ['title' => 'Demo call', 'start' => '2026-12-18T10:00:00+05:30', 'lead_id' => $lead]));

        $this->assertCount(1, $out['events']);
        $this->assertSame($this->staff->id, $out['events'][0]['assigned_to']['id']);
        $this->assertDatabaseHas('calendar_events', ['company_id' => $this->company, 'title' => 'Demo call', 'assigned_to' => $this->staff->id, 'created_by' => $this->staff->id, 'lead_id' => $lead, 'contact_id' => $contact]);
        $row = DB::table('calendar_events')->first();
        $this->assertSame(30 * 60, strtotime($row->ends_at) - strtotime($row->starts_at));   // end defaults to start + 30 minutes
    }

    public function test_create_event_with_attendees_books_each_and_refuses_clashes(): void
    {
        $t = $this->bearerFor($this->manager);

        $out = $this->toolJson($this->callTool($t, 'create_event', ['title' => 'Team sync', 'start' => '2026-12-18T10:00:00+05:30', 'end' => '2026-12-18T11:00:00+05:30', 'attendee_ids' => [$this->staff->id, $this->manager->id]]));
        $this->assertCount(2, $out['events']);
        $this->assertSame(2, DB::table('calendar_events')->count());

        $this->assertStringContainsString('already has something booked', $this->toolError($this->callTool($t, 'create_event', ['title' => 'Clash', 'start' => '2026-12-18T10:30:00+05:30', 'end' => '2026-12-18T11:30:00+05:30', 'attendee_ids' => [$this->staff->id]])));
        $this->assertSame(2, DB::table('calendar_events')->count());
    }

    public function test_create_event_failure_mid_loop_leaves_no_partial_bookings(): void
    {
        $calls = 0;
        $this->partialMock(\App\Modules\Calendar\Services\CalendarService::class, function ($m) use (&$calls) {
            $m->shouldReceive('book')->andReturnUsing(function ($company, array $data) use (&$calls) {
                if (++$calls === 2) throw new \RuntimeException('google sync blew up');
                return \App\Models\CalendarEvent::create(['company_id' => $company->id, 'status' => 'scheduled'] + \Illuminate\Support\Arr::only($data, ['title', 'type', 'starts_at', 'ends_at', 'assigned_to', 'created_by']));
            });
        });

        $this->toolError($this->callTool($this->bearerFor($this->manager), 'create_event', ['title' => 'Team sync', 'start' => '2026-12-18T10:00:00+05:30', 'attendee_ids' => [$this->staff->id, $this->manager->id]]));

        $this->assertSame(2, $calls);
        $this->assertSame(0, DB::table('calendar_events')->count(), 'the first attendee\'s booking must be rolled back');
    }

    public function test_list_events_refuses_a_span_over_92_days(): void
    {
        $t = $this->bearerFor($this->manager);

        $this->assertSame('Choose a range of at most 92 days.', $this->toolError($this->callTool($t, 'list_events', ['from' => '2026-01-01', 'to' => '2026-04-04'])));
        $this->assertSame('"to" must not be before "from".', $this->toolError($this->callTool($t, 'list_events', ['from' => '2026-02-01', 'to' => '2026-01-01'])));
        $this->toolJson($this->callTool($t, 'list_events', ['from' => '2026-01-01', 'to' => '2026-04-03']));   // exactly 92 days is fine
    }

    public function test_create_event_with_other_company_attendee_refused(): void
    {
        $foreign = $this->makeUser($this->other, 'counsellor', []);

        $this->toolError($this->callTool($this->bearerFor($this->manager), 'create_event', ['title' => 'Sneaky', 'start' => '2026-12-18T10:00:00+05:30', 'attendee_ids' => [$foreign->id]]));

        $this->assertSame(0, DB::table('calendar_events')->count());
    }

    public function test_create_event_for_a_colleague_needs_manage_all(): void
    {
        $text = $this->toolError($this->callTool($this->bearerFor($this->staff), 'create_event', ['title' => 'For boss', 'start' => '2026-12-18T10:00:00+05:30', 'attendee_ids' => [$this->manager->id]]));

        $this->assertSame('You can only book for yourself.', $text);
        $this->assertSame(0, DB::table('calendar_events')->count());
    }

    public function test_create_event_lead_must_be_visible_to_the_caller(): void
    {
        $theirsOther = $this->crmLead($this->other, $this->crmContact($this->other, '919800000111'));
        $colleagueLead = $this->crmLead($this->company, $this->crmContact($this->company, '919800000112'), $this->manager->id);
        $t = $this->bearerFor($this->staff);

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'create_event', ['title' => 'x', 'start' => '2026-12-18T10:00:00+05:30', 'lead_id' => $theirsOther])));
        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'create_event', ['title' => 'x', 'start' => '2026-12-18T10:00:00+05:30', 'lead_id' => $colleagueLead])));
        $this->assertSame(0, DB::table('calendar_events')->count());
    }

    public function test_create_event_refused_when_plan_has_no_calendar(): void
    {
        DB::table('plans')->update(['calendar_enabled' => false]);

        $this->assertStringContainsString('not available on your plan', $this->toolError($this->callTool($this->bearerFor($this->manager), 'create_event', ['title' => 'x', 'start' => '2026-12-18T10:00:00+05:30'])));
    }

    public function test_tasks_module_is_required_for_tasks_and_calendar_but_not_for_deals(): void
    {
        DB::table('plans')->update(['modules' => json_encode(['crm', 'ai_connector'])]);
        $t = $this->bearerFor($this->manager);

        $this->assertStringContainsString('not part of your plan', $this->toolError($this->callTool($t, 'list_tasks')));
        $this->assertStringContainsString('not part of your plan', $this->toolError($this->callTool($t, 'list_events')));
        $this->toolJson($this->callTool($t, 'list_deals'));
    }

    public function test_annotations_are_set(): void
    {
        $r = $this->withHeaders(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $this->bearerFor($this->manager)])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $tools = collect($r->json('result.tools'))->keyBy('name')->all();

        foreach (['list_deals', 'list_tasks', 'list_events'] as $n) {
            $this->assertTrue($tools[$n]['annotations']['readOnlyHint'], $n);
            $this->assertFalse($tools[$n]['annotations']['destructiveHint'], $n);
        }
        foreach (['move_deal_stage', 'create_task', 'complete_task', 'create_event'] as $n) {
            $this->assertArrayNotHasKey('readOnlyHint', $tools[$n]['annotations'], $n);
            $this->assertFalse($tools[$n]['annotations']['destructiveHint'], $n);
        }
    }
}
