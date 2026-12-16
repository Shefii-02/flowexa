<?php

namespace Tests\Feature\Mcp;

use App\Mcp\OAuth\McpOAuthService;
use App\Models\Company;
use App\Models\McpOAuthGrant;
use App\Models\Role;
use App\Models\User;
use App\Support\Entitlements;
use App\Support\SecurityPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class OAuthFlowTest extends TestCase
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Entitlements::forget();
        SecurityPolicy::forget();

        Schema::create('plans', function (Blueprint $t) {
            $t->id(); $t->string('name')->nullable(); $t->json('modules')->nullable(); $t->json('complimentary')->nullable();
            $t->json('lead_assign_methods')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('companies', function (Blueprint $t) {
            $t->id(); $t->string('name')->nullable(); $t->unsignedBigInteger('plan_id')->nullable(); $t->json('security_policy')->nullable();
            $t->boolean('ai_connectors_enabled')->default(false); $t->string('status')->nullable();
            $t->timestamp('trial_ends_at')->nullable(); $t->timestamp('plan_expires_at')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('role_id')->nullable();
            $t->string('name')->nullable(); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->boolean('is_active')->default(true); $t->timestamp('sessions_revoked_at')->nullable();
            $t->boolean('portal_access')->default(true); $t->boolean('mobile_access')->default(true); $t->boolean('ai_access')->default(true);
            $t->rememberToken(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('audit_logs', function (Blueprint $t) {   // the user observer writes here
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('module')->nullable();
            $t->string('action')->nullable(); $t->string('summary')->nullable(); $t->json('meta')->nullable(); $t->string('ip')->nullable(); $t->timestamp('created_at')->nullable();
        });
        Schema::create('mcp_oauth_clients', function (Blueprint $t) {
            $t->id(); $t->string('client_id', 64)->unique(); $t->string('name', 150);
            $t->json('redirect_uris'); $t->string('created_ip', 45)->nullable(); $t->timestamps();
        });
        Schema::create('mcp_oauth_codes', function (Blueprint $t) {
            $t->id(); $t->string('code_hash', 64)->unique(); $t->string('client_id', 64)->index();
            $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('company_id'); $t->string('redirect_uri', 500);
            $t->string('code_challenge', 128); $t->json('scopes'); $t->timestamp('expires_at'); $t->timestamp('used_at')->nullable(); $t->timestamps();
        });
        Schema::create('mcp_oauth_grants', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->unsignedBigInteger('company_id')->index();
            $t->string('client_id', 64)->index(); $t->string('client_name', 150); $t->json('scopes');
            $t->string('access_hash', 64)->nullable()->index(); $t->timestamp('access_expires_at')->nullable();
            $t->string('refresh_hash', 64)->nullable()->unique(); $t->timestamp('refresh_expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable(); $t->timestamp('revoked_at')->nullable();
            $t->string('prev_refresh_hash', 64)->nullable()->index(); $t->timestamp('rotated_at')->nullable(); $t->timestamps();
        });
        Schema::create('mcp_tool_calls', function (Blueprint $t) {
            $t->id(); $t->string('kind', 20)->default('tool_call'); $t->unsignedBigInteger('grant_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('client_name', 150)->nullable();
            $t->string('module', 40)->nullable(); $t->string('tool', 80)->nullable(); $t->json('arguments')->nullable();
            $t->string('result_summary', 500)->nullable(); $t->boolean('ok')->default(true); $t->string('error', 500)->nullable();
            $t->unsignedInteger('duration_ms')->nullable(); $t->timestamp('created_at')->nullable();
        });

        // No plan = trial = every module allowed (Entitlements convention).
        $this->company = Company::forceCreate(['name' => 'Acme', 'ai_connectors_enabled' => true]);
        $role = Role::forceCreate(['company_id' => $this->company->id, 'name' => 'staff']);
        $this->user = User::forceCreate(['company_id' => $this->company->id, 'role_id' => $role->id, 'name' => 'Asha', 'email' => 'a@x.test', 'is_active' => true])->fresh();
    }

    // ── helpers ────────────────────────────────────────────────────────────
    private function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return [$verifier, $challenge];
    }

    private function register(): string
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]])->assertCreated()->json('client_id');
    }

    private function jwt(?User $u = null): array
    {
        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($u ?? $this->user), 'Accept' => 'application/json'];
    }

    private function approve(string $clientId, string $challenge, array $scopes = ['teamzo.read', 'teamzo.write'], array $over = [])
    {
        return $this->withHeaders($this->jwt())->postJson('/api/v1/oauth/approve', $over + [
            'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256', 'state' => 'st-123', 'scopes' => $scopes,
        ]);
    }

    /** Runs register → approve and returns [clientId, code, verifier]. */
    private function codeFor(array $scopes = ['teamzo.read', 'teamzo.write']): array
    {
        $clientId = $this->register();
        [$verifier, $challenge] = $this->pkce();
        $redirect = $this->approve($clientId, $challenge, $scopes)->assertOk()->json('redirect');
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $q);
        $this->assertSame('st-123', $q['state']);
        return [$clientId, $q['code'], $verifier];
    }

    private function exchange(string $code, string $clientId, string $verifier, string $redirect = self::REDIRECT)
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId,
            'redirect_uri' => $redirect, 'code_verifier' => $verifier,
        ]);
    }

    private function refresh(string $refreshToken, string $clientId)
    {
        return $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $clientId]);
    }

    private function tokens(): array
    {
        [$clientId, $code, $verifier] = $this->codeFor();
        return [$clientId, $this->exchange($code, $clientId, $verifier)->assertOk()->json()];
    }

    private function service(): McpOAuthService { return app(McpOAuthService::class); }

    // ── code flow ──────────────────────────────────────────────────────────
    public function test_full_code_flow_issues_tokens(): void
    {
        [$clientId, $code, $verifier] = $this->codeFor(['teamzo.read', 'teamzo.write']);
        $r = $this->exchange($code, $clientId, $verifier)->assertOk();

        $this->assertStringStartsWith('tzm_', $r->json('access_token'));
        $this->assertStringStartsWith('tzm_', $r->json('refresh_token'));
        $this->assertSame('Bearer', $r->json('token_type'));
        $this->assertSame(3600, $r->json('expires_in'));
        $this->assertSame('teamzo.read teamzo.write', $r->json('scope'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));

        $grant = $this->service()->resolveAccessToken($r->json('access_token'));
        $this->assertNotNull($grant);
        $this->assertSame($this->user->id, (int) $grant->user_id);
        $this->assertSame($this->company->id, (int) $grant->company_id);

        // only hashes are stored
        $this->assertDatabaseMissing('mcp_oauth_grants', ['access_hash' => $r->json('access_token')]);
        $this->assertDatabaseHas('mcp_oauth_grants', ['access_hash' => hash('sha256', $r->json('access_token'))]);
        $this->assertDatabaseHas('mcp_oauth_codes', ['code_hash' => hash('sha256', $code)]);
    }

    public function test_approve_writes_connected_activity_and_always_includes_read(): void
    {
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge, ['teamzo.send'])->assertOk();

        $grant = McpOAuthGrant::firstOrFail();
        $this->assertSame(['teamzo.read', 'teamzo.send'], $grant->scopes);
        $this->assertDatabaseHas('mcp_tool_calls', [
            'kind' => 'connected', 'grant_id' => $grant->id, 'user_id' => $this->user->id,
            'company_id' => $this->company->id, 'client_name' => 'Claude',
        ]);
    }

    public function test_approve_rejects_unknown_scope(): void
    {
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge, ['teamzo.read', 'teamzo.admin'])->assertStatus(422);
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
    }

    public function test_approve_rejects_unregistered_redirect(): void
    {
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge, ['teamzo.read'], ['redirect_uri' => 'https://evil.example/cb'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
    }

    public function test_approve_revalidates_pkce(): void
    {
        $clientId = $this->register();
        $this->approve($clientId, 'short')->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge, ['teamzo.read'], ['code_challenge_method' => 'plain'])->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
    }

    public function test_reconnect_replaces_grant_row(): void
    {
        $clientId = $this->register();
        [, $c1] = $this->pkce();
        [, $c2] = $this->pkce();
        $this->approve($clientId, $c1)->assertOk();
        $this->approve($clientId, $c2, ['teamzo.read'])->assertOk();
        $this->assertDatabaseCount('mcp_oauth_grants', 1);
        $this->assertSame(['teamzo.read'], McpOAuthGrant::first()->scopes);
    }

    public function test_wrong_verifier_is_invalid_grant(): void
    {
        [$clientId, $code] = $this->codeFor();
        [$otherVerifier] = $this->pkce();
        $this->exchange($code, $clientId, $otherVerifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_code_is_single_use(): void
    {
        [$clientId, $code, $verifier] = $this->codeFor();
        $this->exchange($code, $clientId, $verifier)->assertOk();
        $this->exchange($code, $clientId, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_code_replay_revokes_issued_tokens(): void
    {
        [$clientId, $code, $verifier] = $this->codeFor();
        $t = $this->exchange($code, $clientId, $verifier)->assertOk()->json();
        $this->exchange($code, $clientId, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertNull($this->service()->resolveAccessToken($t['access_token']));
        $grant = McpOAuthGrant::firstOrFail();
        $this->assertNotNull($grant->revoked_at);
        $this->assertDatabaseHas('mcp_tool_calls', ['kind' => 'revoked', 'grant_id' => $grant->id]);
        $this->refresh($t['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_code_expires_after_60s(): void
    {
        [$clientId, $code, $verifier] = $this->codeFor();
        $this->travel(61)->seconds();
        $this->exchange($code, $clientId, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_redirect_uri_mismatch_is_invalid_grant(): void
    {
        [$clientId, $code, $verifier] = $this->codeFor();
        $this->exchange($code, $clientId, $verifier, 'https://claude.ai/other')->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_client_id_mismatch_is_invalid_grant(): void
    {
        [, $code, $verifier] = $this->codeFor();
        $other = $this->register();
        $this->exchange($code, $other, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_token_endpoint_errors_are_json(): void
    {
        $this->post('/oauth/token', ['grant_type' => 'password'])->assertStatus(400)
            ->assertExactJson(['error' => 'unsupported_grant_type', 'error_description' => 'Only authorization_code and refresh_token are supported.']);
        $this->post('/oauth/token', ['grant_type' => 'authorization_code'])->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'code' => ['x'], 'client_id' => 'a', 'redirect_uri' => 'b', 'code_verifier' => 'c'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    }

    public function test_token_endpoint_rate_limit_is_json_not_html(): void
    {
        for ($i = 0; $i < 60; $i++) { $this->post('/oauth/token', ['grant_type' => 'x'])->assertStatus(400); }
        $r = $this->post('/oauth/token', ['grant_type' => 'x'])->assertStatus(429);
        $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'));
    }

    // ── refresh ────────────────────────────────────────────────────────────
    public function test_refresh_rotates(): void
    {
        [$clientId, $t1] = $this->tokens();
        $t2 = $this->refresh($t1['refresh_token'], $clientId)->assertOk()->json();

        $this->assertNotSame($t1['refresh_token'], $t2['refresh_token']);
        $this->assertNotSame($t1['access_token'], $t2['access_token']);
        $this->assertSame(3600, $t2['expires_in']);
        $this->assertSame('teamzo.read teamzo.write', $t2['scope']);
        $this->assertNull($this->service()->resolveAccessToken($t1['access_token']));
        $this->assertNotNull($this->service()->resolveAccessToken($t2['access_token']));
    }

    public function test_reused_refresh_token_revokes_grant(): void
    {
        [$clientId, $t1] = $this->tokens();
        $t2 = $this->refresh($t1['refresh_token'], $clientId)->assertOk()->json();

        $this->travel(31)->seconds();   // past the parallel-refresh grace
        $this->refresh($t1['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $grant = McpOAuthGrant::firstOrFail();
        $this->assertNotNull($grant->revoked_at);
        $this->assertNull($this->service()->resolveAccessToken($t2['access_token']));
        $this->refresh($t2['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertDatabaseHas('mcp_tool_calls', ['kind' => 'revoked', 'grant_id' => $grant->id]);
    }

    public function test_parallel_refresh_within_grace_does_not_revoke(): void
    {
        [$clientId, $t1] = $this->tokens();
        $t2 = $this->refresh($t1['refresh_token'], $clientId)->assertOk()->json();

        $this->travel(29)->seconds();
        $this->refresh($t1['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $grant = McpOAuthGrant::firstOrFail();
        $this->assertNull($grant->revoked_at);
        $this->assertNotNull($this->service()->resolveAccessToken($t2['access_token']));
        $this->assertDatabaseMissing('mcp_tool_calls', ['kind' => 'revoked']);
        $this->refresh($t2['refresh_token'], $clientId)->assertOk();
    }

    public function test_reuse_after_grace_revokes(): void
    {
        [$clientId, $t1] = $this->tokens();
        $t2 = $this->refresh($t1['refresh_token'], $clientId)->assertOk()->json();
        $rotated = McpOAuthGrant::firstOrFail();
        $this->assertNotNull($rotated->rotated_at);
        $this->assertSame(McpOAuthService::hash($t1['refresh_token']), $rotated->prev_refresh_hash);

        $this->travel(31)->seconds();
        $this->refresh($t1['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertNotNull(McpOAuthGrant::firstOrFail()->revoked_at);
        $this->assertNull($this->service()->resolveAccessToken($t2['access_token']));
    }

    public function test_refresh_with_wrong_client_is_invalid_grant(): void
    {
        [, $t1] = $this->tokens();
        $this->refresh($t1['refresh_token'], $this->register())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_access_token_expires_after_an_hour(): void
    {
        [, $t1] = $this->tokens();
        $this->travel(3601)->seconds();
        $this->assertNull($this->service()->resolveAccessToken($t1['access_token']));
    }

    // ── revoke ─────────────────────────────────────────────────────────────
    public function test_revoke_endpoint_revokes_grant_and_logs(): void
    {
        [, $t1] = $this->tokens();
        $this->post('/oauth/revoke', ['token' => $t1['refresh_token']])->assertOk();

        $grant = McpOAuthGrant::firstOrFail();
        $this->assertNotNull($grant->revoked_at);
        $this->assertNull($this->service()->resolveAccessToken($t1['access_token']));
        $this->assertDatabaseHas('mcp_tool_calls', ['kind' => 'revoked', 'grant_id' => $grant->id]);

        // unknown tokens are accepted silently (RFC 7009)
        $this->post('/oauth/revoke', ['token' => 'tzm_nope'])->assertOk();

        // raw tokens never reach the log
        $log = json_encode(DB::table('mcp_tool_calls')->get());
        $this->assertStringNotContainsString($t1['refresh_token'], $log);
        $this->assertStringNotContainsString($t1['access_token'], $log);
    }

    // ── consent refusals ───────────────────────────────────────────────────
    public function test_approve_refused_when_company_switch_off(): void
    {
        $this->company->forceFill(['ai_connectors_enabled' => false])->save();
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge)->assertStatus(403)->assertJsonPath('error_code', 'ai_connectors_disabled');
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
    }

    public function test_approve_refused_when_company_locked(): void
    {
        $this->company->forceFill(['status' => 'suspended'])->save();
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge)->assertStatus(403)->assertJsonPath('error_code', 'company_inactive');
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
        $this->assertDatabaseCount('mcp_oauth_grants', 0);
    }

    public function test_approve_refused_when_plan_expired_past_grace(): void
    {
        $this->company->forceFill(['status' => 'active', 'plan_expires_at' => now()->subDays(30)])->save();
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge)->assertStatus(403)->assertJsonPath('error_code', 'company_inactive');
    }

    public function test_approve_refused_when_ai_access_off(): void
    {
        $this->user->forceFill(['ai_access' => false])->save();
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge)->assertStatus(403)->assertJsonPath('error_code', 'ai_access_disabled');
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
    }

    public function test_approve_refused_when_plan_lacks_ai_connector(): void
    {
        $planId = DB::table('plans')->insertGetId(['name' => 'Basic', 'modules' => json_encode(['leads'])]);
        $this->company->forceFill(['plan_id' => $planId])->save();
        Entitlements::forget();
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $this->approve($clientId, $challenge)->assertStatus(403)->assertJsonPath('error_code', 'module_not_available');
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
    }

    public function test_approve_requires_jwt(): void
    {
        $this->postJson('/api/v1/oauth/approve', [])->assertStatus(401);
    }

    public function test_deny_redirects_with_access_denied(): void
    {
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $r = $this->withHeaders($this->jwt())->postJson('/api/v1/oauth/deny', [
            'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'st-9',
        ])->assertOk();
        $this->assertSame(self::REDIRECT . '?error=access_denied&state=st-9', $r->json('redirect'));
    }

    public function test_client_lookup_for_consent_screen(): void
    {
        $clientId = $this->register();
        $this->withHeaders($this->jwt())->getJson('/api/v1/oauth/client?client_id=' . $clientId)
            ->assertOk()->assertExactJson(['client_name' => 'Claude', 'redirect_host' => 'claude.ai']);
        $this->withHeaders($this->jwt())->getJson('/api/v1/oauth/client?client_id=nope')->assertStatus(404);
    }

    // ── authorize ──────────────────────────────────────────────────────────
    public function test_authorize_redirects_to_spa_with_query(): void
    {
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $q = ['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256', 'state' => 'abc', 'scope' => 'teamzo.read teamzo.write'];
        $r = $this->get('/oauth/authorize?' . http_build_query($q))->assertRedirect();

        $loc = $r->headers->get('Location');
        $this->assertStringStartsWith(rtrim(config('app.frontend_url'), '/') . '/connect/authorize?', $loc);
        parse_str((string) parse_url($loc, PHP_URL_QUERY), $got);
        $this->assertSame($q, $got);
    }

    public function test_authorize_with_unregistered_redirect_does_not_redirect(): void
    {
        $clientId = $this->register();
        [, $challenge] = $this->pkce();
        $r = $this->get('/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://evil.example/cb',
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'abc']));
        $r->assertStatus(400);
        $this->assertStringStartsWith('text/plain', (string) $r->headers->get('Content-Type'));
        $this->assertNull($r->headers->get('Location'));
        $this->assertStringNotContainsString('evil.example', $r->getContent());
    }

    public function test_authorize_with_unknown_client_is_400(): void
    {
        $this->get('/oauth/authorize?client_id=nope&redirect_uri=' . urlencode(self::REDIRECT))->assertStatus(400);
    }

    public function test_authorize_without_pkce_redirects_error_to_client(): void
    {
        $clientId = $this->register();
        $r = $this->get('/oauth/authorize?' . http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'state' => 'abc']));
        $r->assertRedirect();
        $loc = $r->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT . '?', $loc);
        parse_str((string) parse_url($loc, PHP_URL_QUERY), $got);
        $this->assertSame('invalid_request', $got['error']);
        $this->assertSame('abc', $got['state']);
    }
}
