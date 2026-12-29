<?php

namespace App\Modules\Lead\DTOs;


// ─── Lead Filter ──────────────────────────────────────────────────────────────
readonly class LeadFilterDTO
{
    public function __construct(
        public ?string $stage      = null,
        public ?string $priority   = null,
        public ?string $category   = null,
        public ?int    $assignedTo = null,
        public ?string $source     = null,
        public ?string $search     = null,
        // Created-date range (Lead.created_at) and closed-date range (Lead.enrolled_at ?? lost_at
        // — whichever terminal stage the lead reached), both inclusive, "Y-m-d".
        public ?string $createdFrom = null,
        public ?string $createdTo   = null,
        public ?string $closedFrom  = null,
        public ?string $closedTo    = null,
        // Only leads that were handed over from someone else (an 'assigned' event with a previous owner)
        public bool    $transferred = false,
        // Only the leads the signed-in user has starred
        public bool    $starred     = false,
        // Only leads with no owner yet
        public bool    $unassigned  = false,
        public bool    $assigned    = false,
        public array   $ids         = [],
        public bool    $open        = false,
        public ?string $contactFrom = null,
        public ?string $contactTo   = null,
        public ?string $dueFrom     = null,
        public ?string $dueTo       = null,
        public ?bool   $contacted   = null,
        // follow-up bucket: today_all|today_pending|today_done|missed_all|missed_pending|missed_done
        public ?string $followup    = null,
        public int     $perPage    = 20,
        public int     $page       = 1,
        // Only leads with no owner at all, closed ones included (the "Lost, no owner" part of the All leads tile)
        public bool    $noOwner    = false,
        // several stages at once, comma-separated ("contacted,follow_up") — the New today card's Follow-ups part
        public ?string $stages     = null,
    ) {}

    public static function fromRequest(array $data): self
    {
        return new self(
            stage:       $data['stage']       ?? null,
            priority:    $data['priority']    ?? null,
            category:    $data['category']    ?? null,
            assignedTo:  isset($data['assigned_to']) ? (int) $data['assigned_to'] : null,
            source:      $data['source']      ?? null,
            search:      $data['search']      ?? null,
            createdFrom: $data['created_from'] ?? null,
            createdTo:   $data['created_to']   ?? null,
            closedFrom:  $data['closed_from']  ?? null,
            closedTo:    $data['closed_to']    ?? null,
            transferred: (bool) ($data['transferred'] ?? false),
            starred:     (bool) ($data['starred'] ?? false),
            unassigned:  (bool) ($data['unassigned'] ?? false),
            assigned:    (bool) ($data['assigned'] ?? false),
            ids:         array_values(array_map('intval', (array) ($data['ids'] ?? []))),
            open:        (bool) ($data['open'] ?? false),
            contactFrom: $data['contact_from'] ?? null,
            contactTo:   $data['contact_to'] ?? null,
            dueFrom:     $data['due_from'] ?? null,
            dueTo:       $data['due_to'] ?? null,
            contacted:   array_key_exists('contacted', $data) && $data['contacted'] !== null ? (bool) $data['contacted'] : null,
            followup:    $data['followup'] ?? null,
            perPage:     (int) ($data['per_page'] ?? 20),
            page:        (int) ($data['page']     ?? 1),
            noOwner:     (bool) ($data['no_owner'] ?? false),
            stages:      isset($data['stages']) ? (string) $data['stages'] : null,
        );
    }
}
