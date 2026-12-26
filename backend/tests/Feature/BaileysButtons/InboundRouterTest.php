<?php

namespace Tests\Feature\BaileysButtons;

use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysNumber;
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

    /** @return array{0: BaileysNumber, 1: BaileysNumber} two numbers of the same company, each with its own flow on keyword "hi" */
    private function twoNumbers(): array
    {
        $a = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1na']);
        $b = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'B', 'phone' => '922', 'session_id' => 'c1nb']);
        foreach ([$a, $b] as $n) { $this->flow(['hi'])->update(['number_id' => $n->id]); }
        return [$a, $b];
    }

    private function urls(): array
    {
        return Http::recorded()->map(fn ($p) => $p[0]->url())->values()->all();
    }

    public function test_each_number_runs_its_own_flow_through_its_own_session(): void
    {
        [$a, $b] = $this->twoNumbers();
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1', $a->id);
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M2', $b->id);

        $this->assertSame(['http://gw.test/sessions/c1na/send/interactive', 'http://gw.test/sessions/c1nb/send/interactive'], $this->urls());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], BaileysFlowSession::pluck('number_id')->all());
        $this->assertSame(2, BaileysFlowSession::where('state', 'waiting')->count());   // starting on B did not close A's conversation
    }

    public function test_a_reply_on_one_number_does_not_advance_the_other_numbers_session(): void
    {
        [$a, $b] = $this->twoNumbers();
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M1', $a->id);
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'M2', $b->id);

        $this->assertTrue($this->router()->route($this->company, self::CHAT, 'today', 'Today', 'M3', $b->id));
        $this->assertSame(['waiting', 'done'], BaileysFlowSession::orderBy('number_id')->pluck('state')->all());   // A still waiting, B finished
    }

    public function test_another_numbers_keyword_is_not_matched(): void
    {
        $a = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1na']);
        $b = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'B', 'phone' => '922', 'session_id' => 'c1nb']);
        $this->flow(['only-a'])->update(['number_id' => $a->id]);
        $this->assertFalse($this->router()->route($this->company, self::CHAT, null, 'only-a', 'M1', $b->id));
        $this->assertTrue($this->router()->route($this->company, self::CHAT, null, 'only-a', 'M2', $a->id));
    }

    public function test_the_same_message_id_on_two_numbers_is_handled_on_both(): void
    {
        [$a, $b] = $this->twoNumbers();
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'SAME', $a->id);
        $this->router()->route($this->company, self::CHAT, null, 'hi', 'SAME', $b->id);
        $this->assertSame(2, BaileysFlowSession::count());
    }

    public function test_survey_runs_through_its_numbers_session(): void
    {
        [$a, $b] = $this->twoNumbers();
        $s = $this->survey(['survey']); $s->update(['number_id' => $b->id]);
        $this->assertFalse($this->router()->route($this->company, self::CHAT, null, 'survey', 'M1', $a->id));
        $this->router()->route($this->company, self::CHAT, null, 'survey', 'M2', $b->id);
        $this->assertSame(['http://gw.test/sessions/c1nb/send/text'], $this->urls());
        $this->assertSame($b->id, BaileysSurveyResponse::first()->number_id);
    }

    public function test_a_message_with_no_number_never_matches_a_flow_bound_to_a_number(): void
    {
        $this->twoNumbers();   // both flows belong to a number
        $this->assertFalse($this->router()->route($this->company, self::CHAT, null, 'hi', 'M1'));   // e.g. the legacy company-level session
        $this->assertSame(0, BaileysFlowSession::count());
    }

    private function anyFlow(?int $numberId = null, string $status = 'active'): BaileysFlow
    {
        $f = $this->flow([]);
        $f->update(['trigger_type' => 'any', 'status' => $status, 'number_id' => $numberId]);
        return $f;
    }

    public function test_a_message_that_matches_no_keyword_starts_the_any_first_message_flow(): void
    {
        $a = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1na']);
        $this->anyFlow($a->id);
        $this->assertTrue($this->router()->route($this->company, '155306185211963@lid', null, 'Hello', 'M1', $a->id));
        $this->assertSame(1, BaileysFlowSession::count());
        $this->assertSame(['http://gw.test/sessions/c1na/send/interactive'], $this->urls());
    }

    public function test_a_keyword_flow_wins_over_the_any_flow(): void
    {
        $a = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1na']);
        $this->anyFlow($a->id);
        $keyword = $this->flow(['menu']); $keyword->update(['number_id' => $a->id]);
        $this->router()->route($this->company, self::CHAT, null, 'menu', 'M1', $a->id);
        $this->assertSame($keyword->id, BaileysFlowSession::first()->flow_id);
    }

    public function test_the_any_flow_answers_a_customer_once_a_day_not_after_every_message(): void
    {
        $a = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1na']);
        $this->anyFlow($a->id);
        $this->router()->route($this->company, self::CHAT, null, 'Hello', 'M1', $a->id);
        BaileysFlowSession::query()->update(['state' => 'done']);                                    // the flow finished
        $this->assertFalse($this->router()->route($this->company, self::CHAT, null, 'thanks', 'M2', $a->id));
        $this->assertSame(1, BaileysFlowSession::count());

        BaileysFlowSession::query()->update(['created_at' => now()->subHours(25)]);                  // a day later: a new first message
        $this->assertTrue($this->router()->route($this->company, self::CHAT, null, 'Hello again', 'M3', $a->id));
        $this->assertSame(2, BaileysFlowSession::count());
    }

    public function test_the_any_flow_is_per_number_draft_flows_are_ignored_and_button_taps_never_start_it(): void
    {
        [$a, $b] = $this->twoNumbers();
        $this->flow(['x'])->delete();
        BaileysFlow::query()->delete();
        $this->anyFlow($a->id);
        $this->assertFalse($this->router()->route($this->company, self::CHAT, null, 'Hello', 'M1', $b->id));          // another number
        $this->assertFalse($this->router()->route($this->company, self::CHAT, 'some_btn', 'Tap', 'M2', $a->id));      // a button tap is not a first message
        BaileysFlow::query()->update(['status' => 'draft']);
        $this->assertFalse($this->router()->route($this->company, self::CHAT, null, 'Hello', 'M3', $a->id));         // not active
    }

    public function test_a_flow_in_progress_keeps_the_conversation_instead_of_restarting_the_any_flow(): void
    {
        $a = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1na']);
        $this->anyFlow($a->id);
        $this->router()->route($this->company, self::CHAT, null, 'Hello', 'M1', $a->id);
        $this->router()->route($this->company, self::CHAT, null, 'what?', 'M2', $a->id);     // typed text while buttons are showing
        $this->assertSame(1, BaileysFlowSession::count());
    }
}
