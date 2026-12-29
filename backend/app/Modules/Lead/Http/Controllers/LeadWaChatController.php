<?php

namespace App\Modules\Lead\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Modules\Lead\Services\LeadService;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Models\WahaSession;
use App\Modules\WaChat\Services\WaChatSendService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * A lead's WhatsApp Chat (open-wa) conversation, read live from the chat gateway:
 *   GET {gateway}/api/sessions/{session}/messages?chatId=88630978687215@lid&limit=100
 *
 * A WA Chat contact that arrived through a privacy id ("@lid") has no phone number, so the chat can't be found from "phone" — it is
 * found from the chat id the message came from (stored on the contact as wa_id). While reading, the gateway is also asked which real
 * number that id belongs to, so the contact can be filled in with it.
 */
class LeadWaChatController extends Controller
{
    public function __construct(private readonly LeadService $leads, private readonly WaChatSendService $sender) {}

    private function base(): string
    {
        return rtrim(preg_replace('#/api/?$#', '', (string) config('services.open_wa.base_url')), '/');
    }

    /** GET /leads/{lead}/wa-chat?limit=100 */
    public function show(Request $request, int $lead): JsonResponse
    {
        $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:200']]);
        $u = auth()->user();
        $l = $this->leads->show($lead, $u->company_id, $u->id, $u->hasPermission('leads.view_all'));
        $contact = $l->contact;
        $limit = (int) ($request->integer('limit') ?: 100);

        $empty = ['available' => false, 'chat_id' => null, 'session' => null, 'messages' => [], 'total' => 0,
                  'phone_is_real' => $contact?->phoneLooksReal() ?? false, 'resolved_phone' => null, 'phone_conflict' => null];
        if (!$contact || !config('services.open_wa.base_url') || !$u->company?->wa_chat_token) {
            return response()->json($empty);
        }

        // the session the lead came in on first, then the company's others
        $sessions = WahaSession::where('company_id', $u->company_id)
            ->orderByRaw('id = ? desc', [$l->origin_type === 'wa_session' ? (int) $l->origin_id : 0])->orderBy('id')->limit(5)->get();
        if ($sessions->isEmpty()) {
            return response()->json($empty);
        }

        $found = null;
        foreach ($this->chatCandidates($contact) as $chatId) {
            foreach ($sessions as $session) {
                $r = $this->messages($u->company->wa_chat_token, $session, $chatId, $limit);
                if ($r !== null && count($r['messages']) > 0) { $found = [$session, $chatId, $r]; break 2; }
            }
        }

        $chatId = $found[1] ?? ($contact->wa_id ?: null);
        $session = $found[0] ?? $sessions->first();
        if ($found && !$contact->wa_id) {
            $contact->forceFill(['wa_id' => $chatId])->saveQuietly();   // next time we go straight to this chat
        }

        // is there a real number behind a privacy id? The server finds it AND saves it (the same resolver the inbound job and the hourly
        // sweep use) — the page only shows the result. A number somebody else already holds is reported, never overwritten.
        $resolved = null; $conflict = null; $saved = null; $mergedInto = null;
        if ($chatId && str_ends_with($chatId, '@lid') && !$contact->phoneLooksReal()) {
            $r = app(\App\Modules\WaChat\Services\RealNumberResolver::class)->resolve($contact, $session);
            if ($r['outcome'] === 'saved') {
                $saved = $r['phone'];
                $contact->refresh();
            } elseif ($r['outcome'] === 'merged') {
                // this contact was folded into the one that already had the number — the page refreshes onto that contact
                $saved = $r['phone'];
                $mergedInto = ['id' => $r['other_id'], 'name' => $r['other_name']];
            } elseif ($r['outcome'] === 'conflict') {
                $resolved = $r['phone'];
                $conflict = isset($r['other_id']) ? ['id' => $r['other_id'], 'name' => $r['other_name'], 'deleted' => $r['other_deleted']] : null;
            }
        }

        return response()->json([
            'available'      => $found !== null,
            'chat_id'        => $chatId,
            'session'        => $session ? ['id' => $session->id, 'name' => $session->shownName(), 'session_name' => $session->session_name] : null,
            'messages'       => $found ? $found[2]['messages'] : [],
            'total'          => $found ? $found[2]['total'] : 0,
            'phone_is_real'  => $mergedInto ? true : $contact->phoneLooksReal(),
            'merged_into'    => $mergedInto,
            'resolved_phone' => $resolved,      // only set when someone else already has that number
            'real_number_saved' => $saved,      // the real number was just found and saved on the contact
            'phone_conflict' => $conflict,
        ]);
    }

