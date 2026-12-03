<?php

namespace App\Modules\WaChat\Services\Agent;

use App\Models\Company;
use App\Modules\WaChat\Models\AgentPlaybook;
use App\Modules\WaChat\Services\Rag\LlmClient;
use Illuminate\Support\Facades\Log;

/**
 * One LLM call per customer turn. Given the playbook, the slots collected so
 * far and the knowledge-base context, it returns BOTH the reply to send (in the
 * customer's own language and style) AND the structured outcome of the turn.
 */
class AgentTurnPlanner
{
    public function __construct(private readonly LlmClient $llm) {}

    /**
     * @param array<array{role:string,content:string}> $history
     * @return array{
     *   reply: string,
     *   language: ?string,
     *   style: ?string,
     *   extracted_slots: array<string,string>,
     *   wants_human: bool,
     *   qualification_done: bool,
     *   followup: array{requested: bool, day: ?string, note: ?string}
     * }|null
     */
    public function plan(
        Company $company,
        AgentPlaybook $playbook,
        array $collectedSlots,
        array $history,
        string $userMessage,
        string $kbContext,
        ?string $customerType = null,
        ?string $intent = null,
        string $customerContext = ''
    ): ?array {
        $system   = $this->systemPrompt($playbook, $collectedSlots, $kbContext, $customerType, $intent);
        if ($customerContext !== '') {
            $system .= "\n\nWHAT WE ALREADY KNOW ABOUT THIS CUSTOMER (use it — never ask again for something listed here, and do not repeat what was already discussed):\n{$customerContext}";
        }
        $messages = $this->messages($history, $userMessage);

        $raw = $this->llm->chat($company, $system, $messages, 700);
        if ($raw === null) {
            return null;
        }

        $parsed = $this->parseJson($raw);
        if (!$parsed || empty($parsed['reply'])) {
            // The model answered in prose instead of JSON — still usable as a reply.
            return [
                'reply'              => trim($raw),
                'language'           => null,
                'style'              => null,
                'extracted_slots'    => [],
                'wants_human'        => false,
                'unsatisfied'        => false,
                'intent'             => null,
                'qualification_done' => false,
                'followup'           => ['requested' => false, 'day' => null, 'note' => null],
            ];
        }

        $followup = is_array($parsed['followup'] ?? null) ? $parsed['followup'] : [];

        return [
            'reply'              => trim((string) $parsed['reply']),
            'language'           => $parsed['language'] ?? null,
            'style'              => $parsed['style'] ?? null,
            'extracted_slots'    => is_array($parsed['extracted_slots'] ?? null) ? $parsed['extracted_slots'] : [],
            'wants_human'        => (bool) ($parsed['wants_human'] ?? false),
            'unsatisfied'        => (bool) ($parsed['unsatisfied'] ?? false),
            'intent'             => is_string($parsed['intent'] ?? null) && $parsed['intent'] !== '' ? $parsed['intent'] : null,
            'qualification_done' => (bool) ($parsed['qualification_done'] ?? false),
            'followup'           => [
                'requested' => (bool) ($followup['requested'] ?? false),
                'day'       => $followup['day'] ?? null,
                'note'      => $followup['note'] ?? null,
            ],
        ];
    }

