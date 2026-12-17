<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Registry\Resources;
use App\Models\McpToolSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The generic resource tools (list_resources, list_items, get_item, create_item, update_item, delete_item, run_item_action) over real /mcp calls,
 * dispatched through the real router to small probe routes, plus a check that every registry entry points at a route that really exists.
 */
class GenericResourceToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;
    private User $admin;   // probe.view + probe.manage
    private User $viewer;  // probe.view only

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createCrmTables();
        $plan = $this->makePlan(['wa_cloud', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->admin = $this->makeUser($this->company, 'manager', ['probe.view', 'probe.manage']);
        $this->viewer = $this->makeUser($this->company, 'viewer', ['probe.view']);

        Route::middleware('jwt.auth')->group(function () {
            Route::middleware('permission:probe.view')->get('/api/v1/probe', fn () => response()->json(['data' => [['id' => 1, 'name' => 'A', 'api_token' => 'SECRET-1', 'token_count' => 3, 'nested' => ['signing_secret' => 'S2', 'ok' => 1]]]]));
            Route::middleware('permission:probe.view')->get('/api/v1/probe/{id}', fn ($id) => response()->json(['id' => (int) $id, 'name' => 'A']));
            Route::middleware('permission:probe.manage')->post('/api/v1/probe', function (Request $r) {
                $r->validate(['name' => 'required|string|max:20']);
                return response()->json(['id' => 9, 'name' => $r->input('name')], 201);
            });
            Route::middleware('permission:probe.manage')->post('/api/v1/probe-form', function (Request $r) {
                $r->validate(['name' => 'required|string', 'lookup_id' => 'required|integer']);
                return response()->json(['id' => 1], 201);
            });
            Route::middleware('permission:probe.view')->get('/api/v1/probe-lookup', fn () => response()->json(['data' => [['id' => 11, 'name' => 'First'], ['id' => 12, 'title' => 'Second'], ['id' => 13]]]));
            Route::middleware('permission:probe.manage')->put('/api/v1/probe/{id}', fn (Request $r, $id) => response()->json(['id' => (int) $id, 'name' => $r->input('name')]));
            Route::middleware('permission:probe.manage')->delete('/api/v1/probe/{id}', fn ($id) => response()->json(['message' => "deleted {$id}"]));
            Route::middleware('permission:probe.manage')->post('/api/v1/probe/{id}/launch', fn ($id) => response()->json(['launched' => (int) $id]));
            Route::middleware('permission:probe.manage')->post('/api/v1/probe-nested/{parent}/things/{id}/reply', fn ($parent, $id) => response()->json(['parent' => $parent, 'id' => $id]));
            Route::middleware('permission:probe.view')->get('/api/v1/probe-chan', fn (Request $r) => response()->json(['channel' => $r->query('channel'), 'search' => $r->query('search')]));
            Route::middleware('permission:probe.manage')->post('/api/v1/probe-chan/{id}/move', fn (Request $r, $id) => response()->json(['channel' => $r->query('channel'), 'id' => (int) $id, 'phone' => $r->input('phone')]));
            Route::middleware('permission:probe.manage')->post('/api/v1/probe-abs/{id}/disconnect', fn ($id) => response()->json(['disconnected' => (int) $id]));
            Route::middleware('permission:probe.view')->get('/api/v1/probe-big', fn () => response()->json(['data' => array_map(fn ($i) => ['id' => $i], range(1, 80))]));
        });

        Resources::fake(['probe.items' => [
            'label' => 'Probe items', 'module' => 'wa_cloud', 'base' => '/api/v1/probe', 'hint' => 'test',
            'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
            'actions' => ['launch' => ['POST', '/{id}/launch', 'send']],
        ]]);
    }

    private function allowDelete(): void
    {
        McpToolSetting::updateOrCreate(['company_id' => $this->company, 'tool' => 'probe.items.delete'], ['enabled' => true]);
        McpToolSetting::forgetCache();
    }

    protected function tearDown(): void
    {
        \App\Mcp\Registry\RemoteFile::$maxBytes = \App\Mcp\Registry\RemoteFile::MAX_BYTES;
        Resources::fake(null);
        parent::tearDown();
    }

    public function test_list_resources_shows_what_the_connection_may_do(): void
    {
        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'list_resources'));

        $r = $out['items'][0];
        $this->assertSame('probe.items', $r['resource']);
        $this->assertTrue($r['operations']['list']['allowed_by_connection']);
        $this->assertFalse($r['operations']['create']['allowed_by_connection']);   // read-only connection
        $this->assertArrayNotHasKey('delete', $r['operations']);   // delete features are off until the company switches them on
        $this->assertTrue($r['actions']['launch']['needs_id']);

        $this->allowDelete();
        $again = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'list_resources'))['items'][0];
        $this->assertFalse($again['operations']['delete']['allowed_by_connection']);       // switched on, but this connection has no Delete permission
    }

    public function test_reads_strip_secrets_and_cap_long_lists(): void
    {
        $t = $this->bearerFor($this->viewer, ['teamzo.read']);

        $list = $this->toolJson($this->callTool($t, 'list_items', ['resource' => 'probe.items']));
        $row = $list['data']['data'][0];
        $this->assertArrayNotHasKey('api_token', $row);
        $this->assertArrayNotHasKey('signing_secret', $row['nested']);
        $this->assertSame(3, $row['token_count']);     // a count is not a secret
        $this->assertSame(1, $row['nested']['ok']);

        $one = $this->toolJson($this->callTool($t, 'get_item', ['resource' => 'probe.items', 'id' => '7']));
        $this->assertSame(7, $one['data']['id']);

        Resources::fake(['big' => ['label' => 'Big', 'module' => 'wa_cloud', 'base' => '/api/v1/probe-big', 'ops' => ['list' => ['GET', '/', 'read']]]]);
        $big = $this->toolJson($this->callTool($t, 'list_items', ['resource' => 'big']));
        $this->assertCount(50, $big['data']['data']);
        $this->assertStringContainsString('80 items', $big['data']['truncated']);
    }

    public function test_create_goes_through_the_portal_validation_and_permissions(): void
    {
        $w = $this->bearerFor($this->admin, ['teamzo.write']);

        $ok = $this->toolJson($this->callTool($w, 'create_item', ['resource' => 'probe.items', 'data' => ['name' => 'New']]));
        $this->assertSame(201, $ok['status']);
        $this->assertSame('New', $ok['data']['name']);

        $ask = $this->toolJson($this->callTool($w, 'create_item', ['resource' => 'probe.items', 'data' => []]));   // the portal's 422 becomes a question, not an error
        $this->assertTrue($ask['needs_input']);
        $this->assertSame('name', $ask['fields'][0]['field']);
        $this->assertStringContainsString('permission', strtolower($this->toolError($this->callTool($this->bearerFor($this->viewer, ['teamzo.write']), 'create_item', ['resource' => 'probe.items', 'data' => ['name' => 'X']]))));   // the ROUTE refuses a role without probe.manage
        $this->assertStringContainsString('make changes', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'create_item', ['resource' => 'probe.items', 'data' => ['name' => 'X']]))));   // the connection has no write scope

        $up = $this->toolJson($this->callTool($w, 'update_item', ['resource' => 'probe.items', 'id' => '4', 'data' => ['name' => 'Renamed']]));
        $this->assertSame('Renamed', $up['data']['name']);
    }

    public function test_delete_needs_its_own_scope_switch_and_portal_permission(): void
    {
        $args = ['resource' => 'probe.items', 'id' => '5'];
        $d = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.delete']);

        // a company has to switch each delete feature on itself: with no row it is OFF, even for a connection that holds the Delete permission
        $this->assertStringContainsString('switched off', $this->toolError($this->callTool($d, 'delete_item', $args)));
        $this->allowDelete();

        $this->assertStringContainsString('delete', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']), 'delete_item', $args))));   // write is not delete
        $this->assertStringContainsString('permission', strtolower($this->toolError($this->callTool($this->bearerFor($this->viewer, ['teamzo.read', 'teamzo.delete']), 'delete_item', $args))));   // role lacks probe.manage

        $this->assertSame('deleted 5', $this->toolJson($this->callTool($d, 'delete_item', $args))['data']['message']);

        McpToolSetting::where('tool', 'probe.items.delete')->update(['enabled' => false]);
        McpToolSetting::forgetCache();
        $this->assertStringContainsString('switched off', $this->toolError($this->callTool($d, 'delete_item', $args)));
    }

    public function test_actions_use_the_scope_the_registry_gives_them(): void
    {
        $args = ['resource' => 'probe.items', 'action' => 'launch', 'id' => '3'];

        $this->assertStringContainsString('send', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']), 'run_item_action', $args))));
        $this->assertSame(3, $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']), 'run_item_action', $args))['data']['launched']);
    }

    public function test_unknown_things_and_missing_ids_are_explained(): void
    {
        $this->allowDelete();
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write', 'teamzo.delete']);

        $this->assertStringContainsString('Unknown resource', $this->toolError($this->callTool($t, 'list_items', ['resource' => 'nope.items'])));
        $this->assertStringContainsString('not available', $this->toolError($this->callTool($t, 'run_item_action', ['resource' => 'probe.items', 'action' => 'explode', 'id' => '1'])));
        $this->assertStringContainsString('id', $this->toolError($this->callTool($t, 'delete_item', ['resource' => 'probe.items', 'id' => '../etc'])));
    }

    public function test_nested_resources_take_their_extra_ids_from_path(): void
    {
        Resources::fake(['nested.things' => [
            'label' => 'Nested', 'module' => null, 'base' => '/api/v1/probe-nested/{parent}', 'path' => ['parent' => 'the parent id'],
            'ops' => ['list' => ['GET', '/', 'read']], 'actions' => ['reply' => ['POST', '/things/{id}/reply', 'send']],
        ]]);
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']);
        $args = ['resource' => 'nested.things', 'action' => 'reply', 'id' => '8'];

        $ok = $this->toolJson($this->callTool($t, 'run_item_action', $args + ['path' => ['parent' => '3']]));
        $this->assertSame(['parent' => '3', 'id' => '8'], $ok['data']);

        $ask = $this->toolJson($this->callTool($t, 'run_item_action', $args));   // the missing placeholder is asked for, not guessed
        $this->assertTrue($ask['needs_input']);
        $this->assertSame('path.parent', $ask['fields'][0]['field']);
        $this->assertStringContainsString('not a valid value', $this->toolError($this->callTool($t, 'run_item_action', $args + ['path' => ['parent' => '3/../../x']])));
    }

    public function test_a_resource_pins_its_channel_and_can_use_an_absolute_path(): void
    {
        Resources::fake(['chan.items' => [
            'label' => 'Channel items', 'module' => null, 'base' => '/api/v1/probe-chan', 'query' => ['channel' => 'facebook'],
            'ops' => ['list' => ['GET', '/', 'read']],
            'actions' => ['move' => ['POST', '/{id}/move', 'write'], 'disconnect' => ['POST', '^/probe-abs/{id}/disconnect', 'write']],
        ]]);
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']);

        // GET: the pinned channel is sent, and the AI cannot override it
        $list = $this->toolJson($this->callTool($t, 'list_items', ['resource' => 'chan.items', 'params' => ['search' => 'asha', 'channel' => 'instagram']]));
        $this->assertSame(['channel' => 'facebook', 'search' => 'asha'], $list['data']);

        // POST: it travels in the query string, the body stays the AI's
        $move = $this->toolJson($this->callTool($t, 'run_item_action', ['resource' => 'chan.items', 'action' => 'move', 'id' => '5', 'data' => ['phone' => '9847012345']]));
        $this->assertSame(['channel' => 'facebook', 'id' => 5, 'phone' => '9847012345'], $move['data']);

        // "^" = an absolute /api/v1 path, for routes that live under another prefix
        $abs = $this->toolJson($this->callTool($t, 'run_item_action', ['resource' => 'chan.items', 'action' => 'disconnect', 'id' => '7']));
        $this->assertSame(7, $abs['data']['disconnected']);
    }

    public function test_instagram_and_messenger_resources_are_pinned_to_their_own_channel(): void
    {
        Resources::fake(null);
        foreach (Resources::all() as $key => $r) {
            if (str_starts_with($key, 'messenger.')) { $this->assertSame('facebook', $r['query']['channel'] ?? null, $key); }
        }
        foreach (['instagram.accounts', 'instagram.autodm', 'instagram.flows', 'instagram.conversations', 'instagram.leads', 'instagram.dashboard', 'instagram.activity'] as $key) {
            $this->assertSame('instagram', Resources::get($key)['query']['channel'] ?? null, $key);
        }
    }

    public function test_missing_data_is_asked_for_with_choices_from_the_persons_own_records(): void
    {
        Resources::fake([
            'probe.lookup' => ['label' => 'Lookups', 'module' => null, 'base' => '/api/v1/probe-lookup', 'ops' => ['list' => ['GET', '/', 'read']]],
            'probe.form' => ['label' => 'Forms', 'module' => null, 'base' => '/api/v1/probe-form', 'choices' => ['lookup_id' => 'probe.lookup'], 'ops' => ['create' => ['POST', '/', 'write']]],
            'probe.items' => ['label' => 'Probe items', 'module' => null, 'base' => '/api/v1/probe', 'ops' => ['list' => ['GET', '/', 'read'], 'delete' => ['DELETE', '/{id}', 'delete']]],
        ]);
        $this->allowDelete();
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write', 'teamzo.delete']);

        // create with nothing: every required field is asked for, and lookup_id comes with the person's own records to pick from
        $ask = $this->toolJson($this->callTool($t, 'create_item', ['resource' => 'probe.form', 'data' => ['name' => 'Hello']]));
        $this->assertTrue($ask['needs_input']);
        $this->assertSame(['name'], $ask['already_given']);
        $f = collect($ask['fields'])->firstWhere('field', 'lookup_id');
        $this->assertSame([['id' => 11, 'name' => 'First'], ['id' => 12, 'name' => 'Second'], ['id' => 13, 'name' => null]], $f['choose_one_of']);
        $this->assertStringContainsString('Do not guess', $ask['instruction']);

        // once everything is given, it just works
        $ok = $this->toolJson($this->callTool($t, 'create_item', ['resource' => 'probe.form', 'data' => ['name' => 'Hello', 'lookup_id' => 11]]));
        $this->assertSame(201, $ok['status']);

        // delete without saying which one: it lists the items to choose from instead of failing
        $pick = $this->toolJson($this->callTool($t, 'delete_item', ['resource' => 'probe.items']));
        $this->assertTrue($pick['needs_input']);
        $this->assertSame('id', $pick['fields'][0]['field']);
        $this->assertSame(1, $pick['fields'][0]['choose_one_of'][0]['id']);
    }

    public function test_every_choices_entry_points_at_a_real_registry_resource(): void
    {
        Resources::fake(null);
        foreach (Resources::all() as $key => $r) {
            foreach (array_merge($r['choices'] ?? [], $r['path_choices'] ?? []) as $field => $target) {
                $this->assertNotNull(Resources::get($target), "{$key}.{$field} offers choices from {$target}, which does not exist");
                $this->assertArrayHasKey('list', Resources::get($target)['ops'], "{$target} has no list operation to offer choices from");
            }
        }
    }

    public function test_nobody_changes_their_own_access_through_the_connector(): void
    {
        Resources::fake([
            'self.users' => ['label' => 'Users', 'module' => null, 'base' => '/api/v1/probe', 'guard_self' => 'user', 'deny_input' => ['password'], 'deny_hint' => 'use invite.',
                'ops' => ['get' => ['GET', '/{id}', 'read'], 'update' => ['PUT', '/{id}', 'write']]],
            'self.roles' => ['label' => 'Roles', 'module' => null, 'base' => '/api/v1/probe', 'guard_self' => 'role',
                'ops' => ['update' => ['PUT', '/{id}', 'write']]],
        ]);
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']);
        $me = (string) $this->admin->id;
        $other = (string) $this->viewer->id;

        $this->assertStringContainsString('cannot change your own', $this->toolError($this->callTool($t, 'update_item', ['resource' => 'self.users', 'id' => $me, 'data' => ['name' => 'x']])));
        $this->assertSame(200, $this->toolJson($this->callTool($t, 'update_item', ['resource' => 'self.users', 'id' => $other, 'data' => ['name' => 'x']]))['status']);   // someone else is fine
        $this->assertSame((int) $me, $this->toolJson($this->callTool($t, 'get_item', ['resource' => 'self.users', 'id' => $me]))['data']['id']);                         // reading yourself is fine

        // a role guard compares against the caller's own ROLE id
        $this->assertStringContainsString('cannot change your own role', $this->toolError($this->callTool($t, 'update_item', ['resource' => 'self.roles', 'id' => (string) $this->admin->role_id, 'data' => ['name' => 'x']])));

        // passwords never travel through the connector
        $this->assertStringContainsString('cannot be set through the AI connector', $this->toolError($this->callTool($t, 'update_item', ['resource' => 'self.users', 'id' => $other, 'data' => ['Password' => 'secret123']])));
    }

    public function test_the_registry_never_reaches_impersonation_password_or_upload_routes(): void
    {
        Resources::fake(null);
        // impersonation, password reset, file uploads and the CSV / file imports (a Meta or Instagram import over the API is fine)
        $forbidden = ['login-as', 'reset-password', 'avatar', 'launcher-image', 'embedded-signup', '/staff/import', '/contacts/import', '/leads/import', '/blacklist/import', '/listings/import', '/attendance/import'];
        $hits = [];
        foreach (Resources::all() as $key => $r) {
            foreach (array_merge($r['ops'], $r['actions'] ?? []) as $op => $def) {
                foreach ($forbidden as $bad) {
                    $url = Resources::url($r, $def[1]);
                    if (str_starts_with($bad, '/') ? str_ends_with($url, $bad) : str_contains($url, $bad)) { $hits[] = "{$key}.{$op} -> {$bad}"; }
                }
                // an upload route is reachable ONLY through the guarded link-fetch path, so it must be declared in `uploads`
                if (str_contains(Resources::url($r, $def[1]), 'upload') && !isset($r['uploads'][$op])) { $hits[] = "{$key}.{$op} -> upload without a declared uploads entry"; }
            }
        }
        $this->assertSame([], $hits, 'These registry entries reach a route that must never be exposed: ' . implode(', ', $hits));
    }

    public function test_uploads_come_from_a_public_https_link_and_only_where_declared(): void
    {
        Route::middleware('jwt.auth')->post('/api/v1/probe-upload/{id}/media', fn (Request $r, $id) => response()->json(['name' => $r->file('file')?->getClientOriginalName(), 'size' => $r->file('file')?->getSize(), 'caption' => $r->input('caption')]));
        Resources::fake(['up.items' => [
            'label' => 'Uploads', 'module' => null, 'base' => '/api/v1/probe-upload',
            'ops' => [], 'actions' => ['attach' => ['POST', '/{id}/media', 'write'], 'plain' => ['POST', '/{id}/media', 'write']],
            'uploads' => ['attach' => ['file']],
        ]]);
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']);
        $args = ['resource' => 'up.items', 'action' => 'attach', 'id' => '4'];

        \Illuminate\Support\Facades\Http::fake(['8.8.8.8/*' => \Illuminate\Support\Facades\Http::response('%PDF-1.4 hello', 200, ['Content-Type' => 'application/pdf'])]);
        $ok = $this->toolJson($this->callTool($t, 'run_item_action', $args + ['files' => ['file' => 'https://8.8.8.8/files/fee sheet.pdf'], 'data' => ['caption' => 'Fees']]));
        $this->assertSame(['name' => 'fee_sheet.pdf', 'size' => 14, 'caption' => 'Fees'], $ok['data']);

        // refused: not https, a private address, a field the action does not take, and an action that takes no file at all
        $this->assertStringContainsString('https', $this->toolError($this->callTool($t, 'run_item_action', $args + ['files' => ['file' => 'http://8.8.8.8/a.pdf']])));
        $this->assertStringContainsString('not a public address', $this->toolError($this->callTool($t, 'run_item_action', $args + ['files' => ['file' => 'https://127.0.0.1/a.pdf']])));
        $this->assertStringContainsString('takes the file field', $this->toolError($this->callTool($t, 'run_item_action', $args + ['files' => ['other' => 'https://8.8.8.8/a.pdf']])));
        $this->assertStringContainsString('does not take a file', $this->toolError($this->callTool($t, 'run_item_action', ['action' => 'plain'] + $args + ['files' => ['file' => 'https://8.8.8.8/a.pdf']])));

        // a web page, an error answer and an oversize file are refused with their own sentence (one public address each: the first matching fake wins)
        \Illuminate\Support\Facades\Http::fake([
            '8.8.4.4/*' => \Illuminate\Support\Facades\Http::response('<html><body>hi</body></html>', 200, ['Content-Type' => 'text/html']),
            '1.1.1.1/*' => \Illuminate\Support\Facades\Http::response('', 404),
            '1.0.0.1/*' => \Illuminate\Support\Facades\Http::response(str_repeat('a', 2048), 200, ['Content-Type' => 'application/pdf']),
        ]);
        $this->assertStringContainsString('web page', $this->toolError($this->callTool($t, 'run_item_action', $args + ['files' => ['file' => 'https://8.8.4.4/page']])));
        $this->assertStringContainsString('HTTP 404', $this->toolError($this->callTool($t, 'run_item_action', $args + ['files' => ['file' => 'https://1.1.1.1/missing.pdf']])));
        \App\Mcp\Registry\RemoteFile::$maxBytes = 1024;   // a 2 KB file is "too big" for this test, so no 16 MB body is ever built
        $this->assertStringContainsString('16 MB', $this->toolError($this->callTool($t, 'run_item_action', $args + ['files' => ['file' => 'https://1.0.0.1/big.pdf']])));
    }

    public function test_every_declared_upload_names_a_real_action(): void
    {
        Resources::fake(null);
        foreach (Resources::all() as $key => $r) {
            foreach (array_keys($r['uploads'] ?? []) as $op) {
                $this->assertTrue(isset($r['ops'][$op]) || isset($r['actions'][$op]), "{$key} declares an upload for {$op}, which does not exist");
            }
        }
    }

    public function test_jwt_login_is_only_stood_in_for_during_the_call(): void
    {
        $router = app('router');
        $t = $this->bearerFor($this->viewer, ['teamzo.read']);
        $this->toolJson($this->callTool($t, 'list_items', ['resource' => 'probe.items']));   // the first request registers the app's middleware aliases
        $before = $router->getMiddleware()['jwt.auth'] ?? null;

        $this->toolJson($this->callTool($t, 'list_items', ['resource' => 'probe.items']));

        $this->assertSame($before, $router->getMiddleware()['jwt.auth'] ?? null);   // the real login step is back for every normal request
        $this->getJson('/api/v1/probe')->assertUnauthorized();                     // and a plain, unauthenticated request is still refused
    }

    public function test_every_registry_entry_points_at_a_real_portal_route(): void
    {
        Resources::fake(null);
        $routes = app('router')->getRoutes();
        $missing = [];
        foreach (Resources::all() as $key => $r) {
            foreach (array_merge($r['ops'], $r['actions'] ?? []) as $op => $def) {
                [$method, $path] = $def;
                $url = preg_replace('/\{[a-z_]+\}/', '1', Resources::url($r, $path));
                try {
                    $routes->match(Request::create($url, $method));
                } catch (\Throwable) {
                    $missing[] = "{$key}.{$op}: {$method} {$url}";
                }
            }
        }

        $this->assertSame([], $missing, "These registry entries have no matching portal route:\n" . implode("\n", $missing));
    }

    public function test_features_list_has_one_switch_per_operation(): void
    {
        Resources::fake(null);
        $f = Resources::features();

        $this->assertSame('teamzo.delete', $f['wa_cloud.templates.delete']['scope']);
        $this->assertSame('teamzo.send', $f['wa_cloud.campaigns.launch']['scope']);
        $this->assertSame('teamzo.read', $f['wa_cloud.templates.list']['scope']);
        $this->assertSame('wa_cloud.templates.sync_from_meta', array_key_exists('wa_cloud.templates.sync_from_meta', $f) ? 'wa_cloud.templates.sync_from_meta' : null);
    }
}
