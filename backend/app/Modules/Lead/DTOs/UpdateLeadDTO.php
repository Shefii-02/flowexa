<?php

namespace App\Modules\Lead\DTOs;

// ─── Update Lead ──────────────────────────────────────────────────────────────
readonly class UpdateLeadDTO
{
    public function __construct(
        public ?string $stage        = null,
        public ?string $priority     = null,
        public ?string $category     = null,
        public ?string $notes        = null,
        public ?string $followedUpAt = null,
        public ?int    $listingId    = null,
        public ?float  $saleValue    = null,
        public ?string $reason       = null,   // the note given when closing / reopening
        public ?string $language     = null,
        public ?string $lostCategory = null,   // why it was lost, when the stage goes to lost
        public ?string $admissionDate = null,  // day the lead was won / enrolled (Y-m-d); today when not given
    ) {}

    public static function fromRequest(array $data): self
    {
        return new self(
            stage:       $data['stage']         ?? null,
            priority:    $data['priority']      ?? null,
            category:    $data['category']      ?? null,
            notes:       $data['notes']         ?? null,
            followedUpAt:$data['followed_up_at']?? null,
            listingId:   isset($data['listing_id']) ? (int) $data['listing_id'] : null,
            saleValue:   isset($data['sale_value']) ? (float) $data['sale_value'] : null,
            lostCategory: $data['lost_reason_category'] ?? null,
            admissionDate: $data['admission_date'] ?? null,
            language:    isset($data['language']) && trim((string) $data['language']) !== '' ? trim((string) $data['language']) : null,
            reason:      isset($data['reason']) && trim((string) $data['reason']) !== '' ? trim((string) $data['reason']) : null,
        );
    }
}
