<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** search_contacts, get_contact, create_contact over real /mcp calls. */
class ContactToolsTest extends TestCase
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
        $this->admin = $this->makeUser($this->company, 'manager', ['contacts.view', 'contacts.manage', 'leads.view', 'leads.view_all']);
    }

    public function test_search_contacts_scoped(): void
    {
        $mine = $this->crmContact($this->company, '919811110001', 'Asha Buyer');
        $this->crmContact($this->company, '919811110002', 'Someone Else');
        $this->crmContact($this->other, '919811110003', 'Asha Foreign');
        $t = $this->bearerFor($this->admin);

        $all = $this->toolJson($this->callTool($t, 'search_contacts'));
        $this->assertSame(2, $all['total']);

        $out = $this->toolJson($this->callTool($t, 'search_contacts', ['query' => 'Asha']));
        $this->assertSame([$mine], array_column($out['items'], 'id'));
        $this->assertSame('Asha Buyer', $out['items'][0]['name']);
        $this->assertSame('919811110001', $out['items'][0]['phone']);
        $this->assertStringStartsWith(rtrim(config('app.frontend_url'), '/') . '/crm/contacts', $out['items'][0]['url']);
    }

    public function test_search_contacts_pages(): void
    {
        foreach (range(1, 3) as $i) { $this->crmContact($this->company, "91981111010{$i}", "C{$i}"); }
        $t = $this->bearerFor($this->admin);

        $p1 = $this->toolJson($this->callTool($t, 'search_contacts', ['limit' => 2]));
        $this->assertCount(2, $p1['items']);
        $p2 = $this->toolJson($this->callTool($t, 'search_contacts', ['limit' => 2, 'cursor' => $p1['next_cursor']]));
        $this->assertCount(1, $p2['items']);
        $this->assertNull($p2['next_cursor']);
    }

    public function test_salesperson_without_view_all_sees_contacts_of_own_leads_and_ones_they_added(): void
    {
        $staff = $this->makeUser($this->company, 'counsellor', ['contacts.view', 'leads.view']);
        $ownLead = $this->crmContact($this->company, '919811110201', 'Has My Lead');
        $this->crmLead($this->company, $ownLead, $staff->id);
        $added = $this->crmContact($this->company, '919811110202', 'I Added');
        DB::table('contacts')->where('id', $added)->update(['created_by' => $staff->id]);
        $this->crmContact($this->company, '919811110203', 'Not Mine');

        $out = $this->toolJson($this->callTool($this->bearerFor($staff), 'search_contacts'));

        $this->assertEqualsCanonicalizing([$ownLead, $added], array_column($out['items'], 'id'));
    }

    public function test_get_contact_and_other_company_is_not_found(): void
    {
        $id = $this->crmContact($this->company, '919811110301', 'Asha');
        $this->crmLead($this->company, $id);
        $theirs = $this->crmContact($this->other, '919811110302', 'Foreign');
        $t = $this->bearerFor($this->admin);

        $out = $this->toolJson($this->callTool($t, 'get_contact', ['id' => $id]));
        $this->assertSame('Asha', $out['name']);
        $this->assertCount(1, $out['leads']);
        $this->assertSame('new', $out['leads'][0]['stage']);

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'get_contact', ['id' => $theirs])));


    }

    public function test_create_contact(): void
    {
        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin), 'create_contact', ['phone' => '+91 98111 10401', 'name' => 'New Person', 'email' => 'n@x.test']));

        $this->assertSame('919811110401', $out['phone']);
        $this->assertDatabaseHas('contacts', ['id' => $out['id'], 'company_id' => $this->company, 'name' => 'New Person', 'email' => 'n@x.test', 'created_by' => $this->admin->id]);

        // the same number again is refused with the portal's sentence, nothing new saved
        $this->assertStringContainsString('already', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin), 'create_contact', ['phone' => '919811110401']))));
        $this->assertSame(1, DB::table('contacts')->count());
    }

    public function test_create_contact_needs_write_scope_and_manage_permission_and_plan_room(): void
    {
        $this->assertStringContainsString('permission to make changes', $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'create_contact', ['phone' => '919811110501'])));

        $viewer = $this->makeUser($this->company, 'viewer', ['contacts.view']);
        $this->assertStringContainsString('permission', $this->toolError($this->callTool($this->bearerFor($viewer), 'create_contact', ['phone' => '919811110502'])));

        DB::table('plans')->update(['max_contacts' => 1]);
        $this->crmContact($this->company, '919811110503');
        $this->assertStringContainsString('Limit exceeded', $this->toolError($this->callTool($this->bearerFor($this->admin), 'create_contact', ['phone' => '919811110504'])));
        $this->assertSame(1, DB::table('contacts')->count());
    }

    public function test_contact_tools_listed_with_annotations(): void
    {
        $r = $this->withHeaders(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $this->bearerFor($this->admin)])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $tools = collect($r->assertOk()->json('result.tools'))->keyBy('name');

        $this->assertTrue($tools['search_contacts']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['get_contact']['annotations']['readOnlyHint']);
        foreach (['search_contacts', 'get_contact', 'create_contact'] as $n) {
            $this->assertFalse($tools[$n]['annotations']['destructiveHint'], $n);
        }
    }
}
