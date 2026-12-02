<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The parts of a company's data that can be backed up, cleared and restored on their own (Settings → Data cleanup).
 *
 * Each section lists its tables CHILD FIRST — the order rows are deleted in; imports run the opposite way, parents first. A table is either
 * a plain name (it carries company_id) or ['table' => …, 'via' => ['fk' => column, 'parent' => table]] for a child that has no company_id
 * of its own and belongs to the company through its parent. Sections themselves are listed so that anything other sections point at
 * (contacts) comes last.
 */
class DataSections
{
    public const REGISTRY = [
        'tasks'      => ['label' => 'Tasks & follow-ups', 'icon' => '📋', 'desc' => 'To-dos, scheduled calls and every lead follow-up task', 'tables' => ['crm_tasks']],
        'calendar'   => ['label' => 'Calendar events', 'icon' => '📅', 'desc' => 'Bookings and meetings on the calendar', 'tables' => ['calendar_events']],
        'deals'      => ['label' => 'Deals pipeline', 'icon' => '💼', 'desc' => 'Deals and their stages', 'tables' => ['crm_deals']],
        'assignment' => ['label' => 'Lead assignment rules', 'icon' => '🧭', 'desc' => 'Assignment rules, category / campaign routing rules and assignment notifications — the rules go back to their defaults', 'tables' => ['lead_assignment_notifications', 'lead_routing_rules', 'lead_assignment_rules']],
        'meta'       => ['label' => 'Meta Ads data', 'icon' => '📣', 'desc' => 'Synced campaigns, ad sets, ads, insights and the leads that came from Facebook / Instagram ads. Ad accounts, forms and creatives stay connected.', 'tables' => ['meta_insights', 'meta_leads', 'meta_ads', 'meta_ad_sets', 'meta_campaigns']],
        'widget'     => ['label' => 'Website chat', 'icon' => '🌐', 'desc' => 'Website widget conversations and their messages. The widgets themselves stay.', 'tables' => [['table' => 'widget_messages', 'via' => ['fk' => 'widget_conversation_id', 'parent' => 'widget_conversations']], 'widget_conversations']],
        'instagram'  => ['label' => 'Instagram & Messenger chats', 'icon' => '📸', 'desc' => 'DM conversations, messages, comment events and flow runs. Connected accounts, flows and automations stay.', 'tables' => [['table' => 'instagram_messages', 'via' => ['fk' => 'instagram_conversation_id', 'parent' => 'instagram_conversations']], 'instagram_flow_runs', 'instagram_comment_events', 'instagram_conversion_events', 'instagram_conversations']],
        'leads'      => ['label' => 'Leads', 'icon' => '🎯', 'desc' => 'Every lead with its history, calls, installments, held leads and import history', 'tables' => [
            'lead_installment_payments', 'lead_installments', 'lead_installment_plans', 'lead_events', 'lead_activities', 'lead_stars',
            'lead_category_links', 'lead_assignments', 'held_leads', 'lead_imports', 'leads']],
        'chats'      => ['label' => 'WhatsApp Cloud chats', 'icon' => '💬', 'desc' => 'WA Cloud inbox conversations and their messages', 'tables' => ['wa_messages', 'wa_conversations']],
        'wachat'     => ['label' => 'WA Chat (open-wa) logs', 'icon' => '🟢', 'desc' => 'WA Chat send log, message-sender jobs and the AI topic / analysis of conversations. Sessions stay connected; billing records are kept.', 'tables' => ['openwa_message_logs', 'openwa_message_sender_jobs', 'conversation_topics', 'conversation_analyses']],
        'logs'       => ['label' => 'Message logs', 'icon' => '🧾', 'desc' => 'The sent / received message log', 'tables' => ['message_logs']],
        'campaigns'  => ['label' => 'Campaigns', 'icon' => '📢', 'desc' => 'Broadcast campaigns and their recipients', 'tables' => [['table' => 'campaign_contacts', 'via' => ['fk' => 'campaign_id', 'parent' => 'campaigns']], 'campaigns']],
        'segments'   => ['label' => 'Segments', 'icon' => '🧩', 'desc' => 'Saved smart lists of contacts', 'tables' => ['crm_segments']],
        'notes'      => ['label' => 'Sticky notes', 'icon' => '📝', 'desc' => 'Personal sticky notes', 'tables' => ['sticky_notes']],
        'contacts'   => ['label' => 'Contacts', 'icon' => '👥', 'desc' => 'The contact book. Clear leads, chats and campaigns first — they point at contacts.', 'tables' => ['contacts']],
    ];

    /** Sections in the order they are cleared (anything others depend on last). */
    public static function keys(): array { return array_keys(self::REGISTRY); }

    public static function name(array|string $t): string { return is_array($t) ? $t['table'] : $t; }

    /** Tables of a section that exist in this database. */
    public static function tables(string $section): array
    {
        return array_values(array_filter(self::REGISTRY[$section]['tables'] ?? [], fn ($t) => Schema::hasTable(self::name($t))));
    }

    /** A query for this company's rows of one table. */
    public static function query(array|string $t, int $companyId): Builder
    {
        $q = DB::table(self::name($t));
        if (is_array($t)) {
            return $q->whereIn($t['via']['fk'], DB::table($t['via']['parent'])->where('company_id', $companyId)->select('id'));
        }

        return $q->where('company_id', $companyId);
    }

    /** table => rows for each table of the given sections. */
    public static function counts(array $sections, int $companyId): array
    {
        $out = [];
        foreach ($sections as $s) {
            foreach (self::tables($s) as $t) { $out[self::name($t)] = self::query($t, $companyId)->count(); }
        }

        return $out;
    }

    /** Which section a table belongs to. */
    public static function sectionOf(string $table): ?string
    {
        foreach (self::REGISTRY as $key => $def) {
            foreach ($def['tables'] as $t) { if (self::name($t) === $table) { return $key; } }
        }

        return null;
    }

    /** Tables in the order an import writes them: parents before children. @return list<array|string> */
    public static function importOrder(array $sections): array
    {
        $order = [];
        foreach (array_reverse(self::keys()) as $s) {
            if (! in_array($s, $sections, true)) { continue; }
            foreach (array_reverse(self::tables($s)) as $t) { $order[] = $t; }
        }

        return $order;
    }
}
