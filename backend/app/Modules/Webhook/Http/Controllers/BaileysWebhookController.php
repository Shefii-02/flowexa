<?php

namespace App\Modules\Webhook\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\Webhook\DTOs\InboundMessageDTO;
use App\Modules\Webhook\Services\WebhookService;
use Illuminate\Http\Request;

/** Receives button / list replies (and status changes) from the Baileys button gateway and feeds them to the flow like a Cloud button_reply. */
class BaileysWebhookController extends Controller
{
    public function handle(Request $r, WebhookService $svc)
    {
        $secret = (string) config('services.baileys_gateway.webhook_secret');
        $given  = (string) $r->header('X-Signature');
        if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $r->getContent(), $secret), $given)) {
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        if ($r->input('type') !== 'reply') {
            return response()->json(['ok' => true]);   // status events: nothing to do yet
        }

        $company = Company::where('baileys_session_id', $r->input('session'))->where('wa_channel', 'baileys')->first();
        if (!$company) {
            return response()->json(['ok' => true, 'ignored' => 'unknown session']);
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
