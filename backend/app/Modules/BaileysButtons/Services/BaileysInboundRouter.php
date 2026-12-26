<?php

namespace App\Modules\BaileysButtons\Services;

use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysSurveyResponse;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Decides whether an inbound Baileys message belongs to a Flow Chat Button flow or survey.
 * Returns true when it was handled, false to let the existing (Cloud flow) path have it.
 */
class BaileysInboundRouter
{
    /** A conversation that has been quiet this long is considered abandoned, so it never swallows a later message. */
    public const SESSION_TTL_HOURS = 24;

    public function __construct(private ButtonFlowEngine $flows, private SurveyRunner $surveys, private ActivityLogger $log) {}

    public function route(Company $c, string $chatId, ?string $buttonId, string $text, string $messageId, ?int $numberId = null): bool
    {
        if ($chatId === '' || str_ends_with($chatId, '@g.us')) { return false; }

        // The gateway retries a webhook it thinks failed, so the same WhatsApp message can arrive twice: handle it once.
        $seen = "bb:msg:{$c->id}:{$numberId}:{$messageId}";
        if ($messageId !== '' && !Cache::add($seen, 1, 600)) { return true; }

        try {
            // One message at a time per chat, so two quick messages cannot both advance the same session.
            try { return Cache::lock("bb:chat:{$c->id}:{$numberId}:{$chatId}", 30)->block(5, fn () => $this->dispatch($c, $chatId, $buttonId, $text, $messageId, $numberId)); }
            catch (LockTimeoutException) { return $this->dispatch($c, $chatId, $buttonId, $text, $messageId, $numberId); }
        } catch (\Throwable $e) {
            if ($messageId !== '') { Cache::forget($seen); }   // the retry must get another go
            throw $e;
        }
    }

    private function dispatch(Company $c, string $chatId, ?string $buttonId, string $text, string $messageId, ?int $numberId): bool
    {
        $fresh = now()->subHours(self::SESSION_TTL_HOURS);

        // 1. a survey in progress takes every message
        $resp = BaileysSurveyResponse::where('company_id', $c->id)->where('number_id', $numberId)->where('chat_id', $chatId)->where('state', 'waiting')->where('updated_at', '>=', $fresh)->latest('id')->first();
        if ($resp) {
            if ($buttonId !== null && !str_starts_with($buttonId, "q{$resp->current_question_id}o")) { return false; }   // a button from some other message: not ours
            $this->surveys->answer($c, $resp, $buttonId, $text, $messageId);
            return $this->handled($c, $chatId, $text, $buttonId, $numberId);
        }

        // 2. typed trigger keyword: (re)start the flow / survey — also the way out of a flow that is waiting for a choice
        if ($buttonId === null) {
            if ($flow = $this->flows->matchTrigger($c->id, $text, $numberId)) {
                $this->flows->start($c, $flow, $chatId);
                return $this->handled($c, $chatId, $text, $buttonId, $numberId);
            }
            if ($survey = $this->surveys->matchTrigger($c->id, $text, $numberId)) {
                $this->surveys->start($c, $survey, $chatId);
                return $this->handled($c, $chatId, $text, $buttonId, $numberId);
            }
        }

        // 3. a flow in progress
        $session = BaileysFlowSession::where('company_id', $c->id)->where('number_id', $numberId)->where('chat_id', $chatId)->where('state', 'waiting')->where('updated_at', '>=', $fresh)->latest('id')->first();
        if ($session) {
            if ($buttonId !== null && !BaileysNode::find($session->node_id)?->children->contains('reply_id', $buttonId)) { return false; }   // e.g. a Cloud-flow button sent on the same number
            $this->flows->continue($c, $session, $buttonId, $text, $messageId);
            return $this->handled($c, $chatId, $text, $buttonId, $numberId);
        }

        // 4. nothing matched and nothing is in progress: a customer's first message gets the number's "any first message" flow (once a day per customer)
        if ($buttonId === null && ($any = $this->flows->matchAny($c->id, $numberId))) {
            $recent = BaileysFlowSession::where('company_id', $c->id)->where('number_id', $numberId)->where('chat_id', $chatId)->where('created_at', '>=', $fresh)->exists();
            if (!$recent) {
                $this->flows->start($c, $any, $chatId);
                return $this->handled($c, $chatId, $text, $buttonId, $numberId);
            }
        }
        return false;
    }

    private function handled(Company $c, string $chatId, string $text, ?string $buttonId, ?int $numberId): bool
    {
        $this->log->log($c->id, 'reply.received', 'Message from ' . preg_replace('/\D/', '', explode('@', $chatId)[0]) . ': ' . mb_substr($text !== '' ? $text : (string) $buttonId, 0, 80), null, [], null, $numberId);
        return true;
    }
}
