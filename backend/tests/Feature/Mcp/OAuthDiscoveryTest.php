<?php

namespace Tests\Feature\Mcp;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OAuthDiscoveryTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Schema::create('mcp_oauth_clients', function (Blueprint $t) {
            $t->id(); $t->string('client_id', 64)->unique(); $t->string('name', 150);
            $t->json('redirect_uris'); $t->string('created_ip', 45)->nullable(); $t->timestamps();
        });
        $this->base = rtrim(config('app.url'), '/');
    }

    public function test_protected_resource_metadata(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource')->assertOk()->assertExactJson([
            'resource' => $this->base . '/mcp',
            'authorization_servers' => [$this->base],
            'scopes_supported' => ['teamzo.read', 'teamzo.write', 'teamzo.send', 'teamzo.delete'],
        ]);
    }

    public function test_authorization_server_metadata(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertExactJson([
            'issuer' => $this->base,
            'authorization_endpoint' => $this->base . '/oauth/authorize',
            'token_endpoint' => $this->base . '/oauth/token',
            'registration_endpoint' => $this->base . '/oauth/register',
            'revocation_endpoint' => $this->base . '/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['teamzo.read', 'teamzo.write', 'teamzo.send', 'teamzo.delete'],
        ]);
    }

    public function test_register_accepts_https_and_localhost(): void
    {
        $r = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'http://localhost:33418/callback'],
        ])->assertCreated()->assertJsonPath('token_endpoint_auth_method', 'none')->assertJsonPath('client_name', 'Claude');
        $this->assertSame(32, strlen($r->json('client_id')));
        $this->assertDatabaseHas('mcp_oauth_clients', ['client_id' => $r->json('client_id')]);
    }

    public function test_register_defaults_name(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://a.example/cb']])
            ->assertCreated()->assertJsonPath('client_name', 'AI app');
    }

    public function test_register_rejects_http_non_localhost(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['http://evil.com/cb']])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_register_rejects_missing_uris(): void
    {
        $this->postJson('/oauth/register', [])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_register_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/oauth/register', ['redirect_uris' => ['https://a.example/cb']])->assertCreated();
        }
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://a.example/cb']])->assertStatus(429);
    }
}
