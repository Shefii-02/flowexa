<?php

namespace App\Modules\Webhook\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\BaileysButtons\Models\BaileysWebhookLog;
use App\Modules\BaileysButtons\Services\BaileysInboundRouter;
use App\Modules\BaileysButtons\Services\ChatLog;
use App\Modules\Webhook\DTOs\InboundMessageDTO;
use App\Modules\Webhook\Services\WebhookService;
use Illuminate\Http\Request;

/**
 * Receives button / list replies, typed text and status changes from the Baileys button gateway.
 * Flow Chat Button flows / surveys get them first (per number); a button reply nobody there claims still reaches the
 * Cloud-flow path for a company whose flow channel is "baileys". Every event is written to baileys_webhook_logs.
 */
class BaileysWebhookController extends Controller
{
    public function handle(Request $r, WebhookService $svc, BaileysInboundRouter $router, ChatLog $chat)
    {
        $secret = (string) config('services.baileys_gateway.webhook_secret');
        $given  = (string) $r->header('X-Signature');
        if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $r->getContent(), $secret), $given)) {
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $type    = (string) $r->input('type');
        $session = (string) $r->input('session');
        $number  = $session !== '' ? BaileysNumber::where('session_id', $session)->first() : null;
        $company = $number ? Company::find($number->company_id) : ($session !== '' ? Company::where('baileys_session_id', $session)->first() : null);
        $log = fn (string $outcome, ?string $detail = null) => $this->record($r, $company?->id, $number?->id, $session, $type, $outcome, $detail);

        if (!in_array($type, ['reply', 'text'], true)) {
            $log('handled', $type === 'status' ? 'status: ' . $r->input('state') : null);
            return response()->json(['ok' => true]);   // status events: nothing to do yet
        }
        if (!$company) {
            $log('ignored', 'unknown session');
            return response()->json(['ok' => true, 'ignored' => 'unknown session']);
        }

        // Flow Chat Button → Chats: keep every customer message, whether or not a flow picks it up
        $chat->inbound(
            $company->id, $number?->id, (string) $r->input('chatId'),
            (string) ($type === 'reply' ? ($r->input('title') ?: $r->input('buttonId')) : $r->input('text')),
            $type, (string) $r->input('messageId'), $r->input('name') ? (string) $r->input('name') : null,
        );

        try {
            // Flow Chat Button flows / surveys run whatever the company's flow channel is set to
            $handled = $router->route(
                $company, (string) $r->input('chatId'),
                $type === 'reply' ? (string) $r->input('buttonId') : null,
                (string) ($type === 'reply' ? $r->input('title') : $r->input('text')),
                (string) $r->input('messageId'),
                $number?->id,
            );
            if ($handled) {
                $log('handled');
                return response()->json(['ok' => true]);
            }
            // The Cloud flow answers from the company's main session, so only that session's replies may reach it
            $fromMain = $number === null || $number->session_id === $company->baileys_session_id;
            if ($type === 'text' || $company->wa_channel !== 'baileys' || !$fromMain) {
                $log('ignored', 'no active flow or survey');
                return response()->json(['ok' => true, 'ignored' => 'no active flow or survey']);   // typed text never reaches the Cloud flow
            }

            $phone = preg_replace('/\D/', '', explode('@', (string) $r->input('chatId'))[0]);
            $svc->handleInbound($company, new InboundMessageDTO(
                phone: $phone, waId: $phone, messageId: (string) $r->input('messageId'), type: 'interactive',
                text: (string) $r->input('title'), interactiveType: 'button_reply',
                replyId: (string) $r->input('buttonId'), replyTitle: (string) $r->input('title'),
                rawPayload: ['via' => 'baileys', 'mode' => $r->input('via')],
            ));
            $log('handled', 'passed to the Cloud flow');
            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            $log('failed', mb_substr($e->getMessage(), 0, 500));
            throw $e;   // the gateway retries a non-2xx
        }
    }

    private function record(Request $r, ?int $companyId, ?int $numberId, string $session, string $type, string $outcome, ?string $detail): void
    {
        try {
            $payload = $r->all();
            foreach (['text', 'title'] as $long) {   // keep the log short: a customer can paste a whole page into a message
                if (isset($payload[$long]) && is_string($payload[$long])) { $payload[$long] = mb_substr($payload[$long], 0, 500); }
            }
            BaileysWebhookLog::create([
                'company_id' => $companyId, 'number_id' => $numberId, 'session' => $session !== '' ? mb_substr($session, 0, 64) : null, 'type' => mb_substr($type ?: 'unknown', 0, 20),
                'chat_id' => $r->input('chatId') ? mb_substr((string) $r->input('chatId'), 0, 100) : null,
                'outcome' => $outcome, 'detail' => $detail !== null ? mb_substr($detail, 0, 500) : null, 'payload' => $payload,
            ]);
        } catch (\Throwable) { /* logging must never break message handling */ }
    }
}
