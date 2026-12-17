<?php

namespace Tests\Feature\Mcp;

use App\Models\Company;
use App\Models\User;
use App\Modules\WaChat\Models\WahaSession;
use App\Modules\WaChat\Services\WaChatBilling;
use App\Modules\WaChat\Services\WaChatSendService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Sessions, media, read, groups and assign tools over real /mcp calls. The open-wa gateway is always faked. */
class WaChatManageToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;
    private int $other;
    private User $admin;
    private int $sessA;
    private int $sessB;
    private int $otherSess;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.open_wa.base_url' => 'http://gw.test/api']);
        $this->createCrmTables();
        Schema::table('companies', function (Blueprint $t) {
            $t->string('wa_chat_token')->nullable(); $t->timestamp('wa_chat_token_expires_at')->nullable();
        });
        Schema::create('openwa_sessions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('session_name'); $t->string('display_name')->nullable(); $t->string('requested_name')->nullable();
            $t->string('phone')->nullable(); $t->string('status')->nullable(); $t->string('webhook_url')->nullable(); $t->string('engine')->nullable();
            $t->timestamp('last_seen_at')->nullable(); $t->timestamp('gateway_created_at')->nullable(); $t->string('session_token')->nullable(); $t->timestamps();
        });

        $plan = $this->makePlan(['wa_chat', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->other = $this->makeCompany($plan);
        DB::table('companies')->where('id', $this->company)->update(['wa_chat_token' => 'key-mine']);
        DB::table('companies')->where('id', $this->other)->update(['wa_chat_token' => 'key-theirs']);
        $this->sessA = $this->waSession($this->company, 'sess-a', 'Sales line');
        $this->sessB = $this->waSession($this->company, 'sess-b', 'Support line');
        $this->otherSess = $this->waSession($this->other, 'sess-x', 'Their line');
        $this->admin = $this->makeUser($this->company, 'manager', ['wa_chat.chats.view', 'wa_chat.chats.manage', 'wa_chat.sessions.view', 'wa_chat.sessions.manage', 'wa_chat.sessions.view_all']);
    }

    private function waSession(int $companyId, string $name, string $display): int
    {
        return DB::table('openwa_sessions')->insertGetId(['company_id' => $companyId, 'session_name' => $name, 'display_name' => $display, 'status' => 'connected', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Staff who may only see `$sessionIds` (StaffAccountAccess rows, no view_all). */
    private function narrowStaff(array $sessionIds, array $extra = []): User
    {
        $u = $this->makeUser($this->company, 'agent', array_merge(['wa_chat.chats.view', 'wa_chat.chats.manage'], $extra));
        foreach ($sessionIds as $id) {
            DB::table('staff_account_access')->insert(['user_id' => $u->id, 'account_type' => 'wa_session', 'account_id' => $id]);
        }
        return $u;
    }

    public function test_list_sessions_shows_live_status_with_the_company_key(): void
    {
        Http::fake(['gw.test/api/sessions' => Http::response(['data' => [['id' => 'sess-a', 'status' => 'ready'], ['id' => 'sess-b', 'status' => 'disconnected'], ['id' => 'sess-x', 'status' => 'ready']]])]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'list_sessions'));

        $this->assertCount(2, $out['items']);   // never the other company's number
        $byName = collect($out['items'])->keyBy('name');
        $this->assertTrue($byName['Sales line']['connected']);
        $this->assertFalse($byName['Support line']['connected']);
        Http::assertSent(fn (HttpRequest $r) => $r->header('X-API-Key') === ['key-mine']);
    }

    public function test_mark_read_posts_the_chat_and_hides_other_companys_session(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/chats/read' => Http::response(['success' => true])]);
        $t = $this->bearerFor($this->admin, ['teamzo.write']);

        $out = $this->toolJson($this->callTool($t, 'mark_conversation_read', ['conversation_id' => "{$this->sessA}:919800000001@c.us"]));
        $this->assertTrue($out['read']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sessions/sess-a/chats/read') && $r['chatId'] === '919800000001@c.us');

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'mark_conversation_read', ['conversation_id' => "{$this->otherSess}:919800000001@c.us"])));
    }

    public function test_send_media_needs_the_send_scope_and_refuses_private_links(): void
    {
        Http::fake();
        $args = ['type' => 'document', 'url' => 'https://127.0.0.1/a.pdf', 'conversation_id' => "{$this->sessA}:919800000001@c.us"];

        $this->assertStringContainsString('send', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']), 'send_whatsapp_media', $args))));
        $this->assertStringContainsString('not a public address', $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.send']), 'send_whatsapp_media', $args)));
        $this->assertStringContainsString('https', $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.send']), 'send_whatsapp_media', ['url' => 'http://8.8.8.8/a.pdf'] + $args)));
        Http::assertNothingSent();
    }

    public function test_group_invite_link_resets_through_the_company_key_only(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/groups/*/invite-code/revoke' => Http::response(['inviteCode' => 'NEW', 'inviteLink' => 'https://chat.whatsapp.com/NEW'])]);
        $t = $this->bearerFor($this->admin, ['teamzo.write']);
        $gid = '120363012345678901@g.us';

        $out = $this->toolJson($this->callTool($t, 'group_invite_link', ['session_id' => $this->sessA, 'group_id' => $gid, 'action' => 'reset']));
        $this->assertSame('https://chat.whatsapp.com/NEW', $out['invite_link']);
        $this->assertTrue($out['reset']);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->header('X-API-Key') === ['key-mine']);

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'group_invite_link', ['session_id' => $this->otherSess, 'group_id' => $gid])));
        $this->assertStringContainsString('group', strtolower($this->toolError($this->callTool($t, 'group_invite_link', ['session_id' => $this->sessA, 'group_id' => 'not-a-group']))));
    }

    public function test_group_admin_refusal_is_explained(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/groups/*/invite-code' => Http::response(['message' => 'forbidden'], 403)]);

        $err = $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.write']), 'group_invite_link', ['session_id' => $this->sessA, 'group_id' => '120363012345678901@g.us']));

        $this->assertStringContainsString('not an admin', $err);
    }

    public function test_inbox_analytics_totals_only_visible_numbers_for_limited_staff(): void
    {
        Http::fake([
            'gw.test/api/stats/sessions/sess-a' => Http::response(['session' => ['name' => 'Sales line', 'status' => 'ready'], 'messages' => ['sent' => 10, 'received' => 20, 'today' => 3, 'failed' => 1], 'hourlyActivity' => [['hour' => 10, 'sent' => 5, 'received' => 9]], 'topChats' => [['chatId' => '919800000001@c.us', 'chatName' => 'Asha', 'count' => 7, 'lastActive' => '2026-12-17']]]),
            'gw.test/api/stats/sessions/sess-b' => Http::response(['session' => ['name' => 'Support line', 'status' => 'ready'], 'messages' => ['sent' => 100, 'received' => 200, 'today' => 30, 'failed' => 10]]),
        ]);

        $all = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'get_inbox_analytics'));
        $this->assertSame(110, $all['overview']['messages_sent']);
        $this->assertSame(2, $all['overview']['numbers']);
        $this->assertSame(10, $all['busiest_hours'][0]['hour']);
        $this->assertStringNotContainsString('919800000001@', json_encode($all));   // the chat id is masked

        $staff = $this->narrowStaff([$this->sessA]);
        $one = $this->toolJson($this->callTool($this->bearerFor($staff, ['teamzo.read']), 'get_inbox_analytics'));
        $this->assertSame(10, $one['overview']['messages_sent']);
        $this->assertSame(1, $one['overview']['numbers']);
        $this->assertArrayNotHasKey('top_chats', $one);       // company-wide blocks are for people who see every number
        $this->assertArrayNotHasKey('busiest_hours', $one);
    }

    public function test_audit_log_is_filtered_to_the_staffs_numbers(): void
    {
        $rows = [
            'sess-a' => [['id' => 1, 'sessionId' => 'sess-a', 'severity' => 'error', 'message' => 'send failed', 'createdAt' => '2026-12-17T10:00:00Z', 'meta' => ['x' => 1]]],
            'sess-b' => [['id' => 2, 'sessionId' => 'sess-b', 'severity' => 'info', 'message' => 'connected', 'createdAt' => '2026-12-17T09:00:00Z']],
        ];
        Http::fake(['gw.test/api/audit*' => fn (HttpRequest $r) => Http::response(['data' => $rows[$r['sessionId']] ?? []])]);
        $staff = $this->narrowStaff([$this->sessA], ['wa_chat.sessions.view']);

        $out = $this->toolJson($this->callTool($this->bearerFor($staff, ['teamzo.read']), 'get_wa_chat_audit_log'));

        $this->assertSame(1, $out['total']);
        $this->assertSame('send failed', $out['items'][0]['message']);
        $this->assertArrayNotHasKey('meta', $out['items'][0]);   // nested data is not passed on
    }
}
