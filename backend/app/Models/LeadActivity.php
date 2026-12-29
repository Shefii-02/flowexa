<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One call / message / meeting a staff member logged on a lead. */
class LeadActivity extends Model
{
    public const KINDS = ['call', 'whatsapp', 'email', 'message', 'meeting', 'visit', 'note', 'other'];   // 'message' = older entries; whatsapp / email are the specific kinds; 'note' is not a contact
    public const DIRECTIONS = ['outgoing', 'incoming', 'missed'];
    /** Outcomes where the person was actually reached — the first of these moves a "New" lead to "Contacted". */
    public const REACHED = ['connected', 'interested', 'callback', 'not_interested'];
    public const OUTCOMES = ['connected', 'not_reachable', 'callback', 'interested', 'not_interested', 'wrong_number'];

    protected $fillable = [
        'company_id', 'lead_id', 'user_id', 'kind', 'direction', 'outcome', 'is_first_contact',
        'duration_seconds', 'notes', 'next_follow_up_at', 'happened_at',
    ];

    protected $casts = [
        'is_first_contact'  => 'boolean',
        'duration_seconds'  => 'integer',
        'next_follow_up_at' => 'datetime',
        'happened_at'       => 'datetime',
    ];

    /** Set while a caller writes its own, richer line (e.g. a switch approval) so the plain "reassigned" one is not added twice. */
    public static bool $quietMoves = false;

    /** A plain automatic note on the lead's activity table (never counted as a contact). Skipped for a brand-new untouched lead, which must keep counting as untouched. */
    public static function logNote(int $companyId, int $leadId, ?int $userId, string $text): void
    {
        if (! $userId) { return; }
        try {
            if (! static::where('lead_id', $leadId)->exists() && \Illuminate\Support\Facades\DB::table('leads')->where('id', $leadId)->value('stage') === 'new') { return; }
            static::create(['company_id' => $companyId, 'lead_id' => $leadId, 'user_id' => $userId, 'kind' => 'note', 'direction' => 'incoming', 'is_first_contact' => false,
                'notes' => $text . ' (logged automatically)', 'happened_at' => now()]);
        } catch (\Throwable $e) { report($e); }
    }

    /** The lead's activity log gets a line when it changes hands: "Transferred: A → B — why (by C)" — a note, never counted as a contact. */
    public static function logMove(int $companyId, int $leadId, string $headline, ?int $from, ?int $to, ?string $reason = null, ?int $by = null, ?string $extra = null): void
    {
        if (self::$quietMoves) { return; }
        // the company's audit history keeps every move too (who, from whom, to whom, why) — even when the lead's own activity table skips it
        $who = \Illuminate\Support\Facades\DB::table('users')->whereIn('id', array_values(array_filter([$from, $to, $by])))->pluck('name', 'id');
        \App\Support\AuditLog::record('leads', stripos($headline, 'switch') !== false ? 'switch' : 'transfer',
            "{$headline}: " . ($who[$from] ?? '—') . ' → ' . ($who[$to] ?? '—') . ($reason ? ' — ' . str_replace('_', ' ', $reason) : ''),
            ['lead_id' => $leadId, 'from' => $from, 'to' => $to, 'by' => $by, 'reason' => $reason, 'extra' => $extra], $companyId, $by);
        // a brand-new lead nobody has touched yet counts as "untouched" until it has an activity row — a move must not change that (the lead's event log still has it)
        try { if (! static::where('lead_id', $leadId)->exists() && \Illuminate\Support\Facades\DB::table('leads')->where('id', $leadId)->value('stage') === 'new') { return; } } catch (\Throwable $e) { return; }
        $ids = array_values(array_filter([$from, $to, $by]));
        $names = $ids ? \Illuminate\Support\Facades\DB::table('users')->whereIn('id', $ids)->pluck('name', 'id') : collect();
        $text = $headline . ': ' . ($from ? ($names[$from] ?? "#$from") : '—') . ' → ' . ($to ? ($names[$to] ?? "#$to") : '—')
            . ($reason ? ' — ' . str_replace('_', ' ', $reason) : '') . ($extra ? " ({$extra})" : '') . ($by && $by !== $from ? ' · by ' . ($names[$by] ?? "#$by") : '') . ' · staff #' . ($from ?: '—') . ' → #' . ($to ?: '—') . ', ' . now()->format('j M Y, g:i A') . '.';
        $uid = $by ?: ($from ?: $to);
        if (! $uid) { return; }
        try {   // the move itself matters more than its log line: never let a logging problem undo a transfer
            static::create(['company_id' => $companyId, 'lead_id' => $leadId, 'user_id' => $uid, 'kind' => 'note', 'direction' => 'outgoing', 'is_first_contact' => false,
                'notes' => $text . ' (logged automatically)', 'happened_at' => now()]);
        } catch (\Throwable $e) { report($e); }
    }

    public function lead(): BelongsTo { return $this->belongsTo(Lead::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
