<?php

namespace Tests\Feature\Mcp;

use App\Mcp\TeamzoTool;
use App\Models\McpOAuthGrant;
use App\Models\McpToolCall;
use App\Models\McpToolSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

/** Every TeamzoTool runs the same gates, in order, on every call, and logs the call. */
class TeamzoToolGateTest extends TestCase
{
    use BuildsGateTables;

    private int $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createGateTables();
        GateProbeTool::$throw = null; GateProbeTool::$ran = false;
        $this->company = $this->makeCompany($this->makePlan(['leads']));
        $this->user = $this->makeUser($this->company, 'staff', ['leads.manage']);
    }

    private function invokeTool(?McpOAuthGrant $grant, array $args = []): Response
    {
        $grant ? request()->attributes->set('mcp_grant', $grant) : request()->attributes->remove('mcp_grant');
        return (new GateProbeTool())->handle(new Request($args));
    }

    private function lastLog(): McpToolCall { return McpToolCall::latest('id')->firstOrFail(); }

    public function test_success_runs_tool_and_wraps_array_as_json(): void
    {
        $r = $this->invokeTool($this->makeGrant($this->user, ['teamzo.read', 'teamzo.write']), ['name' => 'x']);
        $this->assertFalse($r->isError());
        $this->assertSame(['ran_as' => $this->user->id, 'name' => 'x'], json_decode((string) $r->content(), true));
    }

    public function test_read_only_grant_refused_for_write_tool(): void
    {
        $r = $this->invokeTool($this->makeGrant($this->user, ['teamzo.read']));
        $this->assertTrue($r->isError());
        $this->assertStringContainsString('permission to make changes', (string) $r->content());
        $this->assertFalse(GateProbeTool::$ran);
    }

    public function test_send_scope_refused_with_send_message(): void
    {
        $tool = new class extends GateProbeTool { protected string $scope = 'teamzo.send'; };
        request()->attributes->set('mcp_grant', $this->makeGrant($this->user, ['teamzo.read', 'teamzo.write']));
        $r = $tool->handle(new Request([]));
        $this->assertTrue($r->isError());
        $this->assertStringContainsString('send messages', (string) $r->content());
    }

    public function test_module_not_in_plan_refused(): void
    {
        DB::table('plans')->update(['modules' => json_encode(['contacts'])]);
        $r = $this->invokeTool($this->makeGrant($this->user, ['teamzo.write']));
        $this->assertTrue($r->isError());
        $this->assertStringContainsString('is not part of your plan', (string) $r->content());
    }

    public function test_permission_missing_refused(): void
    {
        $u = $this->makeUser($this->company, 'staff', ['leads.view']);
        $r = $this->invokeTool($this->makeGrant($u, ['teamzo.write']));
        $this->assertTrue($r->isError());
        $this->assertSame('You do not have permission to perform this action.', (string) $r->content());
    }

    public function test_permission_removed_after_connect_refused_on_next_call(): void
    {
        $grant = $this->makeGrant($this->user, ['teamzo.write']);
        $this->assertFalse($this->invokeTool($grant)->isError());

        DB::table('roles')->where('id', $this->user->role_id)->update(['permissions' => json_encode(['leads.view'])]);

        $r = $this->invokeTool($grant);
        $this->assertTrue($r->isError(), 'the same grant must be refused once the role loses the permission');
        $this->assertStringContainsString('do not have permission', (string) $r->content());
    }

    public function test_plan_limit_refused(): void
    {
        DB::table('plans')->update(['max_contacts' => 0]);
        $tool = new class extends GateProbeTool { protected ?string $planLimit = 'contacts'; };
        request()->attributes->set('mcp_grant', $this->makeGrant($this->user, ['teamzo.write']));
        $r = $tool->handle(new Request([]));
        $this->assertTrue($r->isError());
        $this->assertStringContainsString('Limit exceeded', (string) $r->content());
    }

    public function test_tool_switched_off_for_company_refused(): void
    {
        $grant = $this->makeGrant($this->user, ['teamzo.write']);
        $this->assertFalse($this->invokeTool($grant)->isError());
        McpToolSetting::forceCreate(['company_id' => $this->company, 'tool' => 'gate_probe', 'enabled' => false]);

        $r = $this->invokeTool($grant);
        $this->assertTrue($r->isError());
        $this->assertSame('This feature is switched off for your company.', (string) $r->content());
        $this->assertSame('This feature is switched off for your company.', $this->lastLog()->error);
    }

    public function test_switch_off_seen_even_when_settings_were_memoised(): void
    {
        $grant = $this->makeGrant($this->user, ['teamzo.write']);
        $this->assertFalse($this->invokeTool($grant)->isError());   // memoises the (empty) settings for the company
        DB::table('mcp_tool_settings')->insert(['company_id' => $this->company, 'tool' => 'gate_probe', 'enabled' => false]);   // no model event
        $this->assertTrue($this->invokeTool($grant)->isError());
    }

    public function test_missing_grant_refused(): void
    {
        $r = $this->invokeTool(null);
        $this->assertTrue($r->isError());
        $this->assertFalse(GateProbeTool::$ran);
        $this->assertFalse($this->lastLog()->ok);
    }

    public function test_success_logs_tool_call_with_redacted_args(): void
    {
        $grant = $this->makeGrant($this->user, ['teamzo.write']);
        $this->invokeTool($grant, ['name' => 'x', 'api_key' => 'sk-live-123']);
        $log = $this->lastLog();
        $this->assertSame('tool_call', $log->kind);
        $this->assertSame('leads', $log->module);
        $this->assertSame('gate_probe', $log->tool);
        $this->assertSame(['name' => 'x', 'api_key' => '***'], $log->arguments);
        $this->assertTrue($log->ok);
        $this->assertNull($log->error);
        $this->assertSame($grant->id, (int) $log->grant_id);
        $this->assertSame($this->user->id, (int) $log->user_id);
        $this->assertSame($this->company, (int) $log->company_id);
        $this->assertSame('Claude', $log->client_name);
        $this->assertNotNull($log->duration_ms);
    }

    public function test_refusal_is_logged_with_its_message(): void
    {
        $this->invokeTool($this->makeGrant($this->user, ['teamzo.read']));
        $log = $this->lastLog();
        $this->assertFalse($log->ok);
        $this->assertStringContainsString('permission to make changes', $log->error);
    }

    public function test_model_not_found_becomes_not_found(): void
    {
        GateProbeTool::$throw = (new ModelNotFoundException())->setModel(User::class, [99]);
        $r = $this->invokeTool($this->makeGrant($this->user, ['teamzo.write']));
        $this->assertTrue($r->isError());
        $this->assertSame('Not found.', (string) $r->content());
        $this->assertSame('Not found.', $this->lastLog()->error);
    }

    public function test_unexpected_error_is_generic_and_never_leaks(): void
    {
        GateProbeTool::$throw = new \RuntimeException('SQLSTATE secret table xyz');
        $r = $this->invokeTool($this->makeGrant($this->user, ['teamzo.write']));
        $this->assertTrue($r->isError());
        $this->assertStringNotContainsString('SQLSTATE', (string) $r->content());
        $this->assertSame('Unexpected error', $this->lastLog()->error);
    }

    public function test_public_getters_for_catalogue(): void
    {
        $t = new GateProbeTool();
        $this->assertSame('gate_probe', $t->name());
        $this->assertSame('teamzo.write', $t->scope());
        $this->assertSame('leads', $t->moduleKey());
        $this->assertSame(['leads.manage'], $t->permissions());
    }

    public function test_plan_limit_cache_cleared_each_call(): void
    {
        $bonus = new \ReflectionProperty(\App\Support\PlanLimits::class, 'bonus');
        $bonus->setValue(null, ['stale' => 99]);
        $this->invokeTool($this->makeGrant($this->user, ['teamzo.read', 'teamzo.write']));
        $this->assertSame([], $bonus->getValue());
    }

    public function test_page_and_paginated_helpers(): void
    {
        $t = new GateProbeTool();
        $this->assertSame(['page' => 1, 'per_page' => 20], $t->pageFor(new Request([])));
        $this->assertSame(['page' => 3, 'per_page' => 50], $t->pageFor(new Request(['cursor' => base64_encode('3'), 'limit' => 500])));
        $this->assertSame(['page' => 1, 'per_page' => 1], $t->pageFor(new Request(['cursor' => 'garbage!', 'limit' => 0])));
        $this->assertSame(['page' => 1, 'per_page' => 20], $t->pageFor(new Request(['cursor' => ['x' => 1]])));
        $this->assertSame(['page' => 1, 'per_page' => 20], $t->pageFor(new Request(['cursor' => 3])));

        $p = new LengthAwarePaginator([['id' => 1], ['id' => 2]], 5, 2, 1);
        $out = $t->paginatedFor($p, fn ($row) => ['n' => $row['id']]);
        $this->assertSame(['items' => [['n' => 1], ['n' => 2]], 'next_cursor' => base64_encode('2'), 'total' => 5], $out);
        $last = new LengthAwarePaginator([['id' => 5]], 5, 2, 3);
        $this->assertNull($t->paginatedFor($last, fn ($r) => $r)['next_cursor']);

        config(['app.frontend_url' => 'https://app.teamzo.io/']);
        $this->assertSame('https://app.teamzo.io/leads/7', $t->portalUrlFor('/leads/7'));
    }
}

/** A write tool in the leads module that needs leads.manage: the shape most later tools have. */
class GateProbeTool extends TeamzoTool
{
    public static ?\Throwable $throw = null;
    public static bool $ran = false;

    protected string $name = 'gate_probe';
    protected string $description = 'Test tool.';
    protected string $scope = 'teamzo.write';
    protected ?string $module = 'leads';
    protected array $permissions = ['leads.manage'];

    protected function run(Request $request, User $user): array|Response
    {
        self::$ran = true;
        if (self::$throw) { throw self::$throw; }
        return ['ran_as' => $user->id] + $request->all();
    }

    public function pageFor(Request $r): array { return $this->page($r); }
    public function paginatedFor(LengthAwarePaginator $p, callable $shape): array { return $this->paginated($p, $shape); }
    public function portalUrlFor(string $path): string { return $this->portalUrl($path); }
}
