<?php

namespace App\Modules\WaChat\Services\Agent;

use App\Models\Company;
use App\Models\Contact;
use App\Models\MessageLog;
use App\Modules\WaChat\Models\AiAgentSession;

/**
 * Shared rules of the WA Chat conversation flow (manual welcome, AI greeting, hand-off wording):
 *  - when is a message the START of a conversation (nothing said for N hours, or the last conversation was closed)
 *  - greeting text with the customer's name, or a neutral default when the name is not known
 * Every value comes from the company's settings (WA Chat → Automations → Conversation flow) with a safe default.
 */
final class ConversationFlow
{
    public const DEFAULT_WINDOW_HOURS = 72;

    public const DEFAULT_WELCOME_NEW  = 'Hi {name}! 👋 Welcome. How can we help you today?';
    public const DEFAULT_WELCOME_BACK = 'Welcome back {name}! 😊 How can we help you today?';

    public const DEFAULT_IN_HOURS_MESSAGE = "I'm connecting you with our team now — someone will reply to you shortly.";
    public const DEFAULT_AFTER_HOURS_MESSAGE = "Thanks for your patience! Our team is currently not available — we have noted your request and will get back to you soon (our office hours: {office_hours}).";

    public static function setting(Company $company, string $key, mixed $default = null): mixed
    {
        $v = ($company->settings ?? [])[$key] ?? null;

        return $v === null || $v === '' ? $default : $v;
    }

    /** Hours of silence after which the next message counts as a new conversation. */
    public static function windowHours(Company $company): int
    {
        return max(1, min(720, (int) self::setting($company, 'welcome_after_hours', self::DEFAULT_WINDOW_HOURS)));
    }

    /**
     * Is the message that just arrived the start of a new conversation?
     * Yes when there is no earlier message, the earlier one is older than the window, or the latest AI conversation was closed / handed over.
     * The inbound message itself is already logged by the webhook when this runs — it is skipped, so only what came BEFORE it counts.
     *
     * @param string $channel 'wa_chat' | 'wa_cloud'
     */
    public static function isFresh(Company $company, string $phone, string $channel = 'wa_chat'): bool
    {
        $last = MessageLog::where('company_id', $company->id)->where('channel', $channel)->where('phone', $phone)
            ->orderByDesc('id')->limit(2)->get(['direction', 'created_at']);
        $previous = $last->first();
        if ($previous && $previous->direction === 'inbound' && $previous->created_at->gt(now()->subSeconds(90))) {
            $previous = $last->get(1);   // that one is the message being handled right now
        }
        if (!$previous || $previous->created_at->lt(now()->subHours(self::windowHours($company)))) {
            return true;
        }

        $latest = AiAgentSession::where('company_id', $company->id)->where('contact_phone', $phone)->latest('id')->first();

        return $latest !== null && $latest->status === 'closed';
    }

    /** The name to greet with, or null when the contact only has its number (or a number-like name). */
    public static function knownName(?Contact $contact): ?string
    {
        $name = trim((string) $contact?->name);
        if ($name === '' || $name === $contact?->phone || preg_match('/^[\d+\s\-()@.]+$/', $name)) {
            return null;
        }

        return $name;
    }

    /** {name} → the customer's name, or "there" (company-settable) when it is not known. Also {phone}. */
    public static function personalize(string $text, Company $company, ?Contact $contact, ?string $phone = null): string
    {
        $name = self::knownName($contact) ?? (string) self::setting($company, 'greeting_default_name', 'there');

        return str_ireplace(['{{name}}', '{name}', '{{phone}}', '{phone}'], [$name, $name, $phone ?? $contact?->phone ?? '', $phone ?? $contact?->phone ?? ''], $text);
    }

    /** A line like "Mon–Sat 09:00–18:00" for {office_hours} — empty when no hours are configured. */
    public static function officeHoursText(Company $company): string
    {
        try {
            $rows = \App\Models\CompanyWorkingHour::where('company_id', $company->id)->where('is_open', true)->orderBy('weekday')->get();
            if ($rows->isEmpty()) { return 'our working hours'; }
            $first = $rows->first();
            $start = substr((string) $first->start_time, 0, 5);
            $end   = substr((string) $first->end_time, 0, 5);

            return $start && $end ? "{$start}–{$end}" : 'our working hours';
        } catch (\Throwable) {
            return 'our working hours';
        }
    }
}
