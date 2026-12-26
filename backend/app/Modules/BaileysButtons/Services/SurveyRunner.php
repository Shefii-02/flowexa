<?php

namespace App\Modules\BaileysButtons\Services;

use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysSurvey;
use App\Modules\BaileysButtons\Models\BaileysSurveyQuestion;
use App\Modules\BaileysButtons\Models\BaileysSurveyResponse;
use App\Modules\Flow\Support\BaileysGatewayClient;

/** Asks a survey one question per message (buttons / list / typed) and stores the answers. Progress lives in the response row. */
class SurveyRunner
{
    public function __construct(private BaileysMessageBuilder $builder, private BaileysGatewayClient $gw, private ActivityLogger $log, private NumberSession $sessions, private ChatLog $chat) {}

    public function matchTrigger(int $companyId, string $text, ?int $numberId = null): ?BaileysSurvey
    {
        $t = mb_strtolower(trim($text));
        if ($t === '') { return null; }
        return BaileysSurvey::where('company_id', $companyId)->where('status', 'active')->where('number_id', $numberId)->orderBy('id')->get()
            ->first(fn (BaileysSurvey $s) => collect($s->trigger_keywords)->contains(fn ($k) => mb_strtolower(trim((string) $k)) === $t));
    }

    public function start(Company $c, BaileysSurvey $survey, string $chatId): void
    {
        BaileysSurveyResponse::where('company_id', $c->id)->where('number_id', $survey->number_id)->where('chat_id', $chatId)->where('state', 'waiting')->update(['state' => 'done']);
        $first = $survey->questions()->first();
        if (!$first) { return; }
        $resp = BaileysSurveyResponse::create([
            'company_id' => $c->id, 'number_id' => $survey->number_id, 'survey_id' => $survey->id, 'chat_id' => $chatId, 'phone' => $this->phone($chatId),
            'state' => 'waiting', 'current_question_id' => $first->id,
        ]);
        $this->ask($c, $resp, $first);
    }

    public function answer(Company $c, BaileysSurveyResponse $resp, ?string $replyId, string $text, string $messageId): void
    {
        if ($resp->state !== 'waiting') { return; }
        if ($messageId !== '' && $messageId === $resp->last_message_id) { return; }
        $resp->update(['last_message_id' => $messageId !== '' ? $messageId : null]);

        $q = BaileysSurveyQuestion::find($resp->current_question_id);
        if (!$q) { $resp->update(['state' => 'done']); return; }

        $value = $this->accept($q, $replyId, $text);
        if ($value === null) { $this->ask($c, $resp, $q, $q->type === 'number' ? 'Please send a number.' : null); return; }

        $resp->answers()->create(['question_id' => $q->id, 'value' => $value]);
        $next = BaileysSurveyQuestion::where('survey_id', $q->survey_id)->where('sort_order', '>', $q->sort_order)->orderBy('sort_order')->orderBy('id')->first();
        if ($next) {
            $resp->update(['current_question_id' => $next->id]);
            $this->ask($c, $resp, $next);
            return;
        }
        $survey = BaileysSurvey::find($q->survey_id);
        $resp->update(['state' => 'done', 'current_question_id' => null]);
        $this->send($c, $resp, ['messaging_product' => 'whatsapp', 'to' => $resp->chat_id, 'type' => 'text', 'text' => ['body' => $survey?->thank_you ?: 'Thank you!']]);
        $this->log->log($c->id, 'survey.completed', "Survey \"{$survey?->name}\" completed by {$resp->phone}", $resp, [], null, $resp->number_id);
    }

    /** The answer to store, or null when it doesn't fit the question. */
    private function accept(BaileysSurveyQuestion $q, ?string $replyId, string $text): ?string
    {
        $text = trim($text);
        if ($q->type === 'choice') {
            $options = array_values($q->options ?? []);
            if ($replyId !== null) {   // a tapped button must belong to THIS question, not an earlier one further up the chat
                return preg_match('/^q(\d+)o(\d+)$/', $replyId, $m) && (int) $m[1] === $q->id && isset($options[(int) $m[2]]) ? (string) $options[(int) $m[2]] : null;
            }
            foreach ($options as $o) { if (mb_strtolower(trim((string) $o)) === mb_strtolower($text)) { return (string) $o; } }
            return null;
        }
        if ($text === '') { return $q->required ? null : ''; }
        if (!$q->required && mb_strtolower($text) === 'skip') { return ''; }
        if ($q->type === 'number') {
            $n = str_replace(',', '', $text);
            return is_numeric($n) ? $n : null;
        }
        return $text;
    }

    private function ask(Company $c, BaileysSurveyResponse $resp, BaileysSurveyQuestion $q, ?string $prefix = null): void
    {
        $to = $resp->chat_id;   // the chat's own address (works for privacy-id chats too)
        $body = ($prefix ? $prefix . "\n\n" : '') . $q->text;
        if ($q->type !== 'choice') {
            $this->send($c, $resp, ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => $body]]);
            return;
        }
        $options = array_values($q->options ?? []);
        $node = (new BaileysNode())->forceFill(['type' => count($options) <= 3 ? 'button' : 'list', 'message' => $body]);
        $kids = collect($options)->map(fn ($o, $i) => (new BaileysNode())->forceFill(['title' => (string) $o, 'reply_id' => 'q' . $q->id . 'o' . $i]));
        foreach ($this->builder->build($node, $kids, $to) as $payload) { $this->send($c, $resp, $payload); }
    }

    private function send(Company $c, BaileysSurveyResponse $resp, array $payload): void
    {
        $session = $this->sessions->idFor($c, $resp->number_id);
        $r = ($payload['type'] ?? null) === 'interactive'
            ? $this->gw->sendInteractive($session, $payload['to'], $payload)
            : $this->gw->sendText($session, $payload['to'], (string) $payload['text']['body']);
        $this->chat->outbound($c->id, $resp->number_id, $resp->chat_id, $payload, (bool) $r['ok'], $r['error'] ?? null, $r['messageId'] ?? null);
        if (!$r['ok']) { $this->log->log($c->id, 'send.failed', 'Could not send a survey question: ' . ($r['error'] ?? 'unknown error'), $resp, [], null, $resp->number_id); }
    }

    private function phone(string $chatId): string { return preg_replace('/\D/', '', explode('@', $chatId)[0]); }
}
