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

/** list_conversations, get_conversation_messages, send_whatsapp_message over real /mcp calls. The open-wa gateway is always faked. */
class WaChatToolsTest extends TestCase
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
        $this->admin = $this->makeUser($this->company, 'manager', ['wa_chat.chats.view', 'wa_chat.chats.manage', 'wa_chat.sessions.view_all']);
    }

    private function waSession(int $companyId, string $name, string $display): int
    {
        return DB::table('openwa_sessions')->insertGetId(['company_id' => $companyId, 'session_name' => $name, 'display_name' => $display, 'status' => 'connected', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Staff who may only see `$sessionIds` (StaffAccountAccess rows, no view_all). */
    private function narrowStaff(array $sessionIds): User
    {
        $u = $this->makeUser($this->company, 'agent', ['wa_chat.chats.view', 'wa_chat.chats.manage']);
        foreach ($sessionIds as $id) {
            DB::table('staff_account_access')->insert(['user_id' => $u->id, 'account_type' => 'wa_session', 'account_id' => $id]);
        }
        return $u;
    }

    private function chat(string $id, string $name, int $ts, int $unread = 0): array
    {
        return ['id' => $id, 'name' => $name, 'isGroup' => false, 'kind' => 'individual', 'unreadCount' => $unread, 'timestamp' => $ts, 'lastMessage' => "hi from {$name}"];
    }

    public function test_list_conversations_hides_sessions_staff_cannot_see(): void
    {
        Http::fake([
            'gw.test/api/sessions/sess-a/chats' => Http::response([$this->chat('919800000001@c.us', 'Asha', 1765000000, 2)]),
            'gw.test/api/sessions/sess-b/chats' => Http::response([$this->chat('919800000002@c.us', 'Hidden Bob', 1765000100)]),
            'gw.test/api/sessions/sess-x/chats' => Http::response([$this->chat('919800000003@c.us', 'Other Co', 1765000200)]),
        ]);
        $staff = $this->narrowStaff([$this->sessA]);

        $out = $this->toolJson($this->callTool($this->bearerFor($staff, ['teamzo.read']), 'list_conversations'));

        $this->assertSame(1, $out['total']);
        $this->assertSame("{$this->sessA}:919800000001@c.us", $out['items'][0]['conversation_id']);
        $this->assertSame('Asha', $out['items'][0]['name']);
        $this->assertSame(2, $out['items'][0]['unread_count']);
        $this->assertSame(['id' => $this->sessA, 'name' => 'Sales line'], $out['items'][0]['session']);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'sess-b') || str_contains($r->url(), 'sess-x'));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'sess-a') && $r->header('X-API-Key') === ['key-mine']);

        // the session filter cannot reach a hidden session either
        $this->assertSame('Not found.', $this->toolError($this->callTool($this->bearerFor($staff, ['teamzo.read']), 'list_conversations', ['session_id' => $this->sessB])));
    }

    public function test_list_conversations_merges_sessions_newest_first_and_pages(): void
    {
        Http::fake([
            'gw.test/api/sessions/sess-a/chats' => Http::response([$this->chat('911@c.us', 'Old', 100), $this->chat('912@c.us', 'Newest', 300)]),
            'gw.test/api/sessions/sess-b/chats' => Http::response([$this->chat('913@c.us', 'Middle', 200)]),
        ]);
        $t = $this->bearerFor($this->admin, ['teamzo.read']);

        $p1 = $this->toolJson($this->callTool($t, 'list_conversations', ['limit' => 2]));
        $this->assertSame(3, $p1['total']);
        $this->assertSame(['Newest', 'Middle'], array_column($p1['items'], 'name'));
        $p2 = $this->toolJson($this->callTool($t, 'list_conversations', ['limit' => 2, 'cursor' => $p1['next_cursor']]));
        $this->assertSame(['Old'], array_column($p2['items'], 'name'));
        $this->assertNull($p2['next_cursor']);

        $this->assertSame(['Middle'], array_column($this->toolJson($this->callTool($t, 'list_conversations', ['query' => 'midd']))['items'], 'name'));
    }

    public function test_get_conversation_messages_reads_from_the_gateway(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/messages*' => Http::response(['messages' => [
            ['id' => 'm1', 'chatId' => '919800000001@c.us', 'body' => 'Hello', 'type' => 'text', 'direction' => 'incoming', 'status' => 'read', 'createdAt' => '2026-12-01T10:00:00Z'],
            ['id' => 'm2', 'chatId' => '919800000001@c.us', 'body' => 'Hi, how can I help?', 'type' => 'chat', 'direction' => 'outgoing', 'origin' => 'manual', 'status' => 'delivered', 'createdAt' => '2026-12-01T10:01:00Z'],
        ], 'total' => 2])]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'get_conversation_messages', ['conversation_id' => "{$this->sessA}:919800000001@c.us"]));

        $this->assertSame(2, $out['total']);
        $this->assertSame(['m2', 'm1'], array_column($out['items'], 'id'));   // newest first
        $this->assertSame('outbound', $out['items'][0]['direction']);
        $this->assertSame('text', $out['items'][0]['type']);
        $this->assertSame('Hello', $out['items'][1]['text']);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'chatId=919800000001%40c.us') && $r->header('X-API-Key') === ['key-mine']);
    }

    public function test_get_messages_of_other_company_conversation_is_not_found(): void
    {
        Http::fake();

        $text = $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'get_conversation_messages', ['conversation_id' => "{$this->otherSess}:919800000003@c.us"]));

        $this->assertSame('Not found.', $text);
        Http::assertNothingSent();
    }

    public function test_send_refused_without_send_scope(): void
    {
        $this->mock(WaChatSendService::class, fn ($m) => $m->shouldNotReceive('sendText'));

        $text = $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']), 'send_whatsapp_message', ['conversation_id' => "{$this->sessA}:919800000001@c.us", 'text' => 'Hello']));

        $this->assertStringContainsString('send messages', $text);
    }

    public function test_send_goes_through_billing_path(): void
    {
        $this->mock(WaChatSendService::class, function ($m) {
            $m->shouldReceive('sendText')->once()->with(
                Mockery::on(fn ($c) => $c instanceof Company && $c->id === $this->company),
                Mockery::on(fn ($s) => $s instanceof WahaSession && $s->id === $this->sessA),
                '919800000001@c.us',
                'Your order is ready',
            )->andReturn(['message_id' => 'true_919800000001@c.us_ABC', 'status' => 'sent']);
        });

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']), 'send_whatsapp_message', ['conversation_id' => "{$this->sessA}:919800000001@c.us", 'text' => 'Your order is ready']));

        $this->assertSame(['message_id' => 'true_919800000001@c.us_ABC', 'status' => 'sent'], $out);
    }

    public function test_send_posts_to_gateway_like_the_portal_inbox(): void
    {
        // The portal inbox sends a normal chat message (origin "manual", no billedAs): free, never registered as a wallet charge.
        $this->mock(WaChatBilling::class, fn ($m) => $m->shouldNotReceive('registerPending'));
        Http::fake(['gw.test/api/sessions/sess-a/messages/send-text' => Http::response(['success' => true, 'messageId' => 'wamid-1'])]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']), 'send_whatsapp_message', ['conversation_id' => "{$this->sessA}:919800000001@c.us", 'text' => 'Hello']));

        $this->assertSame(['message_id' => 'wamid-1', 'status' => 'sent'], $out);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://gw.test/api/sessions/sess-a/messages/send-text'
            && $r['chatId'] === '919800000001@c.us' && $r['text'] === 'Hello' && $r['origin'] === 'manual' && $r->header('X-API-Key') === ['key-mine']);
    }

    public function test_send_by_session_and_phone_resolves_the_chat_id(): void
    {
        Http::fake([
            'gw.test/api/sessions/sess-b/contacts/check/*' => Http::response(['data' => ['exists' => true, 'whatsappId' => '919800000009@c.us']]),
            'gw.test/api/sessions/sess-b/messages/send-text' => Http::response(['messageId' => 'wamid-2']),
        ]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']), 'send_whatsapp_message', ['session_id' => $this->sessB, 'phone' => '+91 98000 00009', 'text' => 'Hi']));

        $this->assertSame('wamid-2', $out['message_id']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/send-text') && $r['chatId'] === '919800000009@c.us');
    }

    public function test_send_gateway_refusal_is_a_tool_error(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/messages/send-text' => Http::response(['message' => 'Session is not connected'], 409)]);

        $text = $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']), 'send_whatsapp_message', ['conversation_id' => "{$this->sessA}:919800000001@c.us", 'text' => 'Hi']));

        $this->assertSame('Session is not connected', $text);
    }

    public function test_send_to_conversation_on_invisible_session_is_not_found(): void
    {
        Http::fake();
        $staff = $this->narrowStaff([$this->sessA]);
        $t = $this->bearerFor($staff, ['teamzo.read', 'teamzo.send']);

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'send_whatsapp_message', ['conversation_id' => "{$this->sessB}:919800000002@c.us", 'text' => 'Hi'])));
        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'send_whatsapp_message', ['session_id' => $this->sessB, 'phone' => '919800000002', 'text' => 'Hi'])));
        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'send_whatsapp_message', ['conversation_id' => "{$this->otherSess}:919800000003@c.us", 'text' => 'Hi'])));
        Http::assertNothingSent();
    }

    public function test_send_refuses_status_broadcast_and_channel_chats(): void
    {
        Http::fake();
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']);

        foreach (['status@broadcast', 'x@broadcast', '1234@broadcast', 'x@newsletter', 'status@c.us'] as $chatId) {
            $this->assertSame("That chat can't be messaged.", $this->toolError($this->callTool($t, 'send_whatsapp_message', ['conversation_id' => "{$this->sessA}:{$chatId}", 'text' => 'Hi'])), $chatId);
        }
        Http::assertNothingSent();
    }

    public function test_send_to_a_group_is_allowed(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/messages/send-text' => Http::response(['messageId' => 'wamid-g'])]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']), 'send_whatsapp_message', ['conversation_id' => "{$this->sessA}:120363000000000001@g.us", 'text' => 'Hello team']));

        $this->assertSame('wamid-g', $out['message_id']);
    }

    public function test_send_requires_exactly_one_target_form(): void
    {
        Http::fake();
        $t = $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send']);
        $conv = "{$this->sessA}:919800000001@c.us";

        foreach ([
            ['text' => 'Hi'],                                                                           // no target
            ['conversation_id' => $conv, 'session_id' => $this->sessA, 'phone' => '919800000001', 'text' => 'Hi'], // both
            ['session_id' => $this->sessA, 'text' => 'Hi'],                                             // phone missing
            ['phone' => '919800000001', 'text' => 'Hi'],                                                // session missing
            ['conversation_id' => $conv],                                                               // no text
            ['conversation_id' => $conv, 'text' => str_repeat('a', 4097)],                              // too long
            ['conversation_id' => 'nonsense', 'text' => 'Hi'],                                          // bad id
            ['conversation_id' => $conv, 'text' => "   \n\t "],                                         // whitespace only
            ['conversation_id' => $conv . "\n", 'text' => 'Hi'],                                        // trailing newline in the id
        ] as $args) {
            $this->toolError($this->callTool($t, 'send_whatsapp_message', $args));
        }
        Http::assertNothingSent();
    }

    public function test_lead_page_send_uses_the_same_service_and_keeps_its_answers(): void
    {
        // the portal's lead WhatsApp tab (POST /leads/{lead}/wa-chat/send) now sends through WaChatSendService; its answers are unchanged
        $lead = $this->crmLead($this->company, $this->crmContact($this->company, '919800000001', 'Asha'));
        $user = $this->makeUser($this->company, 'agent', ['leads.view', 'leads.view_all']);
        auth()->setUser($user);
        $call = fn () => app(\App\Modules\Lead\Http\Controllers\LeadWaChatController::class)
            ->send(\Illuminate\Http\Request::create('/', 'POST', ['text' => 'Hi', 'chat_id' => '919800000001@c.us', 'session_id' => $this->sessA]), $lead);

        Http::fake(['gw.test/api/sessions/sess-a/messages/send-text' => Http::sequence()
            ->push(['messageId' => 'wamid-9'])
            ->push(['message' => 'Session is not connected'], 409)
            ->push([], 500)]);

        $ok = $call();
        $this->assertSame([200, ['message' => 'Sent.']], [$ok->status(), $ok->getData(true)]);
        $refused = $call();
        $this->assertSame([422, ['message' => 'Session is not connected']], [$refused->status(), $refused->getData(true)]);
        $empty = $call();
        $this->assertSame([422, ['message' => 'Message not sent (gateway returned HTTP 500).']], [$empty->status(), $empty->getData(true)]);
        Http::assertSent(fn (HttpRequest $r) => $r['origin'] === 'manual' && $r['chatId'] === '919800000001@c.us');

        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $down = $call();
        $this->assertSame([502, ['message' => 'Could not reach the WhatsApp gateway.']], [$down->status(), $down->getData(true)]);
    }

    public function test_tools_are_listed_with_hints(): void
    {
        $r = $this->withHeaders(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $this->bearerFor($this->admin, ['teamzo.read', 'teamzo.send'])])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []]);
        $tools = collect($r->json('result.tools'))->keyBy('name');

        $this->assertTrue($tools['list_conversations']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['get_conversation_messages']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['send_whatsapp_message']['annotations']['destructiveHint']);
        $this->assertTrue($tools['send_whatsapp_message']['annotations']['openWorldHint']);
        $this->assertArrayNotHasKey('readOnlyHint', $tools['send_whatsapp_message']['annotations']);
    }
}
