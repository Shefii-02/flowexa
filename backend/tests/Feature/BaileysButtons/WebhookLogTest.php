<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysConversation;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysMessage;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\BaileysButtons\Models\BaileysWebhookLog;
use App\Modules\BaileysButtons\Services\BaileysInboundRouter;
use App\Modules\Webhook\DTOs\InboundMessageDTO;
use App\Modules\Webhook\Services\WebhookService;
use Illuminate\Support\Facades\Http;

class WebhookLogTest extends BaileysTestCase
{
    private const CHAT = '919876543210@s.whatsapp.net';
    private $company;
    private $number;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k', 'services.baileys_gateway.webhook_secret' => 'sekret']);
        $this->company = $this->makeCompany(['baileys_session_id' => null]);
        $this->number = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1na']);
        Http::fake(['gw.test/*' => Http::response(['ok' => true, 'messageId' => 'OUT', 'mode' => 'native'])]);
    }

    private function hook(array $body, ?string $sig = null)
    {
        $raw = json_encode($body);
        return $this->call('POST', '/api/v1/webhook/baileys', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => $sig ?? 'sha256=' . hash_hmac('sha256', $raw, 'sekret')], $raw);
    }

    private function activeFlow(): BaileysFlow
    {
        $f = BaileysFlow::create(['company_id' => $this->company->id, 'number_id' => $this->number->id, 'name' => 'F', 'status' => 'active', 'trigger_keywords' => ['hi']]);
        $root = BaileysNode::create(['flow_id' => $f->id, 'type' => 'button', 'message' => 'When?']);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $root->id, 'type' => 'text', 'title' => 'Today', 'reply_id' => 'today', 'message' => 'ok']);
        return $f;
    }

    private function text(string $t = 'hi', string $session = 'c1na', string $id = 'W1'): array
    {
        return ['type' => 'text', 'session' => $session, 'chatId' => self::CHAT, 'messageId' => $id, 'text' => $t];
    }

    public function test_a_handled_event_is_logged_against_its_number(): void
    {
        $this->activeFlow();
        $this->hook($this->text())->assertOk();

        $log = BaileysWebhookLog::first();
        $this->assertSame([$this->company->id, $this->number->id, 'c1na', 'text', self::CHAT, 'handled'], [$log->company_id, $log->number_id, $log->session, $log->type, $log->chat_id, $log->outcome]);
        $this->assertSame('hi', $log->payload['text']);
        $this->assertSame(1, \App\Modules\BaileysButtons\Models\BaileysFlowSession::where('number_id', $this->number->id)->count());
    }

    public function test_text_with_nothing_to_start_is_logged_as_ignored(): void
    {
        $this->hook($this->text('whatever'))->assertOk();
        $log = BaileysWebhookLog::first();
        $this->assertSame(['ignored', 'no active flow or survey', $this->number->id], [$log->outcome, $log->detail, $log->number_id]);
    }

    public function test_unknown_session_is_logged_ignored_and_answers_200(): void
    {
        $this->hook($this->text('hi', 'nope'))->assertOk();
        $log = BaileysWebhookLog::first();
        $this->assertSame(['ignored', 'unknown session', null, 'nope'], [$log->outcome, $log->detail, $log->number_id, $log->session]);
    }

    public function test_status_event_is_logged(): void
    {
        $this->hook(['type' => 'status', 'session' => 'c1na', 'state' => 'open'])->assertOk();
        $log = BaileysWebhookLog::first();
        $this->assertSame(['status', 'handled', 'status: open'], [$log->type, $log->outcome, $log->detail]);
    }

    public function test_bad_signature_is_rejected_and_not_logged(): void
    {
        $this->hook($this->text(), 'sha256=nope')->assertStatus(401);
        $this->assertSame(0, BaileysWebhookLog::count());
    }

    public function test_a_crash_is_logged_as_failed_and_the_gateway_gets_an_error_to_retry(): void
    {
        $this->app->instance(BaileysInboundRouter::class, new class extends BaileysInboundRouter {
            public function __construct() {}
            public function route(\App\Models\Company $c, string $chatId, ?string $buttonId, string $text, string $messageId, ?int $numberId = null): bool { throw new \RuntimeException('boom'); }
        });
        $this->hook($this->text())->assertStatus(500);
        $log = BaileysWebhookLog::first();
        $this->assertSame(['failed', 'boom'], [$log->outcome, $log->detail]);
    }

    public function test_endpoint_is_company_scoped_and_filters_by_number_and_outcome(): void
    {
        $this->activeFlow();
        $b = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'B', 'phone' => '922', 'session_id' => 'c1nb']);
        $this->hook($this->text())->assertOk();                          // handled on A
        $this->hook($this->text('x', 'c1nb', 'W2'))->assertOk();         // ignored on B
        BaileysWebhookLog::create(['company_id' => 999, 'type' => 'text', 'outcome' => 'handled']);
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $this->company->id]); $this->actingAs($u);

        $all = $this->getJson('/api/v1/baileys/webhook-log')->assertOk()->json('data');
        $this->assertCount(2, $all);
        $this->assertSame(['ignored', 'handled'], array_column($all, 'outcome'));   // newest first
        $this->assertCount(1, $this->getJson('/api/v1/baileys/webhook-log?number_id=' . $b->id)->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/baileys/webhook-log?outcome=handled')->json('data'));
    }

    /** @return array{0: \Closure, 1: \ArrayObject} a hook helper plus the list of Cloud-flow calls the webhook made */
    private function cloudFlowSpy(): \ArrayObject
    {
        $calls = new \ArrayObject();
        $this->app->instance(WebhookService::class, new class($calls) extends WebhookService {
            public function __construct(public \ArrayObject $calls) {}
            public function handleInbound(\App\Models\Company $company, InboundMessageDTO $dto, ?string $receivedOnPhoneNumberId = null): void { $this->calls[] = $dto->replyId; }
        });
        return $calls;
    }

    public function test_an_unclaimed_button_reply_reaches_the_cloud_flow_only_from_the_main_session(): void
    {
        \App\Models\Company::whereKey($this->company->id)->update(['wa_channel' => 'baileys', 'baileys_session_id' => 'c1main']);
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Main number', 'phone' => null, 'session_id' => 'c1main']);
        $calls = $this->cloudFlowSpy();
        $reply = fn (string $session, string $id) => ['type' => 'reply', 'session' => $session, 'chatId' => self::CHAT, 'messageId' => $id, 'buttonId' => 'cloud_btn', 'title' => 'T'];

        $this->hook($reply('c1na', 'R1'))->assertOk();      // a secondary number: the Cloud flow answers from the main session, so it must not run
        $this->assertCount(0, $calls);
        $this->assertSame('ignored', BaileysWebhookLog::first()->outcome);

        $this->hook($reply('c1main', 'R2'))->assertOk();    // the main (legacy) session: unchanged behaviour
        $this->assertSame(['cloud_btn'], $calls->getArrayCopy());
    }

    public function test_the_stored_payload_is_short_and_an_overlong_session_does_not_lose_the_row(): void
    {
        $this->hook($this->text(str_repeat('x', 5000), str_repeat('s', 200)))->assertOk();
        $log = BaileysWebhookLog::first();
        $this->assertNotNull($log);
        $this->assertLessThanOrEqual(500, mb_strlen($log->payload['text']));
        $this->assertLessThanOrEqual(64, mb_strlen($log->session));
    }

    public function test_every_customer_message_lands_in_chats_even_when_no_flow_matches(): void
    {
        $this->hook($this->text('what are your timings?') + ['name' => 'Asha'])->assertOk();   // nothing to start: "ignored" in the webhook log …
        $c = BaileysConversation::first();                                                        // … but it is still a chat
        $this->assertSame([$this->company->id, $this->number->id, self::CHAT, 'Asha', 1], [$c->company_id, $c->number_id, $c->chat_id, $c->contact_name, $c->unread_count]);
        $m = BaileysMessage::first();
        $this->assertSame(['in', 'text', 'what are your timings?'], [$m->direction, $m->type, $m->content]);
    }

    public function test_a_button_reply_is_stored_with_its_label(): void
    {
        $this->hook(['type' => 'reply', 'session' => 'c1na', 'chatId' => self::CHAT, 'messageId' => 'R1', 'buttonId' => 'today', 'title' => 'Today'])->assertOk();
        $m = BaileysMessage::first();
        $this->assertSame(['reply', 'Today'], [$m->type, $m->content]);
    }

    public function test_a_retried_webhook_stores_the_message_once_and_unknown_sessions_store_nothing(): void
    {
        $this->hook($this->text('hello', 'c1na', 'W9'))->assertOk();
        $this->hook($this->text('hello', 'c1na', 'W9'))->assertOk();
        $this->assertSame(1, BaileysMessage::count());

        $this->hook($this->text('hello', 'nope', 'W10'))->assertOk();
        $this->hook($this->text('hello', 'c1na', 'W11'), 'sha256=bad')->assertStatus(401);
        $this->assertSame(1, BaileysMessage::count());
    }

    public function test_hello_from_a_privacy_id_chat_gets_the_any_first_message_flow_sent_to_that_exact_address(): void
    {
        $f = $this->activeFlow();
        $f->update(['trigger_type' => 'any', 'trigger_keywords' => []]);
        $lid = '155306185211963@lid';
        $this->hook(['type' => 'text', 'session' => 'c1na', 'chatId' => $lid, 'messageId' => 'AC87', 'text' => 'Hello', 'name' => 'Asha'])->assertOk();

        $this->assertSame('handled', BaileysWebhookLog::first()->outcome);
        $sent = Http::recorded()->first(fn ($p) => str_ends_with($p[0]->url(), '/sessions/c1na/send/interactive'));
        $this->assertSame($lid, $sent[0]->data()['to']);
        $this->assertSame(['in', 'out'], BaileysMessage::orderBy('id')->pluck('direction')->all());   // both sides show in Chats
    }
}