    /**
     * POST /leads/{lead}/wa-chat/send  {text, chat_id, session_id}
     * Sends a normal chat message (free, like typing in the inbox) from one of the company's sessions to the lead's WhatsApp chat.
     * chat_id / session_id must be the ones GET .../wa-chat reported — a chat id is only accepted if it belongs to this contact.
     */
    public function send(Request $request, int $lead): JsonResponse
    {
        $data = $request->validate([
            'text'       => ['required', 'string', 'max:4000'],
            'chat_id'    => ['required', 'string', 'max:100'],
            'session_id' => ['required', 'integer'],
            'reply_to'   => ['nullable', 'string', 'max:200'],   // the WhatsApp id of the message being replied to
        ]);
        $u = auth()->user();
        $l = $this->leads->show($lead, $u->company_id, $u->id, $u->hasPermission('leads.view_all'));
        $contact = $l->contact;
        $token = $u->company?->wa_chat_token;
        if (!$contact || !$token || !config('services.open_wa.base_url')) {
            return response()->json(['message' => WaChatSendService::NOT_SET_UP], 409);
        }
        if (!in_array($data['chat_id'], $this->chatCandidates($contact), true)) {
            return response()->json(['message' => 'That chat does not belong to this lead.'], 422);
        }
        $session = WahaSession::where('company_id', $u->company_id)->find($data['session_id']);
        if (!$session) {
            return response()->json(['message' => 'That WhatsApp session no longer exists.'], 422);
        }

        try {
            $this->sender->sendText($u->company, $session, $data['chat_id'], $data['text'], $data['reply_to'] ?? null);   // a free chat message, the same send the AI connector uses
        } catch (WaChatGatewayException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
        return response()->json(['message' => 'Sent.']);
    }

    /** Resolves the lead's contact + the session + checks the chat id belongs to the contact. @return array{0: \App\Models\User, 1: \App\Models\Contact, 2: WahaSession}|JsonResponse */
    private function target(int $lead, string $chatId, int $sessionId): array|JsonResponse
    {
        $u = auth()->user();
        $l = $this->leads->show($lead, $u->company_id, $u->id, $u->hasPermission('leads.view_all'));
        $contact = $l->contact;
        if (!$contact || !$u->company?->wa_chat_token || !config('services.open_wa.base_url')) {
            return response()->json(['message' => WaChatSendService::NOT_SET_UP], 409);
        }
        if (!in_array($chatId, $this->chatCandidates($contact), true)) {
            return response()->json(['message' => 'That chat does not belong to this lead.'], 422);
        }
        $session = WahaSession::where('company_id', $u->company_id)->find($sessionId);
        if (!$session) {
            return response()->json(['message' => 'That WhatsApp session no longer exists.'], 422);
        }

        return [$u, $contact, $session];
    }

    /**
     * POST /leads/{lead}/wa-chat/send-media  multipart {file, chat_id, session_id, voice?, reply_to?, caption?}
     * A photo / video / document / audio file — or, with voice=1, a voice note recorded in the browser (converted to something WhatsApp plays).
     */
    public function sendMedia(Request $request, int $lead): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:16384'], 'chat_id' => ['required', 'string', 'max:100'], 'session_id' => ['required', 'integer'],
            'voice' => ['nullable', 'boolean'], 'reply_to' => ['nullable', 'string', 'max:200'], 'caption' => ['nullable', 'string', 'max:1024'],
        ]);
        $t = $this->target($lead, $data['chat_id'], (int) $data['session_id']);
        if ($t instanceof JsonResponse) { return $t; }
        [$u, , $session] = $t;
        $file = $request->file('file');

        try {
            if ($request->boolean('voice')) {
                $v = \App\Support\VoiceNoteConverter::store($file, (int) $u->company_id);
                [$type, $url, $name, $caption] = ['audio', $v['url'], $v['name'], null];
            } else {
                $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
                $type = str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : (str_starts_with($mime, 'audio/') ? 'audio' : 'document'));
                $path = $file->store('wa-outbound/' . $u->company_id, 'public');
                $url  = \Illuminate\Support\Facades\Storage::disk('public')->url($path);
                if (!preg_match('#^https?://#i', $url)) { $url = url($url); }
                [$name, $caption] = [$file->getClientOriginalName(), trim((string) ($data['caption'] ?? '')) ?: null];
            }
            // a recording that is Ogg/Opus goes out as a real voice message (mic bubble); an MP4/AAC one (Safari) as an audio file
            $this->sender->sendMedia($u->company, $session, $data['chat_id'], $type, $url, $caption, $name, $data['reply_to'] ?? null, $request->boolean('voice') && str_ends_with((string) $name, '.ogg'));
        } catch (WaChatGatewayException $e) {
            $this->logMediaFailure($request, $lead, $e);
            return response()->json(['message' => $e->getMessage()], $e->status);
        } catch (\RuntimeException $e) {
            $this->logMediaFailure($request, $lead, $e);
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Sent.']);
    }

    /** A file that would not send leaves a line in the log with what was uploaded, so "voice note not sending" can be traced (ffmpeg missing, gateway refusing the type …). */
    private function logMediaFailure(Request $request, int $lead, \Throwable $e): void
    {
        $f = $request->file('file');
        \Illuminate\Support\Facades\Log::warning('WA Chat send-media failed: ' . $e->getMessage(), [
            'lead' => $lead, 'voice' => $request->boolean('voice'), 'client_mime' => $f?->getClientMimeType(), 'size' => $f?->getSize(), 'ffmpeg' => (string) env('FFMPEG_PATH', 'ffmpeg'),
        ]);
    }

    /**
     * GET /leads/{lead}/wa-chat/media?chat_id=&session_id=&message_id=
     * The real file of one message (voice note, video, photo, document) that the thread list left out because it was big or old. The bytes
     * come from the gateway's stored copy and are streamed to the signed-in person only — never exposed with the gateway key.
     */
    public function mediaFile(Request $request, int $lead)
    {
        $data = $request->validate(['chat_id' => ['required', 'string', 'max:100'], 'session_id' => ['required', 'integer'], 'message_id' => ['required', 'string', 'max:200']]);
        $t = $this->target($lead, $data['chat_id'], (int) $data['session_id']);
        if ($t instanceof JsonResponse) { return $t; }
        [$u, , $session] = $t;

        try {
            $res = Http::withHeaders(['X-API-Key' => $u->company->wa_chat_token])->timeout(40)
                ->get("{$this->base()}/api/sessions/{$session->session_name}/messages/" . rawurlencode($data['chat_id']) . '/' . rawurlencode($data['message_id']) . '/media');
        } catch (\Throwable) {
            return response()->json(['message' => 'Could not reach the WhatsApp gateway.'], 502);
        }
        if ($res->status() === 404) {
            return response()->json(['message' => 'WhatsApp did not keep a copy of this file, so it cannot be shown here. Open it on the phone.'], 404);
        }
        if (!$res->successful()) {
            return response()->json(['message' => 'The file could not be loaded (gateway answered HTTP ' . $res->status() . ').'], 422);
        }

        return response($res->body(), 200, [
            'Content-Type' => (string) ($res->header('Content-Type') ?: 'application/octet-stream'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** POST /leads/{lead}/wa-chat/react  {chat_id, session_id, message_id, emoji} — an empty emoji removes our reaction. */
    public function react(Request $request, int $lead): JsonResponse
    {
        $data = $request->validate([
            'chat_id' => ['required', 'string', 'max:100'], 'session_id' => ['required', 'integer'],
            'message_id' => ['required', 'string', 'max:200'], 'emoji' => ['present', 'nullable', 'string', 'max:16'],
        ]);
        $t = $this->target($lead, $data['chat_id'], (int) $data['session_id']);
        if ($t instanceof JsonResponse) { return $t; }
        [$u, , $session] = $t;

        try {
            $this->sender->react($u->company, $session, $data['chat_id'], $data['message_id'], (string) ($data['emoji'] ?? ''));
        } catch (WaChatGatewayException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json(['message' => 'Reacted.']);
    }

    /** The chat ids this contact's conversation could be under, most likely first. @return string[] */
    private function chatCandidates(Contact $c): array
    {
        $digits = preg_replace('/\D+/', '', (string) $c->phone);
        $ids = [];
        if ($c->wa_id) { $ids[] = $c->wa_id; }
        if ($digits !== '') {
            $ids = array_merge($ids, $c->phoneLooksReal() ? ["{$digits}@c.us", "{$digits}@lid"] : ["{$digits}@lid", "{$digits}@c.us"]);
        }
        foreach ((array) ($c->phone_aliases ?? []) as $a) {
            $ids[] = preg_replace('/\D+/', '', (string) $a) . '@lid';
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /** @return array{messages: array<int,array>, total: int}|null  null = the gateway could not be reached / refused */
    private function messages(string $token, WahaSession $session, string $chatId, int $limit): ?array
    {
        try {
            $res = Http::withHeaders(['X-API-Key' => $token])->timeout(8)
                ->get("{$this->base()}/api/sessions/{$session->session_name}/messages", ['chatId' => $chatId, 'limit' => $limit]);
        } catch (\Throwable) {
            return null;
        }
        if (!$res->successful()) {
            return null;
        }
        $rows = $res->json('messages') ?? [];
        $out = collect($rows)->map(function ($m) {
            $meta = is_array($m['metadata'] ?? null) ? $m['metadata'] : [];
            $media = $this->media($meta['media'] ?? null);
            // the gateway's type, tidied: older rows carry whatsapp-web.js tokens, and a media message with no type is recognised by its mimetype
            $type = match ($m['type'] ?? 'text') { 'chat' => 'text', 'ptt' => 'voice', 'vcard', 'multi_vcard' => 'contact', default => (string) ($m['type'] ?? 'text') };
            if (in_array($type, ['unknown', '', 'text'], true) && $media && !empty($media['mimetype'])) {
                $mt = (string) $media['mimetype'];
                $type = str_starts_with($mt, 'image/') ? 'image' : (str_starts_with($mt, 'video/') ? 'video' : (str_starts_with($mt, 'audio/') ? 'audio' : 'document'));
            }
            $content = ['body' => (string) ($m['body'] ?? '')];
            if ($media) { $content['media'] = $media; }
            if (is_array($meta['location'] ?? null)) { $content['location'] = $meta['location']; }

            return [
                'id'         => $m['id'] ?? $m['waMessageId'] ?? uniqid(),
                'wa_message_id' => $m['waMessageId'] ?? null,   // what the gateway needs to quote or react to this message
                'direction'  => ($m['direction'] ?? '') === 'outgoing' ? 'outbound' : 'inbound',
                'type'       => $type,
                'content'    => $content,
                'created_at' => $m['createdAt'] ?? (isset($m['timestamp']) ? \Illuminate\Support\Carbon::createFromTimestamp((int) $m['timestamp'])->toIso8601String() : null),
                'status'     => ($m['direction'] ?? '') === 'outgoing' ? ($m['status'] ?? $m['ack'] ?? $m['ackStatus'] ?? null) : null,   // sent · delivered · read … when the gateway says (drawn as ticks)
                'origin'     => $m['origin'] ?? null,        // ai | manual | chatbot — for outgoing messages
                'sent_by'    => !empty($m['origin']) && $m['origin'] !== 'manual' ? ['name' => $m['origin'] === 'ai' ? 'AI agent' : 'Chatbot'] : null,
            ];
        })->filter(fn ($m) => $m['created_at'])->sortBy('created_at')->values()->all();

        return ['messages' => $out, 'total' => (int) ($res->json('total') ?? count($out))];
    }

    /**
     * A gateway message's media in the shape the apps draw: a ready-to-use url (a link, or the inline base64 as a data: url when it is small
     * enough), its mimetype and file name. Media too big to send along (or withheld by the gateway) is flagged `omitted` so the screen can say so.
     */
    private function media(mixed $media): ?array
    {
        if (!is_array($media)) { return null; }
        $mime = (string) ($media['mimetype'] ?? '');
        $name = $media['filename'] ?? null;
        $data = is_string($media['data'] ?? null) ? $media['data'] : '';
        if ($data !== '' && preg_match('#^https?://#i', $data)) {
            return ['url' => $data, 'mimetype' => $mime, 'filename' => $name];
        }
        if ($data !== '' && empty($media['omitted']) && strlen($data) <= 3_000_000) {   // ~2.2 MB of file; bigger ones are left out of a preview list
            return ['url' => 'data:' . ($mime ?: 'application/octet-stream') . ';base64,' . $data, 'mimetype' => $mime, 'filename' => $name];
        }

        return ['omitted' => true, 'mimetype' => $mime, 'filename' => $name];
    }

    /** The real number (digits) behind a privacy id, or null when the gateway cannot map it. */
    private function resolvePhone(string $token, WahaSession $session, string $chatId): ?string
    {
        try {
            $res = Http::withHeaders(['X-API-Key' => $token])->timeout(8)
                ->get("{$this->base()}/api/sessions/{$session->session_name}/contacts/" . rawurlencode($chatId) . '/phone');
        } catch (\Throwable) {
            return null;
        }
        $phone = $res->successful() ? preg_replace('/\D+/', '', (string) $res->json('phone')) : '';
        return strlen($phone) >= 7 && strlen($phone) <= 15 ? $phone : null;
    }
}
