<?php

namespace Tests\Feature\Mcp;

use App\Models\McpToolCall;
use App\Models\User;
use App\Modules\MetaAds\Mcp\McpToolRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The 12 Meta Ads tools over /mcp, and the legacy POST /meta-ads/mcp endpoint that now delegates to the same classes. */
class MetaAdsToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    // On /mcp the campaign list is list_meta_campaigns (list_campaigns is the WhatsApp campaigns tool); the legacy endpoint still says list_campaigns.
    private const NAMES = [
        'list_ad_accounts', 'list_meta_campaigns', 'create_campaign', 'set_campaign_status', 'list_audience_sets', 'create_ad_set',
        'get_campaign_insights', 'sync_campaign_insights', 'plan_campaign_with_ai', 'list_lead_forms', 'list_recent_leads',
    ];

    private int $company;
    private int $other;
    private User $manager;
    private User $viewer;   // meta_ads.view only
    private User $nobody;   // no meta ads permission

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->createCrmTables();
        Schema::create('meta_ad_accounts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('ad_account_id')->nullable(); $t->string('ad_account_name')->nullable();
            $t->string('currency')->nullable(); $t->boolean('is_default')->default(false); $t->string('account_status')->nullable(); $t->text('access_token')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('meta_campaigns', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('meta_ad_account_id')->nullable(); $t->string('name');
            $t->string('objective')->nullable(); $t->string('status')->default('PAUSED'); $t->string('meta_campaign_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('meta_audience_sets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->integer('age_min')->nullable(); $t->integer('age_max')->nullable();
            $t->json('genders')->nullable(); $t->integer('use_count')->default(0); $t->integer('reach_min')->nullable(); $t->integer('reach_max')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('meta_lead_forms', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('meta_form_id')->nullable(); $t->string('name'); $t->string('status')->nullable();
            $t->integer('leads_count')->default(0); $t->timestamps();
        });

        $plan = $this->makePlan(['meta_ads', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->other = $this->makeCompany($plan);
        $this->manager = $this->makeUser($this->company, 'admin', ['meta_ads.view', 'meta_ads.manage']);
        $this->viewer = $this->makeUser($this->company, 'viewer', ['meta_ads.view']);
        $this->nobody = $this->makeUser($this->company, 'nobody', ['leads.view']);
    }

    private function account(int $companyId, string $name = 'Main'): int
    {
        return DB::table('meta_ad_accounts')->insertGetId(['company_id' => $companyId, 'ad_account_id' => 'act_1', 'ad_account_name' => $name, 'currency' => 'INR', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function campaign(int $companyId, int $accountId, string $name = 'Spring', string $status = 'PAUSED'): int
    {
        return DB::table('meta_campaigns')->insertGetId(['company_id' => $companyId, 'meta_ad_account_id' => $accountId, 'name' => $name, 'status' => $status, 'meta_campaign_id' => '123', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function rpc(string $bearer, string $method, array $params = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $bearer])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    public function test_meta_ads_tools_listed_on_teamzo_server(): void
    {
        $r = $this->rpc($this->bearerFor($this->manager), 'tools/list');
        $names = array_column($r->json('result.tools'), 'name');

        foreach (self::NAMES as $n) {
            $this->assertContains($n, $names, "missing {$n}");
        }
        $this->assertCount(11, array_intersect(self::NAMES, $names));
    }

    public function test_old_endpoint_still_lists_same_tools(): void
    {
        $this->actingAs($this->manager);
        $tools = app(McpToolRegistry::class)->list();

        $legacy = array_map(fn ($n) => $n === 'list_meta_campaigns' ? 'list_campaigns' : $n, self::NAMES);
        $this->assertEqualsCanonicalizing($legacy, array_column($tools, 'name'));
        $create = collect($tools)->firstWhere('name', 'create_campaign');
        $this->assertSame(['account_id', 'name', 'objective'], $create['inputSchema']['required']);
        $this->assertArrayHasKey('special_ad_categories', $create['inputSchema']['properties']);
        $this->assertNotEmpty($create['description']);
    }

    public function test_create_campaign_needs_write(): void
    {
        $acc = $this->account($this->company);
        Http::fake();

        $text = $this->toolError($this->callTool($this->bearerFor($this->manager, ['teamzo.read']), 'create_campaign', ['account_id' => $acc, 'name' => 'X', 'objective' => 'REACH']));

        $this->assertStringContainsString('permission to make changes', $text);
        $this->assertSame(0, DB::table('meta_campaigns')->count());
        Http::assertNothingSent();
    }

    public function test_viewer_cannot_use_write_tool_but_can_read(): void
    {
        $acc = $this->account($this->company);
        $this->campaign($this->company, $acc);
        $t = $this->bearerFor($this->viewer);

        $this->assertCount(1, $this->toolJson($this->callTool($t, 'list_meta_campaigns')));
        $this->toolError($this->callTool($t, 'set_campaign_status', ['campaign_id' => 1, 'status' => 'ACTIVE']));
    }

    public function test_list_tools_return_only_own_company(): void
    {
        $a = $this->account($this->company);
        $this->campaign($this->company, $a, 'Mine');
        $this->campaign($this->other, $this->account($this->other), 'Foreign');
        $t = $this->bearerFor($this->manager);

        $this->assertSame(['Mine'], array_column($this->toolJson($this->callTool($t, 'list_meta_campaigns')), 'name'));
        $this->assertCount(1, $this->toolJson($this->callTool($t, 'list_ad_accounts')));
    }

    public function test_meta_ads_campaign_of_other_company_not_found(): void
    {
        $foreign = $this->campaign($this->other, $this->account($this->other), 'Foreign');
        $t = $this->bearerFor($this->manager);
        Http::fake();

        foreach (['get_campaign_insights', 'sync_campaign_insights', 'set_campaign_status'] as $tool) {
            $text = $this->toolError($this->callTool($t, $tool, ['campaign_id' => $foreign, 'status' => 'ACTIVE']));
            $this->assertSame('Not found.', $text, $tool);
        }
        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'create_campaign', ['account_id' => $this->account($this->other), 'name' => 'X', 'objective' => 'REACH'])));
        $this->assertSame('PAUSED', DB::table('meta_campaigns')->where('id', $foreign)->value('status'));
        Http::assertNothingSent();
    }

    public function test_staff_limited_to_assigned_ad_accounts(): void
    {
        $a = $this->account($this->company, 'A');
        $b = $this->account($this->company, 'B');
        $this->campaign($this->company, $a, 'CampA');
        $cb = $this->campaign($this->company, $b, 'CampB');
        DB::table('staff_account_access')->insert(['user_id' => $this->viewer->id, 'account_type' => 'meta_ads_account', 'account_id' => $a]);
        $t = $this->bearerFor($this->viewer);

        $this->assertSame(['A'], array_column($this->toolJson($this->callTool($t, 'list_ad_accounts')), 'ad_account_name'));
        $this->assertSame(['CampA'], array_column($this->toolJson($this->callTool($t, 'list_meta_campaigns')), 'name'));
        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'get_campaign_insights', ['campaign_id' => $cb])));
    }

    public function test_old_endpoint_runs_through_gates_and_logs_as_legacy(): void
    {
        $acc = $this->account($this->company);
        $this->campaign($this->company, $acc, 'Spring');
        $this->actingAs($this->manager);

        $out = app(McpToolRegistry::class)->call('list_campaigns', []);

        $this->assertArrayNotHasKey('isError', $out);
        $this->assertSame('Spring', json_decode($out['content'][0]['text'], true)[0]['name']);
        $row = McpToolCall::where('tool', 'list_meta_campaigns')->firstOrFail();
        $this->assertNull($row->grant_id);
        $this->assertSame('Meta Ads MCP (legacy)', $row->client_name);
        $this->assertSame($this->manager->id, (int) $row->user_id);
        $this->assertSame(0, DB::table('mcp_oauth_grants')->count(), 'the legacy grant is never persisted');
    }

    public function test_old_endpoint_enforces_permissions(): void
    {
        $acc = $this->account($this->company);
        $this->campaign($this->company, $acc, 'Spring');
        $this->actingAs($this->nobody);
        $reg = app(McpToolRegistry::class);

        $out = $reg->call('list_campaigns', []);
        $this->assertTrue($out['isError']);
        $this->assertStringNotContainsString('Spring', $out['content'][0]['text']);

        // A viewer can read but not write, even though the legacy grant carries the write scope.
        $this->actingAs($this->viewer);
        $out = $reg->call('set_campaign_status', ['campaign_id' => 1, 'status' => 'ACTIVE']);
        $this->assertTrue($out['isError']);
        $this->assertSame('PAUSED', DB::table('meta_campaigns')->value('status'));

        $this->assertTrue($reg->call('nope', [])['isError']);
    }
}
