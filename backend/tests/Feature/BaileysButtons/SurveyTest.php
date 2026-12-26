<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\BaileysButtons\Models\BaileysSurvey;
use App\Modules\BaileysButtons\Models\BaileysSurveyAnswer;
use App\Modules\BaileysButtons\Models\BaileysSurveyResponse;
use App\Modules\BaileysButtons\Services\SurveyRunner;
use Illuminate\Support\Facades\Http;

class SurveyTest extends BaileysTestCase
{
    private const CHAT = '919876543210@s.whatsapp.net';
    private $company;
    private $number;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k']);
        $this->company = $this->makeCompany();
        $this->number = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Main', 'phone' => '911', 'session_id' => 'c1']);
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $this->company->id]);
        $this->actingAs($u);
        Http::fake(['gw.test/*' => Http::response(['ok' => true, 'messageId' => 'OUT1', 'mode' => 'native'])]);
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'Feedback', 'number_id' => $this->number->id, 'trigger_keywords' => ['survey'], 'thank_you' => 'Thanks a lot!',
            'questions' => [
                ['key' => 'name', 'text' => 'Your name?', 'type' => 'text', 'required' => true],
                ['key' => 'age', 'text' => 'Your age?', 'type' => 'number', 'required' => true],
                ['key' => 'plan', 'text' => 'Which plan?', 'type' => 'choice', 'options' => ['Basic', 'Pro'], 'required' => true],
            ],
        ];
    }

    private function survey(): BaileysSurvey
    {
        $id = $this->postJson('/api/v1/baileys/surveys', $this->payload())->assertCreated()->json('survey.id');
        BaileysSurvey::whereKey($id)->update(['status' => 'active']);
        return BaileysSurvey::find($id);
    }

    private function runner(): SurveyRunner { return app(SurveyRunner::class); }

    private function sent(string $path): array
    {
        return Http::recorded()->filter(fn ($p) => str_ends_with($p[0]->url(), $path))->map(fn ($p) => $p[0]->data())->values()->all();
    }

    public function test_duplicate_question_keys_rejected(): void
    {
        $bad = $this->payload(['questions' => [['key' => 'a', 'text' => 'x', 'type' => 'text'], ['key' => 'a', 'text' => 'y', 'type' => 'text']]]);
        $this->postJson('/api/v1/baileys/surveys', $bad)->assertStatus(422);
    }

    public function test_choice_question_needs_at_least_two_options(): void
    {
        $bad = $this->payload(['questions' => [['key' => 'a', 'text' => 'x', 'type' => 'choice', 'options' => ['only']]]]);
        $this->postJson('/api/v1/baileys/surveys', $bad)->assertStatus(422);
    }

    public function test_start_sends_first_question_and_creates_a_response(): void
    {
        $this->runner()->start($this->company, $this->survey(), self::CHAT);

        $this->assertSame(['Your name?'], array_column($this->sent('/sessions/c1/send/text'), 'text'));
        $r = BaileysSurveyResponse::first();
        $this->assertSame(['waiting', '919876543210'], [$r->state, $r->phone]);
    }

    public function test_full_run_stores_answers_thanks_and_logs(): void
    {
        $this->runner()->start($this->company, $this->survey(), self::CHAT);
        $r = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $r->fresh(), null, 'Asha', 'M1');
        $this->runner()->answer($this->company, $r->fresh(), null, '31', 'M2');
        $interactive = $this->sent('/sessions/c1/send/interactive');
        $planId = \App\Modules\BaileysButtons\Models\BaileysSurveyQuestion::where('key', 'plan')->value('id');
        $this->assertSame(["q{$planId}o0", "q{$planId}o1"], array_column(array_column($interactive[0]['payload']['interactive']['action']['buttons'], 'reply'), 'id'));
        $this->runner()->answer($this->company, $r->fresh(), "q{$planId}o1", 'Pro', 'M3');

        $this->assertSame('done', $r->fresh()->state);
        $this->assertSame(['Asha', '31', 'Pro'], BaileysSurveyAnswer::orderBy('id')->pluck('value')->all());
        $this->assertSame('Thanks a lot!', collect($this->sent('/sessions/c1/send/text'))->last()['text']);
        $this->assertSame(1, BaileysActivityLog::where('type', 'survey.completed')->count());
    }

    public function test_invalid_number_is_reasked_not_stored(): void
    {
        $this->runner()->start($this->company, $this->survey(), self::CHAT);
        $r = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $r->fresh(), null, 'Asha', 'M1');
        $this->runner()->answer($this->company, $r->fresh(), null, 'thirty', 'M2');

        $this->assertSame(1, BaileysSurveyAnswer::count());
        $this->assertStringStartsWith('Please send a number.', collect($this->sent('/sessions/c1/send/text'))->last()['text']);
        $this->assertSame('waiting', $r->fresh()->state);
    }

    public function test_typed_option_text_is_accepted_for_choice_and_unknown_reasks(): void
    {
        $this->runner()->start($this->company, $this->survey(), self::CHAT);
        $r = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $r->fresh(), null, 'A', 'M1');
        $this->runner()->answer($this->company, $r->fresh(), null, '5', 'M2');
        $this->runner()->answer($this->company, $r->fresh(), null, 'platinum', 'M3');
        $this->assertSame('waiting', $r->fresh()->state);
        $this->runner()->answer($this->company, $r->fresh(), null, 'basic', 'M4');
        $this->assertSame('Basic', BaileysSurveyAnswer::orderByDesc('id')->value('value'));
    }

    public function test_duplicate_message_id_is_ignored(): void
    {
        $this->runner()->start($this->company, $this->survey(), self::CHAT);
        $r = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $r->fresh(), null, 'Asha', 'M1');
        $this->runner()->answer($this->company, $r->fresh(), null, 'Asha again', 'M1');
        $this->assertSame(1, BaileysSurveyAnswer::count());
    }

    public function test_resume_after_restart_uses_stored_current_question(): void
    {
        $this->runner()->start($this->company, $this->survey(), self::CHAT);
        $r = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $r->fresh(), null, 'Asha', 'M1');

        $this->app->forgetInstance(SurveyRunner::class);   // a fresh process: nothing in memory
        $fresh = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $fresh, null, '31', 'M2');
        $this->assertSame(['Asha', '31'], BaileysSurveyAnswer::orderBy('id')->pluck('value')->all());
    }

    public function test_trigger_matches_active_survey_only(): void
    {
        $id = $this->postJson('/api/v1/baileys/surveys', $this->payload())->json('survey.id');
        $this->assertNull($this->runner()->matchTrigger($this->company->id, 'survey', $this->number->id));
        BaileysSurvey::whereKey($id)->update(['status' => 'active']);
        $this->assertSame($id, $this->runner()->matchTrigger($this->company->id, ' Survey ', $this->number->id)->id);
        $this->assertNull($this->runner()->matchTrigger($this->company->id, 'survey'));   // no number = only number-less (legacy) surveys
    }

    public function test_activate_needs_open_session_and_responses_endpoint_is_company_scoped(): void
    {
        $id = $this->postJson('/api/v1/baileys/surveys', $this->payload())->json('survey.id');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/sessions/c1' => Http::sequence()->push(['state' => 'none'])->push(['state' => 'open'])]);
        $this->postJson("/api/v1/baileys/surveys/$id/activate")->assertStatus(422);
        $this->postJson("/api/v1/baileys/surveys/$id/activate")->assertOk();

        $other = $this->makeCompany(['baileys_session_id' => 'c2']);
        $foreign = BaileysSurvey::create(['company_id' => $other->id, 'name' => 'X']);
        $this->getJson("/api/v1/baileys/surveys/{$foreign->id}/responses")->assertNotFound();
    }

    public function test_responses_endpoint_returns_answers_keyed_by_question_key(): void
    {
        Http::fake(['gw.test/*' => Http::response(['ok' => true])]);
        $s = $this->survey();
        $this->runner()->start($this->company, $s, self::CHAT);
        $r = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $r->fresh(), null, 'Asha', 'M1');

        $row = $this->getJson("/api/v1/baileys/surveys/{$s->id}/responses")->assertOk()->json('data.0');
        $this->assertSame(['name' => 'Asha'], $row['answers']);
        $this->assertSame('919876543210', $row['phone']);
    }

    public function test_a_tap_on_an_earlier_questions_button_is_not_stored_for_the_current_question(): void
    {
        $payload = $this->payload(['questions' => [
            ['key' => 'happy', 'text' => 'Happy?', 'type' => 'choice', 'options' => ['Yes', 'No'], 'required' => true],
            ['key' => 'size', 'text' => 'Size?', 'type' => 'choice', 'options' => ['Yes', 'No', 'Maybe'], 'required' => true],
        ]]);
        $id = $this->postJson('/api/v1/baileys/surveys', $payload)->json('survey.id');
        $survey = BaileysSurvey::find($id);
        $q1 = $survey->questions()->where('key', 'happy')->value('id');

        $this->runner()->start($this->company, $survey, self::CHAT);
        $r = BaileysSurveyResponse::first();
        $this->runner()->answer($this->company, $r->fresh(), "q{$q1}o0", 'Yes', 'M1');
        $this->assertSame(1, BaileysSurveyAnswer::count());

        $this->runner()->answer($this->company, $r->fresh(), "q{$q1}o1", 'No', 'M2');   // scrolled up and tapped Q1's "No"
        $this->assertSame(1, BaileysSurveyAnswer::count());
        $this->assertSame('waiting', $r->fresh()->state);
    }

    public function test_activating_when_the_gateway_is_unreachable_is_a_clear_422(): void
    {
        $id = $this->postJson('/api/v1/baileys/surveys', $this->payload())->json('survey.id');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('refused')]);
        $this->postJson("/api/v1/baileys/surveys/$id/activate")->assertStatus(422)->assertJsonPath('message', 'Connect a Baileys number first.');
    }

    public function test_create_needs_one_of_the_companys_own_numbers_and_list_can_filter(): void
    {
        $bad = $this->payload(); unset($bad['number_id']);
        $this->postJson('/api/v1/baileys/surveys', $bad)->assertStatus(422);
        $this->postJson('/api/v1/baileys/surveys', $this->payload())->assertCreated();
        $second = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Second', 'phone' => '933', 'session_id' => 'c1n2']);
        $this->assertCount(1, $this->getJson('/api/v1/baileys/surveys?number_id=' . $this->number->id)->json('surveys'));
        $this->assertCount(0, $this->getJson('/api/v1/baileys/surveys?number_id=' . $second->id)->json('surveys'));
    }

    public function test_survey_questions_and_the_thank_you_are_kept_as_bot_messages_in_chats(): void
    {
        $this->runner()->start($this->company, $this->survey(), self::CHAT);
        $r = BaileysSurveyResponse::first();
        foreach (['Asha', '31'] as $i => $a) { $this->runner()->answer($this->company, $r->fresh(), null, $a, 'M' . $i); }
        $plan = \App\Modules\BaileysButtons\Models\BaileysSurveyQuestion::where('key', 'plan')->value('id');
        $this->runner()->answer($this->company, $r->fresh(), "q{$plan}o0", 'Basic', 'M9');

        $out = \App\Modules\BaileysButtons\Models\BaileysMessage::where('direction', 'out')->orderBy('id')->pluck('content')->all();
        $this->assertSame(['Your name?', 'Your age?', "Which plan?\n• Basic\n• Pro", 'Thanks a lot!'], $out);
    }
}
