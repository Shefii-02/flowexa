<?php

namespace Tests\Feature\BaileysButtons;

use App\Modules\BaileysButtons\Jobs\ContinueAfterDelay;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysMessage;
use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Services\ButtonFlowEngine;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class FlowEngineTest extends BaileysTestCase
{
    private const CHAT = '919876543210@s.whatsapp.net';
    private $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k']);
        $this->company = $this->makeCompany();
        Http::fake(['gw.test/*' => Http::response(['ok' => true, 'messageId' => 'OUT1', 'mode' => 'native'])]);
    }

    private function engine(): ButtonFlowEngine { return app(ButtonFlowEngine::class); }

    /** Menu(button) → Today(text) / Tomorrow(text). */
    private function menuFlow(string $status = 'active', array $kw = ['hi']): BaileysFlow
    {
        $f = BaileysFlow::create(['company_id' => $this->company->id, 'name' => 'Menu', 'status' => $status, 'trigger_keywords' => $kw]);
        $root = BaileysNode::create(['flow_id' => $f->id, 'type' => 'button', 'message' => 'When?', 'sort_order' => 0]);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $root->id, 'type' => 'text', 'title' => 'Today', 'reply_id' => 'today', 'message' => "Today's offer", 'sort_order' => 0]);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $root->id, 'type' => 'text', 'title' => 'Tomorrow', 'reply_id' => 'tomorrow', 'message' => 'Tomorrow is closed', 'sort_order' => 1]);
        return $f;
    }

    private function sentTo(string $path): array
    {
        return Http::recorded()->filter(fn ($p) => str_ends_with($p[0]->url(), $path))->map(fn ($p) => $p[0]->data())->values()->all();
    }

    public function test_trigger_matches_active_flow_only(): void
    {
        $this->menuFlow('draft', ['hello']);
        $this->assertNull($this->engine()->matchTrigger($this->company->id, 'hello'));
        $active = $this->menuFlow('active', ['Hi', 'menu']);
        $this->assertSame($active->id, $this->engine()->matchTrigger($this->company->id, '  HI ')->id);
        $this->assertNull($this->engine()->matchTrigger($this->company->id, 'hello there'));
        $this->assertNull($this->engine()->matchTrigger($this->company->id + 1, 'hi'));
    }

    public function test_start_sends_root_buttons_and_waits(): void
    {
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, self::CHAT);

        $sent = $this->sentTo('/sessions/c1/send/interactive');
        $this->assertCount(1, $sent);
        $this->assertSame('919876543210@s.whatsapp.net', $sent[0]['to']);   // the chat's own address
        $this->assertSame(['today', 'tomorrow'], array_column(array_column($sent[0]['payload']['interactive']['action']['buttons'], 'reply'), 'id'));
        $s = BaileysFlowSession::first();
        $this->assertSame(['waiting', self::CHAT], [$s->state, $s->chat_id]);
    }

    public function test_reply_advances_to_the_chosen_child_and_finishes_the_branch(): void
    {
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, self::CHAT);
        $s = BaileysFlowSession::first();
        $this->engine()->continue($this->company, $s, 'today', 'Today', 'IN1');

        $texts = $this->sentTo('/sessions/c1/send/text');
        $this->assertSame("Today's offer", $texts[0]['text']);
        $this->assertSame('done', $s->fresh()->state);
    }

    public function test_typed_text_resends_options_and_keeps_waiting(): void
    {
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, self::CHAT);
        $s = BaileysFlowSession::first();
        $this->engine()->continue($this->company, $s, null, 'what??', 'IN1');

        $this->assertCount(2, $this->sentTo('/sessions/c1/send/interactive'));
        $this->assertSame('waiting', $s->fresh()->state);
    }

    public function test_duplicate_message_id_is_ignored(): void
    {
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, self::CHAT);
        $s = BaileysFlowSession::first();
        $this->engine()->continue($this->company, $s, 'today', 'Today', 'IN1');
        $this->engine()->continue($this->company, $s->fresh(), 'tomorrow', 'Tomorrow', 'IN1');

        $this->assertCount(1, $this->sentTo('/sessions/c1/send/text'));
    }

    public function test_capture_stores_variable_and_advances(): void
    {
        $f = BaileysFlow::create(['company_id' => $this->company->id, 'name' => 'Cap', 'status' => 'active']);
        $ask = BaileysNode::create(['flow_id' => $f->id, 'type' => 'capture', 'message' => 'Your name?', 'capture_key' => 'name']);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $ask->id, 'type' => 'text', 'message' => 'Thanks!']);
        $this->engine()->start($this->company, $f, self::CHAT);
        $s = BaileysFlowSession::first();
        $this->assertSame('waiting', $s->state);

        $this->engine()->continue($this->company, $s, null, 'Asha', 'IN1');
        $this->assertSame(['name' => 'Asha'], $s->fresh()->vars);
        $this->assertSame(['Your name?', 'Thanks!'], array_column($this->sentTo('/sessions/c1/send/text'), 'text'));
        $this->assertSame('done', $s->fresh()->state);
    }

    public function test_delay_node_dispatches_delayed_job_and_resumes_after_it(): void
    {
        Queue::fake();
        $f = BaileysFlow::create(['company_id' => $this->company->id, 'name' => 'D', 'status' => 'active']);
        $d = BaileysNode::create(['flow_id' => $f->id, 'type' => 'delay', 'delay_seconds' => 60]);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $d->id, 'type' => 'text', 'message' => 'Still there?']);
        $this->engine()->start($this->company, $f, self::CHAT);

        Queue::assertPushed(ContinueAfterDelay::class, fn ($j) => $j->delay === 60);
        $this->assertCount(0, $this->sentTo('/sessions/c1/send/text'));

        $s = BaileysFlowSession::first();
        (new ContinueAfterDelay($s->id, $d->id))->handle($this->engine());
        $this->assertSame(['Still there?'], array_column($this->sentTo('/sessions/c1/send/text'), 'text'));
        $this->assertSame('done', $s->fresh()->state);
    }

    public function test_failed_send_logs_and_ends(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());   // the first fake registered wins, so start from a clean one
        Http::fake(['gw.test/*' => Http::response(['ok' => false, 'error' => 'session not open'], 409)]);
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, self::CHAT);

        $this->assertSame('done', BaileysFlowSession::first()->state);
        $this->assertSame(['send.failed'], BaileysActivityLog::pluck('type')->all());
    }

    public function test_starting_again_closes_the_previous_waiting_session(): void
    {
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, self::CHAT);
        $this->engine()->start($this->company, $f, self::CHAT);
        $this->assertSame(['done', 'waiting'], BaileysFlowSession::orderBy('id')->pluck('state')->all());
    }

    public function test_an_option_without_a_message_just_carries_on_to_its_next_step(): void
    {
        $f = $this->menuFlow();
        $today = BaileysNode::where('reply_id', 'today')->first();
        $today->update(['message' => null]);
        BaileysNode::create(['flow_id' => $f->id, 'parent_id' => $today->id, 'type' => 'text', 'message' => 'Call us on 100']);
        $this->engine()->start($this->company, $f, self::CHAT);
        $this->engine()->continue($this->company, BaileysFlowSession::first(), 'today', 'Today', 'IN1');

        $this->assertSame(['Call us on 100'], array_column($this->sentTo('/sessions/c1/send/text'), 'text'));
        $this->assertSame(0, BaileysActivityLog::where('type', 'send.failed')->count());
    }

    public function test_what_the_flow_sends_is_kept_as_bot_messages_in_chats(): void
    {
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, self::CHAT);
        $this->engine()->continue($this->company, BaileysFlowSession::first(), 'today', 'Today', 'IN1');

        $rows = BaileysMessage::where('direction', 'out')->orderBy('id')->get();
        $this->assertSame(["When?\n• Today\n• Tomorrow", "Today's offer"], $rows->pluck('content')->all());
        $this->assertSame(['sent', 'sent'], $rows->pluck('status')->all());
        $this->assertSame(['OUT1', 'OUT1'], $rows->pluck('wa_message_id')->all());
        $this->assertSame("Today's offer", \App\Modules\BaileysButtons\Models\BaileysConversation::first()->last_message_preview);
    }

    public function test_a_failed_flow_send_is_kept_as_a_failed_bot_message(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/*' => Http::response(['ok' => false, 'error' => 'session not open'], 409)]);
        $this->engine()->start($this->company, $this->menuFlow(), self::CHAT);
        $m = BaileysMessage::first();
        $this->assertSame(['failed', 'session not open'], [$m->status, $m->failure]);
    }

    public function test_replies_to_a_privacy_id_chat_go_to_that_exact_address_not_to_its_digits(): void
    {
        $lid = '155306185211963@lid';
        $f = $this->menuFlow();
        $this->engine()->start($this->company, $f, $lid);
        $this->engine()->continue($this->company, BaileysFlowSession::first(), 'today', 'Today', 'IN1');

        $this->assertSame($lid, $this->sentTo('/sessions/c1/send/interactive')[0]['to']);
        $this->assertSame($lid, $this->sentTo('/sessions/c1/send/text')[0]['to']);
    }
}
