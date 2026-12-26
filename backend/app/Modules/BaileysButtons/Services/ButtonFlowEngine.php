<?php

namespace App\Modules\BaileysButtons\Services;

use App\Models\Company;
use App\Modules\BaileysButtons\Jobs\ContinueAfterDelay;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\Flow\Support\BaileysGatewayClient;

/**
 * Runs a Baileys flow for one chat. A node's message goes out when it is reached; button/list nodes then wait for the chosen
 * child (matched by reply_id), a capture node waits for typed text, a delay node waits for its queued job. Progress lives in
 * baileys_flow_sessions so it survives restarts.
 */
class ButtonFlowEngine
{
    private const MAX_STEPS = 50;

    public function __construct(private BaileysMessageBuilder $builder, private BaileysGatewayClient $gw, private ActivityLogger $log, private NumberSession $sessions, private ChatLog $chat) {}

    public function matchTrigger(int $companyId, string $text, ?int $numberId = null): ?BaileysFlow
    {
        $t = mb_strtolower(trim($text));
        if ($t === '') { return null; }
        return BaileysFlow::where('company_id', $companyId)->where('status', 'active')->where('number_id', $numberId)->orderBy('id')->get()
            ->first(fn (BaileysFlow $f) => collect($f->trigger_keywords)->contains(fn ($k) => mb_strtolower(trim((string) $k)) === $t));
    }

    /** The one active "any first message" flow of this number, if any. */
    public function matchAny(int $companyId, ?int $numberId): ?BaileysFlow
    {
        return BaileysFlow::where('company_id', $companyId)->where('status', 'active')->where('trigger_type', 'any')->where('number_id', $numberId)->orderBy('id')->first();
    }

    public function start(Company $c, BaileysFlow $flow, string $chatId): void
    {
        BaileysFlowSession::where('company_id', $c->id)->where('number_id', $flow->number_id)->where('chat_id', $chatId)->where('state', 'waiting')->update(['state' => 'done']);   // only this number's conversation
        $root = BaileysNode::where('flow_id', $flow->id)->whereNull('parent_id')->orderBy('sort_order')->orderBy('id')->first();
        if (!$root) { return; }
        $s = BaileysFlowSession::create(['company_id' => $c->id, 'number_id' => $flow->number_id, 'flow_id' => $flow->id, 'chat_id' => $chatId, 'node_id' => $root->id, 'vars' => [], 'state' => 'waiting']);
        $this->run($c, $s, $root);
    }

    public function continue(Company $c, BaileysFlowSession $s, ?string $replyId, string $text, string $messageId): void
    {
        if ($s->state !== 'waiting') { return; }
        if ($messageId !== '' && $messageId === $s->last_message_id) { return; }   // the gateway may deliver a message twice
        $s->update(['last_message_id' => $messageId !== '' ? $messageId : null]);

        $node = BaileysNode::find($s->node_id);
        if (!$node) { $s->update(['state' => 'done']); return; }

        if (in_array($node->type, ['button', 'list'], true)) {
            $chosen = $replyId !== null ? $node->children->firstWhere('reply_id', $replyId) : null;
            $chosen ? $this->run($c, $s, $chosen) : $this->send($c, $s, $node);   // not an option: show the options again
        } elseif ($node->type === 'capture') {
            $s->update(['vars' => ($s->vars ?? []) + [(string) $node->capture_key => $text]]);
            $this->advance($c, $s, $node);
        }
        // a delay node ignores chatter until its job fires
    }

    public function resumeAfterDelay(BaileysFlowSession $s, int $nodeId): void
    {
        if ($s->state !== 'waiting' || $s->node_id !== $nodeId) { return; }
        $node = BaileysNode::find($nodeId);
        $company = Company::find($s->company_id);
        if ($node && $company) { $this->advance($company, $s, $node); }
    }

    private function advance(Company $c, BaileysFlowSession $s, BaileysNode $from): void
    {
        $next = $from->children->first();
        $next ? $this->run($c, $s, $next) : $s->update(['state' => 'done']);
    }

    private function run(Company $c, BaileysFlowSession $s, BaileysNode $node): void
    {
        for ($i = 0; $i < self::MAX_STEPS; $i++) {
            $s->update(['node_id' => $node->id]);
            if (!$this->send($c, $s, $node)) { return; }

            switch ($node->type) {
                case 'button':
                case 'list':
                    if ($node->children->isEmpty()) { $s->update(['state' => 'done']); }
                    return;
                case 'capture':
                    return;
                case 'delay':
                    ContinueAfterDelay::dispatch($s->id, $node->id)->delay((int) $node->delay_seconds);
                    return;
                default:   // text, media: carry straight on to the next step
                    $next = $node->children->first();
                    if (!$next) { $s->update(['state' => 'done']); return; }
                    $node = $next;
            }
        }
        $s->update(['state' => 'done']);
    }

    /** Sends the node's message(s). On a gateway failure: logs it, ends the session, returns false. */
    private function send(Company $c, BaileysFlowSession $s, BaileysNode $node): bool
    {
        $to = $s->chat_id;   // the chat's own address: a privacy-id (@lid) chat has no phone number to rebuild it from
        $session = $this->sessions->idFor($c, $s->number_id);
        foreach ($this->builder->build($node, $node->children, $to) as $payload) {
            $r = match (true) {
                ($payload['kind'] ?? null) === 'media'     => $this->gw->sendMedia($session, $to, (string) $payload['type'], (string) $payload['url'], $payload['caption']),
                ($payload['type'] ?? null) === 'interactive' => $this->gw->sendInteractive($session, $to, $payload),
                default                                    => $this->gw->sendText($session, $to, (string) $payload['text']['body']),
            };
            $this->chat->outbound($c->id, $s->number_id, $s->chat_id, $payload, (bool) $r['ok'], $r['error'] ?? null, $r['messageId'] ?? null);
            if (!$r['ok']) {
                $this->log->log($c->id, 'send.failed', 'Could not send a flow message: ' . ($r['error'] ?? 'unknown error'), $s, ['node_id' => $node->id], null, $s->number_id);
                $s->update(['state' => 'done']);
                return false;
            }
        }
        return true;
    }
}
