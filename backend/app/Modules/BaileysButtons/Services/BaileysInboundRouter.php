<?php

namespace App\Modules\BaileysButtons\Services;

use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Models\BaileysSurveyResponse;

/**
 * Decides whether an inbound Baileys message belongs to a Flow Chat Button flow or survey.
 * Returns true when it was handled, false to let the existing (Cloud flow) path have it.
 */
class BaileysInboundRouter
{
    /** A conversation that has been quiet this long is considered abandoned, so it never swallows a later message. */
    public const SESSION_TTL_HOURS = 24;

    public function __construct(private ButtonFlowEngine $flows, private SurveyRunner $surveys, private ActivityLogger $log) {}

    public function route(Company $c, string $chatId, ?string $buttonId, string $text, string $messageId): bool
    {
        if ($chatId === '' || str_ends_with($chatId, '@g.us')) { return false; }
        $fresh = now()->subHours(self::SESSION_TTL_HOURS);

        // 1. a survey in progress takes every message
        $resp = BaileysSurveyResponse::where('company_id', $c->id)->where('chat_id', $chatId)->where('state', 'waiting')->where('updated_at', '>=', $fresh)->latest('id')->first();
        if ($resp) {
            $this->surveys->answer($c, $resp, $buttonId, $text, $messageId);
            return $this->handled($c, $chatId, $text, $buttonId);
        }

        // 2. typed trigger keyword: (re)start the flow / survey — also the way out of a flow that is waiting for a choice
        if ($buttonId === null) {
            if ($flow = $this->flows->matchTrigger($c->id, $text)) {
                $this->flows->start($c, $flow, $chatId);
                return $this->handled($c, $chatId, $text, $buttonId);
            }
            if ($survey = $this->surveys->matchTrigger($c->id, $text)) {
                $this->surveys->start($c, $survey, $chatId);
                return $this->handled($c, $chatId, $text, $buttonId);
            }
        }

        // 3. a flow in progress
        $session = BaileysFlowSession::where('company_id', $c->id)->where('chat_id', $chatId)->where('state', 'waiting')->where('updated_at', '>=', $fresh)->latest('id')->first();
        if ($session) {
            $this->flows->continue($c, $session, $buttonId, $text, $messageId);
            return $this->handled($c, $chatId, $text, $buttonId);
        }
        return false;
    }

    private function handled(Company $c, string $chatId, string $text, ?string $buttonId): bool
    {
        $this->log->log($c->id, 'reply.received', 'Message from ' . preg_replace('/\D/', '', explode('@', $chatId)[0]) . ': ' . mb_substr($text !== '' ? $text : (string) $buttonId, 0, 80));
        return true;
    }
}
