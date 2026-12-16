<?php

namespace Tests\Feature\Mcp;

use App\Jobs\NotifyLeadEvent;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** search_leads, get_lead, create_lead, update_lead_stage, assign_lead, add_lead_note over real /mcp calls. */
class LeadToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;
    private int $other;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        $this->createCrmTables();
        $plan = $this->makePlan(['leads', 'crm', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->other = $this->makeCompany($plan);
        foreach ([$this->company, $this->other] as $c) { DB::table('lead_assignment_rules')->insert(['company_id' => $c, 'auto_assign_enabled' => false]); }
        $this->admin = $this->makeUser($this->company, 'manager', ['leads.view', 'leads.manage', 'leads.view_all', 'contacts.view']);
    }

    private function leadFor(int $companyId, string $name, string $phone, ?int $assignedTo = null, string $stage = 'new'): int
    {
        return $this->crmLead($companyId, $this->crmContact($companyId, $phone, $name), $assignedTo, $stage);
    }

    public function test_search_leads_returns_own_company_only(): void
    {
        $mine = $this->leadFor($this->company, 'Asha Buyer', '919800000011');
        $this->leadFor($this->other, 'Other Co Buyer', '919800000012');

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'search_leads'));

        $this->assertSame(1, $out['total']);
        $this->assertSame($mine, $out['items'][0]['id']);
        $this->assertSame('Asha Buyer', $out['items'][0]['name']);
        $this->assertSame('919800000011', $out['items'][0]['phone']);
        $this->assertSame('new', $out['items'][0]['stage']);
        $this->assertSame(rtrim(config('app.frontend_url'), '/') . "/crm/leads/{$mine}", $out['items'][0]['url']);
        $this->assertNull($out['next_cursor']);
    }

    public function test_search_leads_filters_and_pages(): void
    {
        $this->leadFor($this->company, 'Alpha One', '919800000021');
        $this->leadFor($this->company, 'Beta Two', '919800000022', null, 'contacted');
        $this->leadFor($this->company, 'Alpha Three', '919800000023');
        $t = $this->bearerFor($this->admin);

        $this->assertSame(2, $this->toolJson($this->callTool($t, 'search_leads', ['query' => 'Alpha']))['total']);
        $this->assertSame(1, $this->toolJson($this->callTool($t, 'search_leads', ['stage' => 'contacted']))['total']);

        $p1 = $this->toolJson($this->callTool($t, 'search_leads', ['limit' => 2]));
        $this->assertCount(2, $p1['items']);
        $this->assertNotNull($p1['next_cursor']);
        $p2 = $this->toolJson($this->callTool($t, 'search_leads', ['limit' => 2, 'cursor' => $p1['next_cursor']]));
        $this->assertCount(1, $p2['items']);
        $this->assertNull($p2['next_cursor']);

        $this->assertStringContainsString('stage', $this->toolError($this->callTool($t, 'search_leads', ['stage' => 'nonsense'])));
    }

    public function test_get_lead_of_other_company_is_not_found(): void
    {
        $theirs = $this->leadFor($this->other, 'Secret Person', '919800000031');

        $text = $this->toolError($this->callTool($this->bearerFor($this->admin), 'get_lead', ['id' => $theirs]));

        $this->assertSame('Not found.', $text);
        $this->assertStringNotContainsString('Secret', $text);
    }

    public function test_get_lead_returns_details_and_recent_activity(): void
    {
        $id = $this->leadFor($this->company, 'Asha Buyer', '919800000041');
        DB::table('lead_events')->insert(['lead_id' => $id, 'company_id' => $this->company, 'user_id' => $this->admin->id, 'event' => 'note_added', 'payload' => json_encode(['content' => 'Called, wants a demo']), 'created_at' => now(), 'updated_at' => now()]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'get_lead', ['id' => $id]));

        $this->assertSame($id, $out['id']);
        $this->assertSame('note_added', $out['recent_activity'][0]['event']);
        $this->assertSame('Called, wants a demo', $out['recent_activity'][0]['note']);
    }

    public function test_staff_without_view_all_sees_only_own_leads(): void
    {
        $staff = $this->makeUser($this->company, 'counsellor', ['leads.view']);
        $colleague = $this->makeUser($this->company, 'counsellor2', ['leads.view']);
        $mine = $this->leadFor($this->company, 'My Lead', '919800000051', $staff->id);
        $theirs = $this->leadFor($this->company, 'Colleague Lead', '919800000052', $colleague->id);
        $this->leadFor($this->company, 'Nobody Lead', '919800000053');
        $t = $this->bearerFor($staff);

        $out = $this->toolJson($this->callTool($t, 'search_leads'));
        $this->assertSame([$mine], array_column($out['items'], 'id'));
        $this->assertSame(1, $out['total']);

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'get_lead', ['id' => $theirs])));
        $this->assertSame(1, $this->toolJson($this->callTool($t, 'get_lead', ['id' => $mine]))['id'] === $mine ? 1 : 0);
    }

    public function test_create_lead_creates_for_a_company_contact_and_logs_the_event(): void
    {
        $contact = $this->crmContact($this->company, '919800000061', 'New Person');

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'create_lead', ['contact_id' => $contact, 'notes' => 'Walk-in', 'priority' => 'high']));

        $this->assertSame('new', $out['stage']);
        $this->assertSame('high', $out['priority']);
        $this->assertSame('New Person', $out['name']);
        $this->assertDatabaseHas('leads', ['id' => $out['id'], 'company_id' => $this->company, 'contact_id' => $contact, 'notes' => 'Walk-in']);
        $this->assertDatabaseHas('lead_events', ['lead_id' => $out['id'], 'event' => 'lead_created']);

        // a second open lead for the same contact is refused with the portal's sentence
        $this->assertStringContainsString('already exists', $this->toolError($this->callTool($this->bearerFor($this->admin), 'create_lead', ['contact_id' => $contact])));
    }

    public function test_create_lead_refuses_a_contact_of_another_company(): void
    {
        $foreign = $this->crmContact($this->other, '919800000062', 'Foreign');

        $this->toolError($this->callTool($this->bearerFor($this->admin), 'create_lead', ['contact_id' => $foreign]));

        $this->assertSame(0, DB::table('leads')->count());
    }

    public function test_create_lead_by_narrow_staff_makes_them_the_owner(): void
    {
        $staff = $this->makeUser($this->company, 'counsellor', ['leads.view', 'leads.manage']);
        $contact = $this->crmContact($this->company, '919800000063');

        $out = $this->toolJson($this->callTool($this->bearerFor($staff), 'create_lead', ['contact_id' => $contact]));

        $this->assertSame($staff->id, $out['assigned_to']['id']);
    }

    public function test_create_lead_respects_plan_limit(): void
    {
        DB::table('plans')->update(['max_leads_per_month' => 1]);
        $this->leadFor($this->company, 'Existing', '919800000071');
        $contact = $this->crmContact($this->company, '919800000072');

        $text = $this->toolError($this->callTool($this->bearerFor($this->admin), 'create_lead', ['contact_id' => $contact]));

        $this->assertStringContainsString('Limit exceeded', $text);
        $this->assertSame(1, DB::table('leads')->count());
    }

    public function test_update_lead_stage_needs_write_scope(): void
    {
        $id = $this->leadFor($this->company, 'Asha', '919800000081');

        $text = $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'update_lead_stage', ['id' => $id, 'stage' => 'contacted']));

        $this->assertStringContainsString('permission to make changes', $text);
        $this->assertSame('new', DB::table('leads')->where('id', $id)->value('stage'));
    }

    public function test_update_lead_stage_moves_the_lead_and_validates_stage_and_reason(): void
    {
        $id = $this->leadFor($this->company, 'Asha', '919800000082');
        $t = $this->bearerFor($this->admin);

        $out = $this->toolJson($this->callTool($t, 'update_lead_stage', ['id' => $id, 'stage' => 'contacted']));
        $this->assertSame('contacted', $out['stage']);
        $this->assertDatabaseHas('lead_events', ['lead_id' => $id, 'event' => 'stage_changed']);

        $this->toolError($this->callTool($t, 'update_lead_stage', ['id' => $id, 'stage' => 'not_a_stage']));

        // closing as lost needs a reason, like the portal
        $this->assertStringContainsString('note is required', $this->toolError($this->callTool($t, 'update_lead_stage', ['id' => $id, 'stage' => 'lost'])));
        $this->assertSame('lost', $this->toolJson($this->callTool($t, 'update_lead_stage', ['id' => $id, 'stage' => 'lost', 'reason' => 'Bought elsewhere']))['stage']);
    }

    public function test_update_lead_stage_of_other_company_is_not_found(): void
    {
        $theirs = $this->leadFor($this->other, 'Secret', '919800000083');

        $this->assertSame('Not found.', $this->toolError($this->callTool($this->bearerFor($this->admin), 'update_lead_stage', ['id' => $theirs, 'stage' => 'contacted'])));
        $this->assertSame('new', DB::table('leads')->where('id', $theirs)->value('stage'));
    }

    public function test_assign_lead_records_assignment(): void
    {
        $staff = $this->makeUser($this->company, 'counsellor', ['leads.view']);
        $id = $this->leadFor($this->company, 'Asha', '919800000091');

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'assign_lead', ['id' => $id, 'user_id' => $staff->id]));

        $this->assertSame($staff->id, $out['assigned_to']['id']);
        $this->assertDatabaseHas('leads', ['id' => $id, 'assigned_to' => $staff->id, 'assigned_by' => $this->admin->id]);
        // LeadObserver fired, so the new owner is told
        Queue::assertPushed(NotifyLeadEvent::class, fn ($j) => (new \ReflectionProperty($j, 'kind'))->getValue($j) === 'assigned');
    }

    public function test_assign_lead_refuses_other_company_staff_and_narrow_users(): void
    {
        $id = $this->leadFor($this->company, 'Asha', '919800000092');
        $foreignStaff = $this->makeUser($this->other, 'counsellor', ['leads.view']);
        $this->toolError($this->callTool($this->bearerFor($this->admin), 'assign_lead', ['id' => $id, 'user_id' => $foreignStaff->id]));
        $this->assertNull(DB::table('leads')->where('id', $id)->value('assigned_to'));

        // leads.manage without view_all is not enough: assigning is company-wide in the portal (company.wide middleware)
        $narrow = $this->makeUser($this->company, 'counsellor2', ['leads.view', 'leads.manage']);
        $mate = $this->makeUser($this->company, 'counsellor3', ['leads.view']);
        $text = $this->toolError($this->callTool($this->bearerFor($narrow), 'assign_lead', ['id' => $id, 'user_id' => $mate->id]));
        $this->assertStringContainsString('company-wide', $text);
        $this->assertNull(DB::table('leads')->where('id', $id)->value('assigned_to'));
    }

    public function test_add_lead_note_writes_the_event(): void
    {
        $id = $this->leadFor($this->company, 'Asha', '919800000101');

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'add_lead_note', ['id' => $id, 'content' => 'Will pay Friday']));

        $this->assertTrue($out['added']);
        $row = DB::table('lead_events')->where('lead_id', $id)->where('event', 'note_added')->first();
        $this->assertSame(['content' => 'Will pay Friday'], json_decode($row->payload, true));
        $this->assertSame($this->admin->id, (int) $row->user_id);

        $theirs = $this->leadFor($this->other, 'Secret', '919800000102');
        $this->assertSame('Not found.', $this->toolError($this->callTool($this->bearerFor($this->admin), 'add_lead_note', ['id' => $theirs, 'content' => 'x'])));
    }

    public function test_tools_are_listed_with_annotations(): void
    {
        $r = $this->withHeaders(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $this->bearerFor($this->admin)])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $tools = collect($r->assertOk()->json('result.tools'))->keyBy('name');

        foreach (['search_leads', 'get_lead'] as $n) {
            $this->assertTrue($tools[$n]['annotations']['readOnlyHint'], $n);
        }
        foreach (['search_leads', 'get_lead', 'create_lead', 'update_lead_stage', 'assign_lead', 'add_lead_note'] as $n) {
            $this->assertFalse($tools[$n]['annotations']['destructiveHint'], $n);
        }
        $this->assertArrayNotHasKey('readOnlyHint', $tools['create_lead']['annotations']);
    }
}
