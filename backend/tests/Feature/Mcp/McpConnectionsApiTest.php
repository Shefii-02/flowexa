<?php

namespace Tests\Feature\Mcp;

use App\Mcp\OAuth\McpOAuthService;
use App\Models\McpOAuthGrant;
use App\Models\McpToolCall;
use App\Models\McpToolSetting;
use App\Models\User;
use App\Modules\Lead\Mcp\Tools\SearchLeads;
use App\Support\SecurityPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** The portal's AI-connections API: company switch, feature switches, connection lists / revoke, activity log + export, staff ai_access. */
class McpConnectionsApiTest extends TestCase
{
    use BuildsGateTables;

    private const BASE = '/api/v1/mcp-connections';

    private int $company;
    private int $otherCompany;
    private User $owner;
    private User $admin;
    private User $staff;
    private User $staff2;
    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SecurityPolicy::forget();
        $this->createGateTables();
        // the portal's request logger and its settings, and the company audit log (shape irrelevant here)
        Schema::create('api_request_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('actor_role')->nullable();
            $t->string('method')->nullable(); $t->text('path')->nullable(); $t->string('route_name')->nullable(); $t->integer('status_code')->nullable(); $t->integer('duration_ms')->nullable();
            $t->string('ip')->nullable(); $t->text('user_agent')->nullable(); $t->string('client')->nullable(); $t->text('request_summary')->nullable(); $t->text('response_summary')->nullable();
            $t->boolean('is_error')->default(false); $t->timestamp('created_at')->nullable();
        });
        Schema::create('platform_settings', function (Blueprint $t) { $t->id(); $t->string('key')->unique(); $t->text('value')->nullable(); $t->timestamps(); });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('module')->nullable();
            $t->string('action')->nullable(); $t->string('summary')->nullable(); $t->json('meta')->nullable(); $t->string('ip')->nullable(); $t->timestamp('created_at')->nullable();
        });

        $this->company = $this->makeCompany();          // no plan = trial = every module
        $this->otherCompany = $this->makeCompany();
        $this->owner = $this->makeUser($this->company, 'owner');
        $this->admin = $this->makeUser($this->company, 'admin', ['settings.manage', 'leads.view_all']);
        $this->staff = $this->makeUser($this->company, 'staff', ['leads.view']);
        $this->staff2 = $this->makeUser($this->company, 'staff', ['leads.view']);
        $this->outsider = $this->makeUser($this->otherCompany, 'owner');
        DB::table('users')->where('id', $this->staff2->id)->update(['name' => 'Ravi']);
    }

    // ── helpers ────────────────────────────────────────────────────────────
    private function as(User $u): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($u), 'Accept' => 'application/json']);
    }

    private function grantFor(User $u, string $clientId = 'c1', string $name = 'Claude', ?string $token = null): McpOAuthGrant
    {
        return McpOAuthGrant::forceCreate([
            'user_id' => $u->id, 'company_id' => $u->company_id, 'client_id' => $clientId, 'client_name' => $name, 'scopes' => ['teamzo.read'],
            'access_hash' => $token ? McpOAuthService::hash($token) : null, 'access_expires_at' => $token ? now()->addHour() : null,
        ]);
    }

    private function logRow(User $u, array $over = []): McpToolCall
    {
        return McpToolCall::forceCreate($over + [
            'kind' => 'tool_call', 'user_id' => $u->id, 'company_id' => $u->company_id, 'client_name' => 'Claude', 'module' => 'leads',
            'tool' => 'search_leads', 'arguments' => ['q' => 'x'], 'ok' => true, 'duration_ms' => 12, 'created_at' => now(),
        ]);
    }

    private function companyEnabled(): bool { return (bool) DB::table('companies')->where('id', $this->company)->value('ai_connectors_enabled'); }

    // ── company switch ─────────────────────────────────────────────────────
    public function test_staff_cannot_toggle_company_switch(): void
    {
        $this->as($this->staff)->putJson(self::BASE . '/settings', ['enabled' => false])->assertForbidden();
        $this->assertTrue($this->companyEnabled());

        $this->as($this->staff)->getJson(self::BASE . '/settings')->assertOk()
            ->assertJson(['enabled' => true, 'mcp_url' => rtrim(config('app.url'), '/') . '/mcp', 'ip_allowlist_active' => false, 'can_manage' => false]);
        $this->as($this->admin)->getJson(self::BASE . '/settings')->assertOk()->assertJson(['can_manage' => true]);

        // settings.manage alone is not enough: an admin must also be company-wide
        $narrow = $this->makeUser($this->company, 'manager', ['settings.manage']);
        $this->as($narrow)->putJson(self::BASE . '/settings', ['enabled' => false])->assertForbidden();
        $this->as($narrow)->getJson(self::BASE . '/settings')->assertJson(['can_manage' => false]);

        DB::table('companies')->where('id', $this->company)->update(['security_policy' => json_encode(['ip_allowlist' => ['127.0.0.1']])]);
        SecurityPolicy::forget();
        $this->as($this->owner)->getJson(self::BASE . '/settings')->assertJson(['ip_allowlist_active' => true, 'can_manage' => true]);
    }

    public function test_settings_change_is_logged(): void
    {
        $this->as($this->admin)->putJson(self::BASE . '/settings', ['enabled' => false])->assertOk()->assertJson(['enabled' => false]);
        $this->assertFalse($this->companyEnabled());
        $row = McpToolCall::where('kind', 'settings_changed')->sole();
        $this->assertSame($this->admin->id, (int) $row->user_id);
        $this->assertSame($this->company, (int) $row->company_id);
        $this->assertSame(['ai_connectors_enabled' => false], $row->arguments);

        $this->as($this->admin)->putJson(self::BASE . '/settings', ['enabled' => 'nope'])->assertStatus(422);
    }

    public function test_turning_switch_off_keeps_grants(): void
    {
        $g = $this->grantFor($this->staff, 'c1', 'Claude', 'tzm_keep');
        $this->as($this->owner)->putJson(self::BASE . '/settings', ['enabled' => false])->assertOk();
        $this->assertNull($g->fresh()->revoked_at);
        $this->assertSame(0, McpToolCall::where('kind', 'revoked')->count());
        $this->as($this->owner)->putJson(self::BASE . '/settings', ['enabled' => true])->assertOk();
        $this->assertTrue($this->companyEnabled());
        $this->assertNotNull(app(McpOAuthService::class)->resolveAccessToken('tzm_keep'));
    }

    // ── connections ────────────────────────────────────────────────────────
    public function test_revoke_own_grant_kills_token(): void
    {
        $g = $this->grantFor($this->staff, 'c1', 'Claude', 'tzm_mine');
        $this->grantFor($this->staff2, 'c1', 'Claude');
        $revoked = $this->grantFor($this->staff, 'c2', 'Old app');
        $revoked->forceFill(['revoked_at' => now()])->save();

        $list = $this->as($this->staff)->getJson(self::BASE . '/mine')->assertOk()->json();
        $this->assertSame([$g->id], array_column($list, 'id'));
        $this->assertSame(['id', 'client_name', 'scopes', 'created_at', 'last_used_at'], array_keys($list[0]));

        $this->as($this->staff)->deleteJson(self::BASE . "/mine/{$g->id}")->assertNoContent();
        $this->assertNotNull($g->fresh()->revoked_at);
        $this->assertNull(app(McpOAuthService::class)->resolveAccessToken('tzm_mine'));
        $this->assertSame(1, McpToolCall::where('kind', 'revoked')->where('grant_id', $g->id)->count());
        $this->assertSame([], $this->as($this->staff)->getJson(self::BASE . '/mine')->json());
    }

    public function test_cannot_revoke_other_users_grant_via_mine(): void
    {
        $other = $this->grantFor($this->staff2);
        $foreign = $this->grantFor($this->outsider);
        $this->as($this->staff)->deleteJson(self::BASE . "/mine/{$other->id}")->assertNotFound();
        $this->as($this->owner)->deleteJson(self::BASE . "/mine/{$other->id}")->assertNotFound();   // `mine` means mine, even for the owner
        $this->as($this->staff)->deleteJson(self::BASE . "/{$other->id}")->assertForbidden();
        $this->as($this->owner)->deleteJson(self::BASE . "/{$foreign->id}")->assertNotFound();     // other company
        $this->assertNull($other->fresh()->revoked_at);
        $this->assertNull($foreign->fresh()->revoked_at);
    }

    public function test_admin_lists_all_grants(): void
    {
        $a = $this->grantFor($this->staff);
        $b = $this->grantFor($this->staff2, 'c2', 'Cursor');
        $this->grantFor($this->outsider);
        $gone = $this->grantFor($this->admin);
        $gone->forceFill(['revoked_at' => now()])->save();

        $rows = $this->as($this->admin)->getJson(self::BASE)->assertOk()->json();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($rows, 'id'));
        $byId = array_column($rows, null, 'id');
        $this->assertSame(['id' => $this->staff2->id, 'name' => 'Ravi'], $byId[$b->id]['user']);
        $this->assertSame('Cursor', $byId[$b->id]['client_name']);
        $this->assertSame(['teamzo.read'], $byId[$b->id]['scopes']);

        $this->as($this->staff)->getJson(self::BASE)->assertForbidden();

        $this->as($this->admin)->deleteJson(self::BASE . "/{$b->id}")->assertNoContent();
        $this->assertNotNull($b->fresh()->revoked_at);
        $this->assertSame(1, McpToolCall::where('kind', 'revoked')->where('grant_id', $b->id)->count());
    }

    // ── feature switches ───────────────────────────────────────────────────
    public function test_tools_catalogue_grouped_by_module(): void
    {
        DB::table('companies')->where('id', $this->company)->update(['plan_id' => $this->makePlan(['ai_connector', 'leads'])]);
        McpToolSetting::forceCreate(['company_id' => $this->company, 'tool' => 'get_lead', 'enabled' => false]);

        $groups = $this->as($this->staff)->getJson(self::BASE . '/tools')->assertOk()->json();
        $byModule = array_column($groups, null, 'module');
        $this->assertArrayHasKey('leads', $byModule);
        $leads = $byModule['leads'];
        $this->assertSame('Leads', $leads['module_label']);
        $this->assertTrue($leads['in_plan']);
        $tools = array_column($leads['tools'], null, 'name');
        $this->assertSame(['name', 'label', 'description', 'scope', 'enabled'], array_keys($tools['search_leads']));
        $this->assertSame('teamzo.read', $tools['search_leads']['scope']);
        $this->assertTrue($tools['search_leads']['enabled']);
        $this->assertFalse($tools['get_lead']['enabled']);
        $this->assertSame('teamzo.write', $tools['create_lead']['scope']);
        $this->assertFalse($byModule['meta_ads']['in_plan']);

        $names = array_merge(...array_map(fn ($g) => array_column($g['tools'], 'name'), $groups));
        $this->assertNotContains('whoami', $names);
        $this->assertSame(count($names), count(array_unique($names)));
    }

    public function test_switching_off_tool_hides_and_refuses_it(): void
    {
        $this->as($this->admin)->putJson(self::BASE . '/tools', ['changes' => [['tool' => 'search_leads', 'enabled' => false]]])->assertOk();

        McpToolSetting::forgetCache();
        $this->assertFalse(McpToolSetting::isEnabled($this->company, 'search_leads'));
        $tool = new SearchLeads();
        $this->assertFalse($tool->enabledFor($this->company));                // tools/list filters on this
        request()->attributes->set('mcp_grant', $this->grantFor($this->staff));
        $r = $tool->handle(new Request([]));
        $this->assertTrue($r->isError());
        $this->assertSame('This feature is switched off for your company.', (string) $r->content());

        $groups = $this->as($this->staff)->getJson(self::BASE . '/tools')->json();
        $leads = array_column(array_column($groups, null, 'module')['leads']['tools'], null, 'name');
        $this->assertFalse($leads['search_leads']['enabled']);

        // a staff member cannot flip it back
        $this->as($this->staff)->putJson(self::BASE . '/tools', ['changes' => [['tool' => 'search_leads', 'enabled' => true]]])->assertForbidden();
        // a whole module in one call; one log row listing only what changed
        McpToolCall::query()->delete();
        $this->as($this->owner)->putJson(self::BASE . '/tools', ['changes' => [
            ['tool' => 'search_leads', 'enabled' => true], ['tool' => 'get_lead', 'enabled' => false], ['tool' => 'create_lead', 'enabled' => true],
        ]])->assertOk();
        $this->assertTrue(McpToolSetting::isEnabled($this->company, 'search_leads'));
        $this->assertFalse(McpToolSetting::isEnabled($this->company, 'get_lead'));
        $row = McpToolCall::where('kind', 'settings_changed')->sole();
        $this->assertSame(['tools' => [['tool' => 'search_leads', 'enabled' => true], ['tool' => 'get_lead', 'enabled' => false]]], $row->arguments);
        $this->assertSame(1, McpToolSetting::where('company_id', $this->company)->where('tool', 'search_leads')->count());

        // a no-op still answers 200 and writes nothing
        $this->as($this->owner)->putJson(self::BASE . '/tools', ['changes' => [['tool' => 'get_lead', 'enabled' => false]]])->assertOk();
        $this->assertSame(1, McpToolCall::where('kind', 'settings_changed')->count());
    }

    public function test_unknown_tool_in_settings_is_422(): void
    {
        $this->as($this->admin)->putJson(self::BASE . '/tools', ['changes' => [['tool' => 'drop_everything', 'enabled' => false]]])->assertStatus(422);
        $this->as($this->admin)->putJson(self::BASE . '/tools', ['changes' => [['tool' => 'whoami', 'enabled' => false]]])->assertStatus(422);
        $this->as($this->admin)->putJson(self::BASE . '/tools', ['changes' => [['tool' => 'search_leads']]])->assertStatus(422);
        $this->as($this->admin)->putJson(self::BASE . '/tools', [])->assertStatus(422);
        $this->assertSame(0, McpToolSetting::count());
        $this->assertSame(0, McpToolCall::count());
    }

    // ── activity log ───────────────────────────────────────────────────────
    public function test_activity_is_company_scoped(): void
    {
        $mine = $this->logRow($this->staff);
        $this->logRow($this->outsider);

        $r = $this->as($this->admin)->getJson(self::BASE . '/activity')->assertOk();
        $this->assertSame([$mine->id], array_column($r->json('data'), 'id'));
        $this->assertSame(['current_page' => 1, 'last_page' => 1, 'per_page' => 25, 'total' => 1], $r->json('meta'));
        $row = $r->json('data.0');
        $this->assertSame(['id' => $this->staff->id, 'name' => 'Asha'], $row['user']);
        foreach (['id', 'kind', 'created_at', 'user', 'client_name', 'module', 'tool', 'ok', 'error', 'result_summary', 'duration_ms'] as $k) { $this->assertArrayHasKey($k, $row); }
        $this->assertArrayNotHasKey('arguments', $row);

        $this->as($this->owner)->getJson(self::BASE . '/activity/' . McpToolCall::where('company_id', $this->otherCompany)->value('id'))->assertNotFound();
    }

    public function test_staff_sees_only_own_activity(): void
    {
        $own = $this->logRow($this->staff);
        $this->logRow($this->staff2);
        $this->logRow($this->admin);

        $ids = array_column($this->as($this->staff)->getJson(self::BASE . '/activity')->assertOk()->json('data'), 'id');
        $this->assertSame([$own->id], $ids);
        // the user_id filter cannot widen a staff member's view
        $ids = array_column($this->as($this->staff)->getJson(self::BASE . '/activity?user_id=' . $this->staff2->id)->json('data'), 'id');
        $this->assertSame([$own->id], $ids);
        // an admin can use it
        $ids = array_column($this->as($this->admin)->getJson(self::BASE . '/activity?user_id=' . $this->staff2->id)->json('data'), 'id');
        $this->assertCount(1, $ids);
        $this->assertCount(3, $this->as($this->admin)->getJson(self::BASE . '/activity')->json('data'));
    }

    public function test_activity_filters_by_kind_and_ok(): void
    {
        $this->freezeTime();
        $a = $this->logRow($this->staff, ['created_at' => now()->subDays(3)]);
        $b = $this->logRow($this->staff, ['ok' => false, 'error' => 'Not found.', 'created_at' => now()->subDay()]);
        $c = $this->logRow($this->staff, ['kind' => 'revoked', 'tool' => null, 'module' => null, 'client_name' => 'Cursor', 'created_at' => now()->subDay()]);
        $d = $this->logRow($this->staff, ['tool' => 'create_contact', 'module' => 'crm']);
        $ids = fn (string $q) => array_column($this->as($this->admin)->getJson(self::BASE . '/activity' . $q)->assertOk()->json('data'), 'id');

        $this->assertSame([$c->id], $ids('?kind=revoked'));
        $this->assertSame([$b->id], $ids('?kind=tool_call&ok=false'));
        $this->assertSame([$b->id], $ids('?ok=0'));
        $this->assertSame([$d->id, $c->id, $a->id], $ids('?ok=true'));
        $this->assertSame([$c->id], $ids('?client=Cursor'));
        $this->assertSame([$d->id], $ids('?module=crm'));
        $this->assertSame([$d->id], $ids('?tool=create_contact'));
        $day = now()->subDay()->toDateString();
        $this->assertSame([$c->id, $b->id], $ids("?from={$day}&to={$day}"));     // inclusive by day; same time → newer id first
        $this->assertSame([$d->id, $c->id, $b->id], $ids("?from={$day}"));
        $this->as($this->admin)->getJson(self::BASE . '/activity?kind=hacked')->assertStatus(422);

        // newest first, paged
        $r = $this->as($this->admin)->getJson(self::BASE . '/activity?per_page=2&page=2')->assertOk();
        $this->assertSame([$b->id, $a->id], array_column($r->json('data'), 'id'));   // order d, c, b, a
        $this->assertSame(['current_page' => 2, 'last_page' => 2, 'per_page' => 2, 'total' => 4], $r->json('meta'));
        $this->assertSame(100, $this->as($this->admin)->getJson(self::BASE . '/activity?per_page=500')->json('meta.per_page'));
    }

    public function test_non_admin_activity_detail_of_other_user_is_404(): void
    {
        $own = $this->logRow($this->staff, ['arguments' => ['q' => 'acme', 'api_key' => '***']]);
        $theirs = $this->logRow($this->staff2);

        $this->as($this->staff)->getJson(self::BASE . "/activity/{$theirs->id}")->assertNotFound();
        $this->as($this->staff)->getJson(self::BASE . "/activity/{$own->id}")->assertOk()
            ->assertJson(['id' => $own->id, 'arguments' => ['q' => 'acme', 'api_key' => '***'], 'user' => ['id' => $this->staff->id]]);
        $this->as($this->admin)->getJson(self::BASE . "/activity/{$theirs->id}")->assertOk()->assertJson(['id' => $theirs->id]);
    }

    public function test_activity_export_csv_admin_only(): void
    {
        $this->logRow($this->staff, ['result_summary' => '3 items']);
        $this->logRow($this->staff, ['kind' => 'revoked', 'tool' => null]);
        $this->logRow($this->outsider);

        $this->as($this->staff)->get(self::BASE . '/activity/export')->assertForbidden();

        $r = $this->as($this->admin)->get(self::BASE . '/activity/export?kind=tool_call')->assertOk();
        $this->assertStringContainsString('ai-activity-' . now()->format('Ymd') . '.csv', (string) $r->headers->get('content-disposition'));
        $lines = array_values(array_filter(explode("\n", $r->streamedContent())));
        $this->assertSame('time,user,app,kind,module,tool,ok,result_summary,error,duration_ms', $lines[0]);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString(',Asha,Claude,tool_call,leads,search_leads,yes,"3 items",,12', $lines[1]);
    }

    public function test_export_neutralises_formula_cells(): void
    {
        $this->logRow($this->staff, ['client_name' => '=HYPERLINK("http://x")', 'result_summary' => '+1', 'error' => '@SUM(A1)', 'tool' => '-cmd']);
        $csv = $this->as($this->owner)->get(self::BASE . '/activity/export')->assertOk()->streamedContent();
        $row = str_getcsv(array_values(array_filter(explode("\n", $csv)))[1]);
        $this->assertSame("'=HYPERLINK(\"http://x\")", $row[2]);
        $this->assertSame("'-cmd", $row[5]);
        $this->assertSame("'+1", $row[7]);
        $this->assertSame("'@SUM(A1)", $row[8]);
    }

    public function test_export_neutralises_leading_tab_and_carriage_return(): void
    {
        $this->logRow($this->staff, ['client_name' => "\t=1+1", 'result_summary' => "\r=cmd|' /C calc'!A0"]);
        $csv = $this->as($this->owner)->get(self::BASE . '/activity/export')->assertOk()->streamedContent();
        $rows = array_map('str_getcsv', array_slice(preg_split('/\n(?=(?:[^"]*"[^"]*")*[^"]*$)/', trim($csv)), 1));
        $this->assertSame("'\t=1+1", $rows[0][2]);
        $this->assertSame("'\r=cmd|' /C calc'!A0", $rows[0][7]);
    }

    // ── staff channel + plan gate ──────────────────────────────────────────
    public function test_staff_update_sets_ai_access(): void
    {
        $this->as($this->owner)->putJson("/api/v1/staff/{$this->staff->id}/access", ['ai_access' => false])->assertOk();
        $this->assertFalse((bool) User::find($this->staff->id)->ai_access);
        $this->as($this->owner)->putJson("/api/v1/staff/{$this->staff->id}/access", ['ai_access' => true])->assertOk();
        $this->assertTrue((bool) User::find($this->staff->id)->ai_access);
        $this->as($this->owner)->putJson("/api/v1/staff/{$this->staff->id}/access", ['ai_access' => 'maybe'])->assertStatus(422);
        $this->as($this->staff)->putJson("/api/v1/staff/{$this->staff2->id}/access", ['ai_access' => false])->assertForbidden();
        $this->assertTrue((bool) User::find($this->staff2->id)->ai_access);
    }

    public function test_routes_refused_when_plan_lacks_ai_connector(): void
    {
        DB::table('companies')->where('id', $this->company)->update(['plan_id' => $this->makePlan(['leads'])]);
        $this->as($this->owner)->getJson(self::BASE . '/settings')->assertForbidden()->assertJson(['error_code' => 'module_not_available', 'module' => 'ai_connector']);
        $this->as($this->staff)->getJson(self::BASE . '/mine')->assertForbidden();
    }
}
