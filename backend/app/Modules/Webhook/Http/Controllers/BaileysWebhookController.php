<?php

namespace App\Modules\Webhook\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\BaileysButtons\Services\BaileysInboundRouter;
use App\Modules\Webhook\DTOs\InboundMessageDTO;
use App\Modules\Webhook\Services\WebhookService;
use Illuminate\Http\Request;

/** Receives button / list replies (and status changes) from the Baileys button gateway and feeds them to the flow like a Cloud button_reply. */
class BaileysWebhookController extends Controller
{
    public function handle(Request $r, WebhookService $svc, BaileysInboundRouter $router)
    {
        $secret = (string) config('services.baileys_gateway.webhook_secret');
        $given  = (string) $r->header('X-Signature');
        if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $r->getContent(), $secret), $given)) {
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $type = (string) $r->input('type');
        if (!in_array($type, ['reply', 'text'], true)) {
            return response()->json(['ok' => true]);   // status events: nothing to do yet
        }

        $company = Company::where('baileys_session_id', $r->input('session'))->first();
        if (!$company) {
            return response()->json(['ok' => true, 'ignored' => 'unknown session']);
        }

        // Flow Chat Button flows / surveys run whatever the company's flow channel is set to
        $handled = $router->route(
            $company, (string) $r->input('chatId'),
            $type === 'reply' ? (string) $r->input('buttonId') : null,
            (string) ($type === 'reply' ? $r->input('title') : $r->input('text')),
            (string) $r->input('messageId'),
        );
        if ($handled) {
            return response()->json(['ok' => true]);
        }
        if ($type === 'text' || $company->wa_channel !== 'baileys') {
            return response()->json(['ok' => true, 'ignored' => 'no active flow or survey']);   // typed text never reaches the Cloud flow
        }

        $phone = preg_replace('/\D/', '', explode('@', (string) $r->input('chatId'))[0]);
        $svc->handleInbound($company, new InboundMessageDTO(
            phone: $phone, waId: $phone, messageId: (string) $r->input('messageId'), type: 'interactive',
            text: (string) $r->input('title'), interactiveType: 'button_reply',
            replyId: (string) $r->input('buttonId'), replyTitle: (string) $r->input('title'),
            rawPayload: ['via' => 'baileys', 'mode' => $r->input('via')],
        ));

        return response()->json(['ok' => true]);
    }
}
