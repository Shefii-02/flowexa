<?php

namespace App\Modules\Review\Services;

use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\Models\LeadRole;
use App\Modules\Review\Models\ReviewForm;
use App\Modules\Review\Models\ReviewRequest;
use DomainException;
use Illuminate\Support\Str;

/** Makes the unique, one-time review link for an enrolled lead and the message the staff member sends with it. */
class ReviewRequestService
{
    public static function activeForm(int $companyId): array
    {
        $f = ReviewForm::where('company_id', $companyId)->where('is_active', true)->orderByDesc('version')->first();
        $d = ReviewFormRules::defaults();
        return ['id' => $f?->id, 'version' => (int) ($f->version ?? 0), 'questions' => $f->questions ?? $d['questions'], 'message_template' => $f->message_template ?? $d['message_template'], 'expiry_days' => (int) ($f->expiry_days ?? $d['expiry_days'])];
    }

    /** @throws DomainException with a message safe to show the staff member */
    public function create(Lead $lead, User $by, bool $renew = false): ReviewRequest
    {
        if ($lead->stage !== 'enrolled') { throw new DomainException('A review can be requested once the lead is enrolled.'); }

        $open = ReviewRequest::where('lead_id', $lead->id)->whereIn('status', ReviewRequest::OPEN)->latest('id')->first();
        if ($open && ($open->isExpired())) { $open->update(['status' => 'expired']); $open = null; }
        if ($open && !$renew) { return $open; }
        if ($open) { $open->update(['status' => 'expired']); }

        $holders = LeadRole::active()->where('lead_id', $lead->id)->orderByDesc('is_primary')->get(['user_id', 'role']);
        $primary = $holders->firstWhere('role', 'closer')?->user_id ?? $lead->assigned_to ?? $lead->original_owner_id;
        if (!$primary) { throw new DomainException('This lead has no closer or owner, so there is no staff member to attach the review to.'); }
        $staffIds = $holders->pluck('user_id')->push($primary)->map(fn ($i) => (int) $i)->unique()->values()->all();

        $form = self::activeForm((int) $lead->company_id);
        $contact = $lead->contact;
        $course = $lead->listing?->name ?? $lead->listing?->title ?? null;

        do { $token = Str::random(40); } while (ReviewRequest::where('token', $token)->exists());

        return ReviewRequest::create([
            'company_id' => $lead->company_id, 'lead_id' => $lead->id, 'token' => $token, 'review_form_id' => $form['id'], 'questions' => $form['questions'],
            'customer_name' => $contact?->name, 'customer_phone' => $contact?->phone, 'course' => $course,
            'primary_staff_id' => (int) $primary, 'staff_ids' => $staffIds, 'status' => 'sent',
            'expires_at' => now()->addDays($form['expiry_days']), 'created_by' => $by->id,
        ]);
    }

    public function url(ReviewRequest $r): string { return rtrim((string) config('app.frontend_url'), '/') . '/review/' . $r->token; }

    public function message(ReviewRequest $r, ?string $template = null): string
    {
        $template ??= self::activeForm((int) $r->company_id)['message_template'];
        $staff = \Illuminate\Support\Facades\DB::table('users')->where('id', $r->primary_staff_id)->value('name') ?? 'our team';
        $text = strtr($template, ['{customer}' => $r->customer_name ?: 'there', '{staff}' => $staff, '{course}' => $r->course ?: 'our programme']);
        return $text . ' ' . $this->url($r);
    }
}
