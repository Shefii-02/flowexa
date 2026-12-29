<?php

// ─── EXCEPTIONS ───────────────────────────────────────────────────────────────
namespace App\Modules\Lead\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

class LeadException extends Exception
{
    public function __construct(string $message, private readonly int $statusCode = 400, private readonly ?string $errorCode = null)
    { parent::__construct($message); }

    public static function notFound(): self           { return new self('Lead not found.', 404, 'lead_not_found'); }
    public static function forbidden(): self          { return new self('You can only access your own leads.', 403, 'forbidden'); }
    public static function reasonRequired(string $what): self { return new self("A note is required to {$what}. Say why, then try again.", 422, 'reason_required'); }
    public static function duplicateLead(): self      { return new self('An active lead already exists for this contact.', 422, 'duplicate_lead'); }
    public static function confirmedLocked(): self    { return new self('This admission is confirmed — only an admin can change its conversion details (product, deal value, lead cost).', 403, 'admission_confirmed'); }
    public static function itemRequired(): self       { return new self('Choose the product / service before enrolling this lead — pick it in the conversion details.', 422, 'item_required'); }
    public static function alreadyEnrolled(string $detail): self { return new self($detail, 422, 'already_enrolled'); }
    public static function counsellorNotFound(): self { return new self('That employee was not found, or is deactivated and cannot be given leads.', 422, 'staff_not_found'); }
    public static function counsellorAtCapacity(string $name, int $max): self {
        return new self("{$name} has reached max lead capacity ({$max}).", 422, 'staff_at_capacity');
    }

    public function getErrorCode(): ?string { return $this->errorCode; }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'error_code' => $this->errorCode], $this->statusCode);
    }
}
