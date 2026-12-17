<?php

namespace Tests\Feature\Mcp;

use App\Mcp\OAuth\McpOAuthService;
use App\Mcp\TeamzoServer;
use App\Mcp\TeamzoTool;
use App\Models\McpOAuthGrant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Request;
use Tests\TestCase;

/** The /mcp endpoint: bearer-token auth (every policy re-read per request), the TeamzoServer, tools/list hiding and whoami. */
class McpAuthTest extends TestCase
{
    use BuildsGateTables;

    private int $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createGateTables();
        $this->company = $this->makeCompany($this->makePlan(['leads', 'ai_connector']));
        $this->user = $this->makeUser($this->company, 'staff', ['leads.view']);
    }

    /** A grant with a live access token; returns [grant, plain token]. */
    private function token(?User $u = null, array $scopes = ['teamzo.read', 'teamzo.write'], string $clientId = 'c1'): array
    {
        $u ??= $this->user;
        $plain = 'tzm_' . bin2hex(random_bytes(24));
        $grant = McpOAuthGrant::forceCreate([
            'user_id' => $u->id, 'company_id' => $u->company_id, 'client_id' => $clientId, 'client_name' => 'Claude', 'scopes' => $scopes,
            'access_hash' => McpOAuthService::hash($plain), 'access_expires_at' => now()->addHour(),
        ]);
        return [$grant, $plain];
    }

    private function rpc(?string $token, string $method, array $params = [], string $uri = '/mcp'): TestResponse
    {
        $headers = ['Accept' => 'application/json, text/event-stream'];
        if ($token !== null) { $headers['Authorization'] = 'Bearer ' . $token; }
        return $this->withHeaders($headers)->postJson($uri, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params ? ['params' => $params] : []));
    }

    private function toolNames(TestResponse $r): array
    {
        return array_column($r->assertOk()->json('result.tools'), 'name');
    }

    // ── 401 ────────────────────────────────────────────────────────────────
    public function test_no_token_401_with_resource_metadata_header(): void
    {
        config(['app.url' => 'https://api.teamzo.io']);
        $r = $this->rpc(null, 'tools/list')->assertStatus(401);
        $this->assertSame('Bearer resource_metadata="https://api.teamzo.io/.well-known/oauth-protected-resource"', $r->headers->get('WWW-Authenticate'));
        $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'));
        $r->assertJsonPath('error_code', 'token_missing');
    }

    public function test_bad_expired_or_revoked_token_is_401(): void
    {
        $this->rpc('tzm_nope', 'tools/list')->assertStatus(401)->assertJsonPath('error_code', 'token_invalid')->assertHeader('WWW-Authenticate');

        [$grant, $t] = $this->token();
        $grant->forceFill(['access_expires_at' => now()->subSecond()])->save();
        $this->rpc($t, 'tools/list')->assertStatus(401);

        [$grant2, $t2] = $this->token(clientId: 'c2');
        $grant2->forceFill(['revoked_at' => now()])->save();
        $this->rpc($t2, 'tools/list')->assertStatus(401);
    }

    // ── tools/list and whoami ──────────────────────────────────────────────
    public function test_valid_token_tools_list_includes_whoami(): void
    {
        [$grant, $t] = $this->token();
        $this->assertContains('whoami', $this->toolNames($this->rpc($t, 'tools/list')));
        $this->assertNotNull($grant->fresh()->last_used_at);
    }

    public function test_server_identity_and_instructions(): void
    {
        [, $t] = $this->token();
        $r = $this->rpc($t, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']])->assertOk();
        $r->assertJsonPath('result.serverInfo.name', 'teamzo')->assertJsonPath('result.serverInfo.version', '1.0.0');
        $this->assertSame(
            'Tools for managing this Teamzo company: leads, contacts, WhatsApp chats, CRM deals, tasks, calendar, campaigns, analytics and HR. You act as the signed-in user with their permissions. Deleting needs the separate delete permission on the connection. For WA Cloud and other registry areas call list_resources first, then use list_items / get_item / create_item / update_item / delete_item / run_item_action.',
            $r->json('result.instructions'),
        );
    }

    public function test_tools_list_hides_tools_switched_off_for_company(): void
    {
        Mcp::web('/mcp-probe', ProbeServer::class)->middleware(['mcp.auth', 'throttle:mcp']);
        [, $t] = $this->token();

        $this->assertEqualsCanonicalizing(['whoami', 'auth_probe'], $this->toolNames($this->rpc($t, 'tools/list', [], '/mcp-probe')));

        DB::table('mcp_tool_settings')->insert([
            ['company_id' => $this->company, 'tool' => 'auth_probe', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $this->company, 'tool' => 'whoami', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame(['whoami'], $this->toolNames($this->rpc($t, 'tools/list', [], '/mcp-probe')));

        // Calling the hidden tool is refused with the switched-off sentence; whoami still answers.
        $r = $this->rpc($t, 'tools/call', ['name' => 'auth_probe', 'arguments' => (object) []], '/mcp-probe')->assertOk();
        $this->assertTrue($r->json('result.isError'));
        $this->assertSame(TeamzoTool::MSG_SWITCHED_OFF, $r->json('result.content.0.text'));
        $w = $this->rpc($t, 'tools/call', ['name' => 'whoami', 'arguments' => (object) []], '/mcp-probe')->assertOk();
        $this->assertFalse($w->json('result.isError'));

        // Another company's switch does not affect this one.
        DB::table('mcp_tool_settings')->where('company_id', $this->company)->update(['company_id' => 999]);
        $this->assertEqualsCanonicalizing(['whoami', 'auth_probe'], $this->toolNames($this->rpc($t, 'tools/list', [], '/mcp-probe')));
    }

    public function test_whoami_returns_user_and_company(): void
    {
        [, $t] = $this->token(scopes: ['teamzo.read']);
        $r = $this->rpc($t, 'tools/call', ['name' => 'whoami', 'arguments' => (object) []])->assertOk();
        $this->assertFalse($r->json('result.isError'));
        $body = json_decode($r->json('result.content.0.text'), true);

        $this->assertSame(['id' => $this->user->id, 'name' => 'Asha', 'email' => $this->user->email, 'role' => 'staff'], $body['user']);
        $this->assertSame(['id' => $this->company, 'name' => 'Acme'], $body['company']);
        $this->assertSame(['teamzo.read'], $body['scopes']);
        $this->assertEqualsCanonicalizing(['leads', 'ai_connector'], $body['modules']);
        $this->assertDatabaseHas('mcp_tool_calls', ['kind' => 'tool_call', 'tool' => 'whoami', 'ok' => true, 'user_id' => $this->user->id]);
    }

    // ── refusals ───────────────────────────────────────────────────────────
    private function assertRefused(string $token, string $code): void
    {
        $r = $this->rpc($token, 'tools/list')->assertStatus(403)->assertJsonPath('error_code', $code);
        $this->assertIsString($r->json('message'));
    }

    public function test_inactive_user_refused(): void
    {
        [, $t] = $this->token();
        $this->rpc($t, 'tools/list')->assertOk();
        DB::table('users')->where('id', $this->user->id)->update(['is_active' => false]);
        $this->assertRefused($t, 'user_inactive');
    }

    public function test_company_switch_off_refused(): void
    {
        [, $t] = $this->token();
        $this->rpc($t, 'tools/list')->assertOk();
        DB::table('companies')->where('id', $this->company)->update(['ai_connectors_enabled' => false]);
        $this->assertRefused($t, 'ai_connectors_disabled');
    }

    public function test_ai_access_off_refused(): void
    {
        [, $t] = $this->token();
        $this->rpc($t, 'tools/list')->assertOk();
        DB::table('users')->where('id', $this->user->id)->update(['ai_access' => false]);
        $this->assertRefused($t, 'ai_access_disabled');
    }

    public function test_owner_passes_even_with_ai_access_off(): void
    {
        $owner = $this->makeUser($this->company, 'owner');
        DB::table('users')->where('id', $owner->id)->update(['ai_access' => false]);
        [, $t] = $this->token($owner);
        $this->rpc($t, 'tools/list')->assertOk();
    }

    public function test_grant_issued_before_sessions_revoked_at_refused(): void
    {
        [, $t] = $this->token();
        $this->rpc($t, 'tools/list')->assertOk();
        $this->travel(5)->seconds();
        DB::table('users')->where('id', $this->user->id)->update(['sessions_revoked_at' => now()]);
        $this->assertRefused($t, 'session_revoked');
    }

    public function test_grant_without_created_at_refused_after_sessions_revoked(): void
    {
        [$grant, $t] = $this->token();
        DB::table('mcp_oauth_grants')->where('id', $grant->id)->update(['created_at' => null]);
        $this->rpc($t, 'tools/list')->assertOk();   // no "log out everywhere" yet: nothing to compare against
        DB::table('users')->where('id', $this->user->id)->update(['sessions_revoked_at' => now()->subDay()]);
        $this->assertRefused($t, 'session_revoked');
    }

    public function test_reconnecting_after_sessions_revoked_works(): void
    {
        DB::table('users')->where('id', $this->user->id)->update(['sessions_revoked_at' => now()->subMinute()]);
        DB::table('mcp_oauth_clients')->insert(['client_id' => 'c1', 'name' => 'Claude', 'redirect_uris' => json_encode(['https://claude.ai/cb']), 'created_at' => now(), 'updated_at' => now()]);
        $old = McpOAuthGrant::forceCreate(['user_id' => $this->user->id, 'company_id' => $this->company, 'client_id' => 'c1', 'client_name' => 'Claude', 'scopes' => ['teamzo.read']]);
        $old->forceFill(['created_at' => now()->subHour()])->save();

        $this->travel(1)->seconds();
        $grant = app(McpOAuthService::class)->connect($this->user->fresh(), \App\Models\McpOAuthClient::where('client_id', 'c1')->firstOrFail(), ['teamzo.read']);
        $this->assertSame($old->id, $grant->id);
        $plain = 'tzm_' . bin2hex(random_bytes(24));
        $grant->forceFill(['access_hash' => McpOAuthService::hash($plain), 'access_expires_at' => now()->addHour()])->save();

        $this->rpc($plain, 'tools/list')->assertOk();
    }

    public function test_inactive_company_refused(): void
    {
        [, $t] = $this->token();
        $this->rpc($t, 'tools/list')->assertOk();
        DB::table('companies')->where('id', $this->company)->update(['status' => 'suspended']);
        $this->assertRefused($t, 'company_inactive');
        DB::table('companies')->where('id', $this->company)->update(['status' => 'active', 'plan_expires_at' => now()->subDays(30)]);
        $this->assertRefused($t, 'company_inactive');
    }

    public function test_module_ai_connector_not_in_plan_refused(): void
    {
        [, $t] = $this->token();
        $this->rpc($t, 'tools/list')->assertOk();
        $plan = DB::table('companies')->where('id', $this->company)->value('plan_id');
        DB::table('plans')->where('id', $plan)->update(['modules' => json_encode(['leads'])]);
        $this->assertRefused($t, 'module_not_available');
    }

    public function test_user_moved_to_another_company_is_401(): void
    {
        [, $t] = $this->token();
        $other = $this->makeCompany($this->makePlan());
        DB::table('users')->where('id', $this->user->id)->update(['company_id' => $other]);
        $this->rpc($t, 'tools/list')->assertStatus(401);
    }

    public function test_ip_allowlist_not_applied(): void
    {
        DB::table('companies')->where('id', $this->company)->update(['security_policy' => json_encode(['ip_allowlist' => ['10.9.9.9'], 'session_timeout_minutes' => 1])]);
        [, $t] = $this->token();
        $this->travel(10)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']);
        $this->rpc($t, 'tools/list')->assertOk();
    }

    // ── rate limit ─────────────────────────────────────────────────────────
    public function test_rate_limit_120_per_minute_per_grant_is_json(): void
    {
        [, $a] = $this->token();
        [, $b] = $this->token(clientId: 'c2');
        for ($i = 0; $i < 120; $i++) { $this->rpc($a, 'ping')->assertOk(); }
        $r = $this->rpc($a, 'ping')->assertStatus(429);
        $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'));
        $r->assertJsonPath('error_code', 'rate_limited');
        $this->rpc($b, 'ping')->assertOk();   // keyed by grant, not by IP
    }

    public function test_errors_on_mcp_route_are_json(): void
    {
        [, $t] = $this->token();
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $t])->get('/mcp');
        $this->assertContains($r->getStatusCode(), [401, 405]);
        $r2 = $this->withHeaders(['Authorization' => 'Bearer ' . $t])->call('PUT', '/mcp');
        $this->assertStringStartsWith('application/json', (string) $r2->headers->get('Content-Type'));
    }
}

/** TeamzoServer plus one ordinary tool, to show switched-off tools are hidden from tools/list. */
class ProbeServer extends TeamzoServer
{
    protected array $tools = [\App\Mcp\Tools\WhoAmI::class, AuthProbeTool::class];
}

class AuthProbeTool extends TeamzoTool
{
    protected string $name = 'auth_probe';
    protected string $description = 'Test tool.';

    protected function run(Request $request, User $user): array { return ['ok' => true]; }
}
