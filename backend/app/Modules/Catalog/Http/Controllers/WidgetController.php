<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ChatWidget;
use App\Models\WidgetConversation;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\Rule;

class WidgetController extends Controller
{
    public function index(): JsonResponse
    {
        $widgets = ChatWidget::where('company_id', auth()->user()->company_id)->get();
        $live = $this->liveCounts($widgets->pluck('id')->all());
        return response()->json([
            'widgets'   => $widgets->map(fn ($w) => $this->present($w, $live[$w->id] ?? ['chats' => 0, 'leads' => 0])),
            'ai_configured' => $this->aiConfigured(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireOrigins($request);
        $data = $this->withAiGuard($this->validated($request));

        $w = ChatWidget::create(array_merge($data, [
            'company_id' => auth()->user()->company_id,
        ]));
        return response()->json(['message' => 'Widget created.', 'widget' => $this->present($w)], 201);
    }

    /** An open widget lets any website spend the company's AI credits and create fake leads — at least one allowed domain is required. */
    private function requireOrigins(Request $request): void
    {
        $origins = array_filter((array) $request->input('allowed_origins', []), fn ($o) => is_string($o) && trim($o) !== '');
        if (!$origins) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'allowed_origins' => 'Add at least one allowed website domain (e.g. acme.com) — otherwise any site could embed your widget and use your AI credits.',
            ]);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $w = $this->find($id);
        if ($request->has('allowed_origins') || $request->boolean('is_active', $w->is_active)) {
            $this->requireOrigins($request);
        }
        $w->update($this->withAiGuard($this->validated($request, false)));
        return response()->json(['message' => 'Widget updated.', 'widget' => $this->present($w->fresh())]);
    }

    /** Uploads the launcher GIF / image and returns its public URL + natural size. The widget form then saves the URL in branding. */
    public function uploadLauncherImage(Request $request): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'mimes:gif,png,jpg,jpeg,webp', 'max:2048']]);   // KB → 2 MB
        $file = $request->file('image');
        [$w, $h] = @getimagesize($file->getRealPath()) ?: [null, null];
        $path = $file->store('widget-launchers/' . auth()->user()->company_id, 'public');
        return response()->json([
            'url'    => $this->secureUrl(\Illuminate\Support\Facades\Storage::disk('public')->url($path)),
            'width'  => $w,
            'height' => $h,
            'bytes'  => $file->getSize(),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->find($id)->delete();
        return response()->json(['message' => 'Widget deleted.']);
    }

    public function conversations(Request $request, int $id): JsonResponse
    {
        $this->find($id);
        $rows = WidgetConversation::where('chat_widget_id', $id)
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('mine'), fn ($q) => $q->whereHas('lead', fn ($l) => $l->where('assigned_to', auth()->id())))
            ->with(['lead:id,stage'])
            ->orderByDesc('last_message_at')
            ->paginate(30);
        return response()->json($rows);
    }

    public function conversation(int $id, int $conversationId): JsonResponse
    {
        $this->find($id);
        $convo = WidgetConversation::where('chat_widget_id', $id)->where('id', $conversationId)->firstOrFail();
        return response()->json([
            'conversation' => $convo->load('lead:id,stage,assigned_to'),
            'messages'     => $convo->messages()->get(),
        ]);
    }

    // ── helpers ──

    /** True when the company has an AI provider key set up (own key or platform fallback). */
    private function aiConfigured(): bool
    {
        return app(\App\Modules\WaChat\Services\Rag\LlmClient::class)->isConfigured(auth()->user()->company);
    }

    /** The AI fallback can't be switched on until AI is set up. */
    private function withAiGuard(array $data): array
    {
        if (!empty($data['ai_fallback_enabled']) && !$this->aiConfigured()) {
            $data['ai_fallback_enabled'] = false;
        }
        return $data;
    }

    /**
     * The "N chats · N leads" a widget shows, counted from the real conversations with the SAME rule the chats inbox lists by (a message,
     * or the visitor left details / became a lead / is in a live chat). The stored conversations_count / leads_count columns only ever go
     * up when a conversation is created — they counted visitors who never typed, so the page promised more chats than the inbox could show.
     * @param int[] $widgetIds
     * @return array<int,array{chats:int,leads:int}>
     */
    private function liveCounts(array $widgetIds): array
    {
        if (!$widgetIds) { return []; }
        $rows = \Illuminate\Support\Facades\DB::table('widget_conversations as wc')->whereIn('wc.chat_widget_id', $widgetIds)
            ->whereRaw("(EXISTS (SELECT 1 FROM widget_messages x WHERE x.widget_conversation_id = wc.id)
                         OR (wc.visitor_phone IS NOT NULL AND wc.visitor_phone <> '') OR wc.lead_id IS NOT NULL OR wc.contact_id IS NOT NULL
                         OR wc.live_status IN ('waiting', 'live'))")
            ->selectRaw("wc.chat_widget_id, COUNT(*) AS chats,
                         SUM(CASE WHEN wc.lead_id IS NOT NULL AND EXISTS (SELECT 1 FROM leads l WHERE l.id = wc.lead_id AND l.deleted_at IS NULL) THEN 1 ELSE 0 END) AS leads")
            ->groupBy('wc.chat_widget_id')->get();
        return $rows->mapWithKeys(fn ($r) => [(int) $r->chat_widget_id => ['chats' => (int) $r->chats, 'leads' => (int) $r->leads]])->all();
    }

    private function present(ChatWidget $w, ?array $live = null): array
    {
        $live ??= $this->liveCounts([$w->id])[$w->id] ?? ['chats' => 0, 'leads' => 0];
        return array_merge($w->toArray(), [
            'conversations_count' => $live['chats'],
            'leads_count'         => $live['leads'],
            'embed_snippet' => $this->snippet($w),
            'script_url'    => $this->secureUrl("/api/v1/public/widget/{$w->public_key}.js"),
        ]);
    }

    /** Always https for real hosts so the embed never trips mixed-content on https sites. */
    private function secureUrl(string $path): string
    {
        $u = url($path);
        $host = parse_url($u, PHP_URL_HOST);
        return in_array($host, ['localhost', '127.0.0.1'], true) ? $u : preg_replace('#^http://#', 'https://', $u);
    }

    private function snippet(ChatWidget $w): string
    {
        $url = $this->secureUrl("/api/v1/public/widget/{$w->public_key}.js");
        return "<script async src=\"{$url}\"></script>";
    }

    private function validated(Request $request, bool $creating = true): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return $request->validate([
            'name'               => [$req, 'string', 'max:120'],
            'is_active'          => ['sometimes', 'boolean'],
            'agent_name'         => ['sometimes', 'string', 'max:80'],
            'greeting'           => ['sometimes', 'string', 'max:500'],
            'branding'           => ['sometimes', 'nullable', 'array'],
            'branding.primary_color'    => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{3,8}$/'],   // widget header / launcher / visitor bubbles
            'branding.text_color'       => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{3,8}$/'],   // text + icons on the primary color
            'branding.chat_bg'          => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{3,8}$/'],   // background inside the chat area
            'branding.chat_text_color'  => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{3,8}$/'],   // text in the assistant / agent bubbles
            'branding.position'  => ['sometimes', 'nullable', Rule::in(['right', 'left', 'right-center', 'left-center'])],
            'branding.bottom_offset' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000'],
            'branding.center_gap' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:500'],
            'branding.center_top' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:500'],
            'branding.center_bottom' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:500'],
            'branding.side_offset' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:500'],
            'branding.url_mode'         => ['sometimes', 'nullable', Rule::in(['all', 'only', 'hide'])],   // where the widget shows: everywhere / only on url_patterns / everywhere except url_patterns
            'branding.url_patterns'     => ['sometimes', 'nullable', 'array', 'max:50'],
            'branding.url_patterns.*'   => ['string', 'max:200'],
            'branding.launcher_text' => ['sometimes', 'nullable', 'string', 'max:40'],
            'branding.launcher_style' => ['sometimes', 'nullable', Rule::in(['button', 'image', 'image_text'])],   // text button / GIF-or-image only / image beside the text
            'branding.launcher_image_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'branding.launcher_image_width' => ['sometimes', 'nullable', 'integer', 'min:32', 'max:240'],   // displayed width in px; height follows the image's ratio
            'allowed_origins'    => ['sometimes', 'nullable', 'array'],
            'allowed_origins.*'  => ['string', 'max:200'],
            'notify_emails'      => ['sometimes', 'nullable', 'array'],
            'notify_emails.*'    => ['email'],
            'notify_whatsapp'    => ['sometimes', 'nullable', 'array'],
            'notify_whatsapp.*'  => ['string', 'max:20'],
            'live_chat_enabled'  => ['sometimes', 'boolean'],
            'live_max_per_staff' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'live_wait_seconds'  => ['sometimes', 'integer', 'min:15', 'max:900'],
            'ai_fallback_enabled' => ['sometimes', 'boolean'],
            'wa_session_id'      => ['sometimes', 'nullable', 'string', 'max:100'],
            'flow_builder_id'    => ['sometimes', 'nullable', 'integer', Rule::exists('flow_builders', 'id')->where('company_id', auth()->user()->company_id)],
        ]);
    }

    private function find(int $id): ChatWidget
    {
        return ChatWidget::where('id', $id)->where('company_id', auth()->user()->company_id)->firstOrFail();
    }
}
