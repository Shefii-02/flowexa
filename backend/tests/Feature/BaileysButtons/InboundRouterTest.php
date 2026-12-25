<?php

namespace Tests\Feature\BaileysButtons;

use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysSurvey;
use App\Modules\BaileysButtons\Models\BaileysSurveyResponse;
use App\Modules\BaileysButtons\Services\BaileysInboundRouter;
use Illuminate\Support\Facades\Http;

class InboundRouterTest extends BaileysTestCase
{
    private const CHAT = '919876543210@s.whatsapp.net';
    private $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k', 'services.baileys_gateway.webhook_secret' => 'sekret']);
        $this->company = $this->makeCompany();
        Http::fake(['gw.test/*' => Http::response(['ok' => true, 'messageId' => 'OUT1', 'mode' => 'native'])]);
    }

    private function router(): BaileysInboundRouter { return app(BaileysInboundRouter::class); }

    private function flow(array $kw = ['hi'], ?int $companyId = null, string $status = 'active'): BaileysFlow
    {
        $f = BaileysFlow::create(['company_id' => $companyId ?? $this->company->id, 'name' => 'F', 'status' => $status, 'trigger_keywords' => $kw]);
        $root = BaileysNode::create(['flow_id' => $f->id, 'type' => 'button', 'message' => 'When?']);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $root->id, 'type' => 'text', 'title' => 'Today', 'reply_id' => 'today', 'message' => 'ok']);
        return $f;
    }

    private function survey(array $kw = ['survey']): BaileysSurvey
    {
        $s = BaileysSurvey::create(['company_id' => $this->company->id, 'name' => 'S', 'status' => 'active', 'trigger_keywords' => $kw]);
        $s->questions()->create(['key' => 'name', 'text' => 'Your name?', 'type' => 'text', 'sort_order' => 0]);
        return $s;
    }

    private function hook(array $body)
    {
        $raw = json_encode($body);
        return $this->call('POST', '/api/v1/webhook/baileys', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $raw, 'sekret')], $raw);
    }

    public function test_trigger_text_starts_flow_and_logs_it(): void
    {
        $this->flow();
        $this->assertTrue($this->router()->route($this->company, self::CHAT, null, 'Hi', 'M1'));
        $this->assertSame('waiting', BaileysFlowSession::first()->state);
        $this->assertSame(1, BaileysActivityLog::where('type', 'reply.received')->count());
    }

    public function test_unmatched_text_returns_false_and_touches_nothing(): void
    {
        $this->flow();
        $this->assertFalse($this->router()->route($this->company, self::CHAT, null, 'random', 'M1'));
        $this->assertFalse($this->router()->route($this->company, self::CHAT, 'today', 'Today', 'M2'));
        $this->assertSame(0, BaileysFlowSession::count());
    }

    public function test_group_chat_is_ignored(): void
    {
        $this->flow();
        $this->assertFalse($this->router()->route($this->company, '123-456@g.us', null, 'hi', 'M1'));
    }

    public function test_waiting_survey_takes_priority_over_flow_session(): void
    {
        $this->flow(['hi']);
        $this->survey();
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1');           // flow session waiting
        $this->router()->route($this->company, self::CHAT, null, 'survey', 'M2');       // → survey, which now waits too
        $this->assertSame('waiting', BaileysSurveyResponse::first()->state);

        $this->router()->route($this->company, self::CHAT, null, 'Asha', 'M3');
        $this->assertSame('done', BaileysSurveyResponse::first()->state);
        $this->assertSame(0, BaileysFlowSession::where('state', 'waiting')->where('last_message_id', 'M3')->count());
    }

    public function test_reply_continues_the_waiting_flow_session(): void
    {
        $this->flow();
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1');
        $this->assertTrue($this->router()->route($this->company, self::CHAT, 'today', 'Today', 'M2'));
        $this->assertSame('done', BaileysFlowSession::first()->state);
    }

    public function test_typed_trigger_restarts_a_waiting_flow_session(): void
    {
        $this->flow(['hi']);
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1');
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M2');
        $this->assertSame(['done', 'waiting'], BaileysFlowSession::orderBy('id')->pluck('state')->all());
    }

    public function test_stale_waiting_session_is_ignored(): void
    {
        $this->flow(['hi']);
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1');
        BaileysFlowSession::query()->update(['updated_at' => now()->subHours(25)]);
        $this->assertFalse($this->router()->route($this->company, self::CHAT, 'today', 'Today', 'M2'));
    }

    public function test_other_company_session_not_touched(): void
    {
        $other = $this->makeCompany(['baileys_session_id' => 'c2']);
        $this->flow(['hi'], $other->id);
        $this->router()->route($other, self::CHAT, null, 'hi', 'M1');

        $this->assertFalse($this->router()->route($this->company, self::CHAT, 'today', 'Today', 'M2'));
        $this->assertSame('waiting', BaileysFlowSession::first()->state);
    }

    public function test_webhook_text_event_starts_a_flow_even_when_the_company_channel_is_cloud(): void
    {
        $c = $this->makeCompany(['wa_channel' => 'cloud', 'baileys_session_id' => 'c9']);
        $this->flow(['hi'], $c->id);
        $this->hook(['type' => 'text', 'session' => 'c9', 'chatId' => self::CHAT, 'messageId' => 'W1', 'text' => 'hi'])->assertOk();
        $this->assertSame($c->id, BaileysFlowSession::first()->company_id);
    }

    public function test_webhook_unmatched_text_never_reaches_the_cloud_flow(): void
    {
        $this->hook(['type' => 'text', 'session' => 'c1', 'chatId' => self::CHAT, 'messageId' => 'W1', 'text' => 'hello'])->assertOk()->assertJsonPath('ignored', 'no active flow or survey');
    }

    public function test_duplicate_trigger_delivery_starts_the_flow_only_once(): void
    {
        $this->flow(['hi']);
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1');
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1');   // the gateway retried the same webhook

        $this->assertSame(1, BaileysFlowSession::count());
        $sent = Http::recorded()->filter(fn ($p) => str_ends_with($p[0]->url(), '/send/interactive'))->count();
        $this->assertSame(1, $sent);
    }

    public function test_duplicate_survey_trigger_is_not_stored_as_the_first_answer(): void
    {
        $this->survey(['survey']);
        $this->router()->route($this->company, self::CHAT, null, 'survey', 'M1');
        $this->router()->route($this->company, self::CHAT, null, 'survey', 'M1');
        $this->assertSame(0, \App\Modules\BaileysButtons\Models\BaileysSurveyAnswer::count());
    }

    public function test_a_button_reply_that_is_not_an_option_of_the_waiting_flow_is_left_to_the_cloud_path(): void
    {
        $this->flow(['hi']);
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1');
        $this->assertFalse($this->router()->route($this->company, self::CHAT, 'cloud_btn_7', 'Something', 'M2'));
        $this->assertSame('waiting', BaileysFlowSession::first()->state);
    }

    public function test_a_button_reply_from_another_message_is_left_to_the_cloud_path_during_a_survey(): void
    {
        $this->survey(['survey']);
        $this->router()->route($this->company, self::CHAT, null, 'survey', 'M1');
        $this->assertFalse($this->router()->route($this->company, self::CHAT, 'cloud_btn_7', 'Something', 'M2'));
    }
}
