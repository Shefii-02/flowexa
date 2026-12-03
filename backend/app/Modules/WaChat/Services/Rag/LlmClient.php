<?php

namespace App\Modules\WaChat\Services\Rag;

use App\Models\Company;
use App\Services\CompanyApiKeyResolver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Provider-neutral chat completion. Resolves the company's active provider
 * (company key → platform key → env) and routes to Anthropic / OpenAI / Gemini.
 */
class LlmClient
{
    /** Why the last call returned null (no key, provider error, exception) — shown in WA Chat → Automations → Activity. */
    public static ?string $lastError = null;

    /**
     * @param array<array{role:string,content:string}> $messages
     * @return string|null  the assistant text, or null on any failure
     */
    public function chat(Company $company, string $system, array $messages, int $maxTokens = 400): ?string
    {
        self::$lastError = null;
        $resolved = CompanyApiKeyResolver::resolve($company);
        if (!$resolved) {
            self::$lastError = 'No AI provider key is set for this company (AI Agent → Settings & AI Config).';
            return null;
        }

        try {
            $text = match ($resolved['provider']) {
                'openai'    => $this->openai($resolved['key'], $resolved['model'], $system, $messages, $maxTokens),
                'google_ai' => $this->google($resolved['key'], $resolved['model'], $system, $messages, $maxTokens),
                default     => $this->anthropic($resolved['key'], $resolved['model'], $system, $messages, $maxTokens),
            };

            if ($text !== null && $resolved['key_model']) {
                CompanyApiKeyResolver::recordUsage($resolved['key_model'], 0.0);
            }

            return $text;
        } catch (\Throwable $e) {
            Log::error("LlmClient ({$resolved['provider']}) exception: " . $e->getMessage());
            self::$lastError = "{$resolved['provider']}: " . $e->getMessage();
            return null;
        }
    }

    /** True when the company has any usable key for its active provider. */
    public function isConfigured(Company $company): bool
    {
        return CompanyApiKeyResolver::resolve($company) !== null;
    }

    private function anthropic(string $key, string $model, string $system, array $messages, int $maxTokens): ?string
    {
        $res = Http::withHeaders([
            'x-api-key'         => $key,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ])->timeout(30)->post('https://api.anthropic.com/v1/messages', [
            'model'      => $model,
            'max_tokens' => $maxTokens,
            'system'     => $system,
            'messages'   => $messages,
        ]);

        if ($res->successful()) {
            return $res->json('content.0.text');
        }

        Log::warning('LlmClient Anthropic error: ' . $res->body());
        self::$lastError = 'Anthropic error ' . $res->status() . ': ' . mb_substr($res->body(), 0, 300);
        return null;
    }

    private function openai(string $key, string $model, string $system, array $messages, int $maxTokens): ?string
    {
        $res = Http::withToken($key)->timeout(30)->post('https://api.openai.com/v1/chat/completions', [
            'model'      => $model,
            'max_tokens' => $maxTokens,
            'messages'   => array_merge([['role' => 'system', 'content' => $system]], $messages),
        ]);

        if ($res->successful()) {
            return $res->json('choices.0.message.content');
        }

        Log::warning('LlmClient OpenAI error: ' . $res->body());
        self::$lastError = 'OpenAI error ' . $res->status() . ': ' . mb_substr($res->body(), 0, 300);
        return null;
    }

    private function google(string $key, string $model, string $system, array $messages, int $maxTokens): ?string
    {
        // Interactions API (POST /v1beta/interactions, x-goog-api-key header, {model, input})
        // — the old /v1beta/models/{model}:generateContent + ?key= shape is what returned
        // "model not found for generateContent" for current Gemini models (confirmed live).
        // A structured multi-turn `input` array isn't confirmed for this endpoint, so the
        // conversation is folded into one plain-text transcript instead — guaranteed to
        // actually reach the model rather than risking an unconfirmed field being ignored.
        $transcript = collect($messages)
            ->map(fn ($m) => ($m['role'] === 'assistant' ? 'Assistant' : 'User') . ': ' . $m['content'])
            ->implode("\n");

        $input = "{$system}\n\nConversation so far:\n{$transcript}\n\nAssistant:";

        return \App\Services\GoogleAiModelService::generate($key, $model, $input);
    }
}
