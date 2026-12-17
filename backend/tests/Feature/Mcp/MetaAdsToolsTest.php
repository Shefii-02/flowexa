<?php

namespace Tests\Feature\Mcp;

use App\Models\McpToolCall;
use App\Models\MetaAdAccount;
use App\Models\User;
use App\Modules\MetaAds\Mcp\McpToolRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The 11 Meta Ads tools over /mcp, and the legacy POST /meta-ads/mcp endpoint that now delegates to the same classes. */
class MetaAdsToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    // On /mcp the campaign tools say "meta" (list_campaigns is the WhatsApp campaigns tool); the legacy endpoint keeps the old names.
    private const NAMES = [
        'list_ad_accounts', 'list_meta_campaigns', 'create_meta_campaign', 'set_meta_campaign_status', 'list_audience_sets', 'create_ad_set',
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
            $t->string('objective')->nullable(); $t->string('status')->default('PAUSED'); $t->string('meta_campaign_id')->nullable(); $t->unsignedBigInteger('created_by')->nullable();
            $t->string('buying_type')->nullable(); $t->boolean('special_ad_category')->default(false); $t->json('special_ad_categories')->nullable(); $t->json('special_ad_category_country')->nullable();
            $t->decimal('spend_cap', 12, 2)->nullable(); $t->json('meta_response')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('meta_insights', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('object_type'); $t->unsignedBigInteger('object_id'); $t->date('date');
            foreach (['impressions', 'reach', 'clicks', 'link_clicks', 'leads'] as $c) { $t->unsignedBigInteger($c)->default(0); }
            foreach (['spend', 'cost_per_lead', 'ctr', 'cpm'] as $c) { $t->decimal($c, 12, 4)->default(0); }
            $t->timestamps();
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
        return MetaAdAccount::forceCreate(['company_id' => $companyId, 'ad_account_id' => 'act_1', 'ad_account_name' => $name, 'currency' => 'INR', 'access_token' => 'tok_test'])->id;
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

        $old = ['list_meta_campaigns' => 'list_campaigns', 'create_meta_campaign' => 'create_campaign', 'set_meta_campaign_status' => 'set_campaign_status'];
        $legacy = array_map(fn ($n) => $old[$n] ?? $n, self::NAMES);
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

        $text = $this->toolError($this->callTool($this->bearerFor($this->manager, ['teamzo.read']), 'create_meta_campaign', ['account_id' => $acc, 'name' => 'X', 'objective' => 'REACH']));

        $this->assertStringContainsString('permission to make changes', $text);
        $this->assertSame(0, DB::table('meta_campaigns')->count());
        Http::assertNothingSent();
    }

    public function test_viewer_cannot_use_write_tool_but_can_read(): void
    {
        $acc = $this->account($this->company);
        $this->campaign($this->company, $acc);
        $t = $this->bearerFor($this->viewer);

        $this->assertCount(1, $this->toolJson($this->callTool($t, 'list_meta_campaigns'))['items']);
        $this->toolError($this->callTool($t, 'set_meta_campaign_status', ['campaign_id' => 1, 'status' => 'ACTIVE']));
    }

    public function test_starting_ad_spend_needs_the_send_permission(): void
    {
        $a = $this->account($this->company);
        $c = $this->campaign($this->company, $a, 'Mine');

        // write is enough to pause or archive, but not to set a campaign ACTIVE: that starts real spend
        $err = $this->toolError($this->callTool($this->bearerFor($this->manager, ['teamzo.read', 'teamzo.write']), 'set_meta_campaign_status', ['campaign_id' => $c, 'status' => 'ACTIVE']));
        $this->assertStringContainsString('send', strtolower($err));
    }

    public function test_list_tools_return_only_own_company(): void
    {
        $a = $this->account($this->company);
        $this->campaign($this->company, $a, 'Mine');
        $this->campaign($this->other, $this->account($this->other), 'Foreign');
        $t = $this->bearerFor($this->manager);

        $this->assertSame(['Mine'], array_column($this->toolJson($this->callTool($t, 'list_meta_campaigns'))['items'], 'name'));
        $this->assertCount(1, $this->toolJson($this->callTool($t, 'list_ad_accounts'))['items']);
    }

    public function test_meta_ads_campaign_of_other_company_not_found(): void
    {
        $foreign = $this->campaign($this->other, $this->account($this->other), 'Foreign');
        $t = $this->bearerFor($this->manager, ['teamzo.read', 'teamzo.write', 'teamzo.send']);
        Http::fake();

        foreach (['get_campaign_insights', 'sync_campaign_insights', 'set_meta_campaign_status'] as $tool) {
            $text = $this->toolError($this->callTool($t, $tool, ['campaign_id' => $foreign, 'status' => 'ACTIVE']));
            $this->assertSame('Not found.', $text, $tool);
        }
        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'create_meta_campaign', ['account_id' => $this->account($this->other), 'name' => 'X', 'objective' => 'REACH'])));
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

        $this->assertSame(['A'], array_column($this->toolJson($this->callTool($t, 'list_ad_accounts'))['items'], 'ad_account_name'));
        $this->assertSame(['CampA'], array_column($this->toolJson($this->callTool($t, 'list_meta_campaigns'))['items'], 'name'));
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

    // ── paging ─────────────────────────────────────────────────────────

    public function test_list_tools_page_with_cursor_and_limit_on_mcp(): void
    {
        $a = $this->account($this->company);
        foreach (range(1, 3) as $i) { $this->campaign($this->company, $a, "C{$i}"); }
        $t = $this->bearerFor($this->manager);

        $p1 = $this->toolJson($this->callTool($t, 'list_meta_campaigns', ['limit' => 2]));
        $this->assertSame(['C3', 'C2'], array_column($p1['items'], 'name'));
        $this->assertSame(3, $p1['total']);
        $this->assertNotNull($p1['next_cursor']);

        $p2 = $this->toolJson($this->callTool($t, 'list_meta_campaigns', ['limit' => 2, 'cursor' => $p1['next_cursor']]));
        $this->assertSame(['C1'], array_column($p2['items'], 'name'));
        $this->assertNull($p2['next_cursor']);
    }

    public function test_old_endpoint_returns_plain_capped_lists(): void
    {
        $a = $this->account($this->company);
        foreach (range(1, 60) as $i) { $this->campaign($this->company, $a, "C{$i}"); }
        $this->actingAs($this->manager);
        $reg = app(McpToolRegistry::class);

        $all = json_decode($reg->call('list_campaigns', [])['content'][0]['text'], true);
        $this->assertCount(50, $all);
        $this->assertArrayHasKey('name', $all[0]);
        $this->assertCount(5, json_decode($reg->call('list_campaigns', ['limit' => 5])['content'][0]['text'], true));
        $this->assertCount(50, json_decode($reg->call('list_campaigns', ['limit' => 500])['content'][0]['text'], true));
    }

    // ── happy paths through the service layer ──────────────────────────

    public function test_create_campaign_calls_graph_and_returns_campaign_fields(): void
    {
        $acc = $this->account($this->company);
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => '777'])]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->manager), 'create_meta_campaign', ['account_id' => $acc, 'name' => 'Spring sale', 'objective' => 'reach']));

        $this->assertEqualsCanonicalizing(['id', 'name', 'objective', 'status', 'meta_campaign_id'], array_keys($out));
        $this->assertSame('Spring sale', $out['name']);
        $this->assertSame('REACH', $out['objective']);
        $this->assertSame('PAUSED', $out['status']);
        $this->assertSame('777', $out['meta_campaign_id']);
        $this->assertDatabaseHas('meta_campaigns', ['id' => $out['id'], 'company_id' => $this->company, 'meta_ad_account_id' => $acc]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/act_1/campaigns') && $r['name'] === 'Spring sale' && $r['objective'] === 'REACH' && $r['status'] === 'PAUSED' && $r['special_ad_categories'] === ['NONE']);
    }

    public function test_set_campaign_status_calls_graph_and_returns_id_and_status(): void
    {
        $id = $this->campaign($this->company, $this->account($this->company));
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->manager, ['teamzo.read', 'teamzo.write', 'teamzo.send']), 'set_meta_campaign_status', ['campaign_id' => $id, 'status' => 'active']));

        $this->assertSame(['id' => $id, 'status' => 'ACTIVE'], $out);
        $this->assertSame('ACTIVE', DB::table('meta_campaigns')->where('id', $id)->value('status'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/123') && $r['status'] === 'ACTIVE');
    }

    public function test_get_campaign_insights_returns_stored_rows_in_old_shape(): void
    {
        $id = $this->campaign($this->company, $this->account($this->company));
        $row = fn (int $obj, string $date, int $clicks) => ['company_id' => $this->company, 'object_type' => 'campaign', 'object_id' => $obj, 'date' => $date,
            'impressions' => 1000, 'reach' => 800, 'clicks' => $clicks, 'link_clicks' => 7, 'spend' => 12.5, 'leads' => 3, 'cost_per_lead' => 4.1667, 'ctr' => 1.5, 'cpm' => 12.5,
            'created_at' => now(), 'updated_at' => now()];
        DB::table('meta_insights')->insert([
            $row($id, now()->subDays(2)->toDateString(), 20),
            $row($id, now()->subDays(1)->toDateString(), 30),
            $row($id, now()->subDays(90)->toDateString(), 99),   // outside the default 30 days
            $row($id + 1, now()->subDays(1)->toDateString(), 55), // another campaign
        ]);
        Http::fake();

        $out = $this->toolJson($this->callTool($this->bearerFor($this->viewer), 'get_campaign_insights', ['campaign_id' => $id]));

        $this->assertSame([20, 30], array_column($out, 'clicks'));
        $this->assertEqualsCanonicalizing(['date', 'impressions', 'reach', 'clicks', 'link_clicks', 'spend', 'leads', 'cost_per_lead', 'ctr', 'cpm'], array_keys($out[0]));
        Http::assertNothingSent();
    }

    // ── user-facing service errors (not the generic "unexpected error") ──

    public function test_create_ad_set_without_targeting_returns_the_real_message(): void
    {
        $id = $this->campaign($this->company, $this->account($this->company));
        Http::fake();
        $msg = 'An ad set needs a targeting spec or a valid audience set.';

        $text = $this->toolError($this->callTool($this->bearerFor($this->manager), 'create_ad_set', [
            'campaign_id' => $id, 'name' => 'Set', 'daily_budget' => 500, 'audience_set_id' => 999,
        ]));

        $this->assertSame($msg, $text);
        $row = McpToolCall::where('tool', 'create_ad_set')->firstOrFail();
        $this->assertFalse((bool) $row->ok);
        $this->assertSame($msg, $row->error);
        Http::assertNothingSent();
    }

    public function test_legacy_endpoint_also_returns_the_real_message(): void
    {
        $id = $this->campaign($this->company, $this->account($this->company));
        $this->actingAs($this->manager);

        $out = app(McpToolRegistry::class)->call('create_ad_set', ['campaign_id' => $id, 'name' => 'Set', 'daily_budget' => 500, 'audience_set_id' => 999]);

        $this->assertTrue($out['isError']);
        $this->assertSame('An ad set needs a targeting spec or a valid audience set.', $out['content'][0]['text']);
    }

    public function test_meta_graph_refusal_text_reaches_the_user(): void
    {
        $id = $this->campaign($this->company, $this->account($this->company));
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid parameter: budget too low', 'code' => 100]], 400)]);

        $text = $this->toolError($this->callTool($this->bearerFor($this->manager, ['teamzo.read', 'teamzo.write', 'teamzo.send']), 'set_meta_campaign_status', ['campaign_id' => $id, 'status' => 'active']));

        $this->assertSame('Invalid parameter: budget too low', $text);
        $this->assertSame('PAUSED', DB::table('meta_campaigns')->where('id', $id)->value('status'));
    }

    public function test_planner_without_ai_provider_returns_the_real_message(): void
    {
        $acc = $this->account($this->company);
        $this->mock(\App\Modules\WaChat\Services\Rag\LlmClient::class, fn ($m) => $m->shouldReceive('chat')->andReturn(null));

        $text = $this->toolError($this->callTool($this->bearerFor($this->manager), 'plan_campaign_with_ai', ['account_id' => $acc, 'goal' => 'leads']));

        $this->assertStringStartsWith('The AI provider is not configured', $text);
    }

    public function test_other_exceptions_stay_generic(): void
    {
        $id = $this->campaign($this->company, $this->account($this->company));
        $this->mock(\App\Modules\MetaAds\Services\MetaAdsService::class, fn ($m) => $m->shouldReceive('updateCampaignStatus')->andThrow(new \RuntimeException('SQLSTATE secret detail')));

        $text = $this->toolError($this->callTool($this->bearerFor($this->manager, ['teamzo.read', 'teamzo.write', 'teamzo.send']), 'set_meta_campaign_status', ['campaign_id' => $id, 'status' => 'active']));

        $this->assertStringNotContainsString('SQLSTATE', $text);
        $this->assertSame('Unexpected error', McpToolCall::where('tool', 'set_meta_campaign_status')->value('error'));
    }

    public function test_old_campaign_tool_names_only_on_legacy_endpoint(): void
    {
        $names = array_column($this->rpc($this->bearerFor($this->manager), 'tools/list')->json('result.tools'), 'name');
        $this->assertNotContains('create_campaign', $names);
        $this->assertNotContains('set_campaign_status', $names);

        $id = $this->campaign($this->company, $this->account($this->company));
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $this->actingAs($this->manager);
        $out = app(McpToolRegistry::class)->call('set_campaign_status', ['campaign_id' => $id, 'status' => 'ACTIVE']);
        $this->assertArrayNotHasKey('isError', $out);
        $this->assertSame('ACTIVE', DB::table('meta_campaigns')->where('id', $id)->value('status'));
    }

    // ── the real legacy HTTP route ─────────────────────────────────────

    public function test_old_endpoint_over_http_with_jwt(): void
    {
        $acc = $this->account($this->company);
        $this->campaign($this->company, $acc, 'Spring');
        // the portal's request logger writes to this table; the shape is irrelevant here
        Schema::create('api_request_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('actor_role')->nullable();
            $t->string('method')->nullable(); $t->text('path')->nullable(); $t->string('route_name')->nullable(); $t->integer('status_code')->nullable(); $t->integer('duration_ms')->nullable();
            $t->string('ip')->nullable(); $t->text('user_agent')->nullable(); $t->string('client')->nullable(); $t->text('request_summary')->nullable(); $t->text('response_summary')->nullable();
            $t->boolean('is_error')->default(false); $t->timestamp('created_at')->nullable();
        });
        Schema::create('platform_settings', function (Blueprint $t) { $t->id(); $t->string('key')->unique(); $t->text('value')->nullable(); $t->timestamps(); });
        $jwt = \PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth::fromUser($this->manager);

        $r = $this->withoutMiddleware(['module.gate', 'screen.gate', 'company.active'])
            ->withHeaders(['Authorization' => 'Bearer ' . $jwt, 'Accept' => 'application/json'])
            ->postJson('/api/v1/meta-ads/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'list_campaigns', 'arguments' => (object) []]]);

        $r->assertOk();
        $this->assertSame(7, $r->json('id'));
        $this->assertNotTrue($r->json('result.isError'));
        $this->assertSame('Spring', json_decode($r->json('result.content.0.text'), true)[0]['name']);
        $this->assertNull(McpToolCall::where('tool', 'list_meta_campaigns')->value('grant_id'));
        $this->assertSame('Meta Ads MCP (legacy)', McpToolCall::where('tool', 'list_meta_campaigns')->value('client_name'));
    }
}