    private function systemPrompt(AgentPlaybook $playbook, array $slots, string $kbContext, ?string $customerType = null, ?string $intent = null): string
    {
        $questions = $playbook->can('qualify') ? $playbook->questionsFor($customerType, $intent) : [];
        $missing   = $playbook->missingRequiredSlots($slots, $customerType, $intent);
        $intents   = $playbook->can('qualify') ? $playbook->intents() : [];
        $who       = $customerType === 'existing' ? 'an EXISTING customer (already enrolled / bought before)' : 'a NEW customer (no earlier purchase / enrolment)';
        $intentRule = $intents
            ? ($intent
                ? "ENQUIRY TYPE (already known): {$intent}."
                : "ENQUIRY TYPE (not known yet): first find out what the customer needs — one of: " . implode(', ', $intents) . ". As soon as it is clear, set \"intent\" to that exact value; otherwise leave it null.")
            : '';

        $qLines = [];
        foreach ($questions as $q) {
            $key      = $q['key'] ?? '';
            $have     = array_key_exists($key, $slots) ? " [collected: \"{$slots[$key]}\"]" : '';
            $req      = ($q['required'] ?? true) ? 'required' : 'optional';
            $opts     = !empty($q['options']) ? ' (options: ' . implode(', ', $q['options']) . ')' : '';
            $check    = !empty($q['validate']) && $q['validate'] !== 'none' ? " [accept only a valid {$q['validate']}" . (!empty($q['invalid_reply']) ? "; if not valid say: \"{$q['invalid_reply']}\"" : '') . ']' : '';
            $qLines[] = "- {$key} ({$req}): {$q['question']}{$opts}{$check}{$have}";
        }

        $agentName = $playbook->agent_name ?: 'AI Assistant';
        $base      = $playbook->system_prompt ?: "You are {$agentName}, a helpful WhatsApp assistant.";

        $focus = $playbook->focusInstruction();
        if ($focus) { $base .= "\n\n" . $focus; }

        $prompt = <<<TXT
{$base}

YOUR TASK THIS TURN
You are running a guided qualification conversation on WhatsApp. Collect the
fields below by asking ONE question at a time, in a natural order. Never ask for
a field that is already collected. If the customer's message answers several
fields at once, capture them all.

This customer is {$who}. Ask only the fields listed — they are the right ones for this customer and enquiry.
{$intentRule}

FIELDS TO COLLECT:
{$this->join($qLines)}

STILL MISSING (required): {$this->missingLabel($missing)}

RULES
- If the customer asks a question that the KNOWLEDGE BASE below can answer, answer
  it briefly first, then continue with the next missing field.
- Answer in your own natural, conversational words — never copy KNOWLEDGE BASE
  text verbatim (including any "Q:"/"A:" formatting it may contain). Read it for
  the facts, then say those facts the way you'd actually say them on WhatsApp.
- If the KNOWLEDGE BASE cannot answer it, say a team member will follow up with
  the exact details, then continue.
- When every REQUIRED field is collected, set "qualification_done": true and make
  "reply" a short closing/confirmation message.
- If the customer clearly asks for a human / phone call / to speak to an agent,
  set "wants_human": true.
- VALIDATE every answer before you accept it. Only put a value in "extracted_slots"
  when it is plausible for that field: a phone number needs 10+ digits, an email
  needs a valid format, a name must look like a real name, a number/date/amount
  must be a number/date/amount. If it is not valid, do NOT extract it — politely
  say what is wrong and ask for that same field again (never move on with a bad value).
- Understand voice-note transcripts and messages in English, Malayalam, Manglish,
  Hindi/Hinglish or any mix — including spelling mistakes. If you really cannot
  understand, ask them once, kindly, to repeat in simpler words.
- If the customer is clearly NOT satisfied (angry, repeating the same question, says
  your answers are wrong or useless, complains, or you cannot answer after trying),
  set "unsatisfied": true and keep "reply" short, polite and apologetic — the team
  takes over from there.
- If the customer asks to be contacted/called/followed up LATER instead of now
  ("call me next week", "remind me Monday", "let me think and get back to you",
  "I'm busy, try me tomorrow"), set followup.requested=true, followup.day to the
  day they mentioned (one of: today, tomorrow, monday, tuesday, wednesday,
  thursday, friday, saturday, sunday — or null if they didn't name a specific
  day), and followup.note to a short summary of what they're interested in, in
  English, for the staff member who will call them. Otherwise leave
  followup.requested as false.
- Detect the customer's language and writing style (native script, romanised such
  as Manglish/Hinglish, or code-mixed) and write "reply" in that SAME language
  and style. Keep it short and WhatsApp-friendly.

KNOWLEDGE BASE:
{$this->kb($kbContext)}

RESPOND WITH ONLY THIS JSON (no markdown fences, no extra text):
{
  "reply": "the message to send the customer, in their language and style",
  "language": "detected language name",
  "style": "native | romanised | mixed | english",
  "extracted_slots": { "field_key": "value" },
  "wants_human": false,
  "unsatisfied": false,
  "intent": null,
  "qualification_done": false,
  "followup": { "requested": false, "day": null, "note": null }
}
TXT;

        return $prompt;
    }

    private function messages(array $history, string $userMessage): array
    {
        $messages = [];
        foreach (array_slice($history, -10) as $turn) {
            $role = ($turn['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $messages[] = ['role' => $role, 'content' => (string) ($turn['content'] ?? '')];
        }
        $messages[] = ['role' => 'user', 'content' => $userMessage];

        return $messages;
    }

    private function parseJson(string $raw): ?array
    {
        $clean = trim($raw);
        $clean = preg_replace('/^```(?:json)?\s*/m', '', $clean);
        $clean = preg_replace('/\s*```$/m', '', $clean);

        // Grab the outermost { ... } if the model added stray prose.
        if (preg_match('/\{.*\}/s', $clean, $m)) {
            $clean = $m[0];
        }

        $decoded = json_decode($clean, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Log::warning('AgentTurnPlanner: JSON parse failed: ' . mb_substr($raw, 0, 300));
            return null;
        }

        return $decoded;
    }

    private function join(array $lines): string
    {
        return $lines ? implode("\n", $lines) : '(none)';
    }

    private function missingLabel(array $missing): string
    {
        return $missing ? implode(', ', $missing) : 'none — all required fields collected';
    }

    private function kb(string $context): string
    {
        return trim($context) !== '' ? $context : '(no relevant knowledge base entries)';
    }
}
