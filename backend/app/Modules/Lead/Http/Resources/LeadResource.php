<?php

// ─── RESOURCES ────────────────────────────────────────────────────────────────
namespace App\Modules\Lead\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;

class LeadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'stage'          => $this->stage,
            'priority'       => $this->priority,
            // this user's personal star (set by the list query; looked up for a single lead)
            'starred'        => (bool) ($this->starred ?? $this->stars()->where('user_id', auth()->id())->exists()),
            'language'       => $this->language,
            'category'       => $this->category,                 // the primary category
            'categories'     => $this->categoryNames(),         // every category, primary first
            'source'         => $this->source,
            'source_label'   => $this->source ? $this->source_label : null,
            // other leads from the same contact (the same person enquiring again) — null when not computed (single-lead views)
            'repeat_count'   => isset($this->contact_leads_count) ? max(0, (int) $this->contact_leads_count - 1) : null,
            'origin_type'    => $this->origin_type,
            'origin_label'   => $this->origin_label,
            'notes'          => $this->notes,
            'crm_id'         => $this->crm_id,
            'lost_reason_category' => $this->lost_reason_category,   // the reason type picked when it was marked lost
            'close_reason'   => $this->close_reason,   // the note given when it was closed (enrolled / lost)
            'followed_up_at' => $this->followed_up_at?->toIso8601String(),
            'enrolled_at'    => $this->enrolled_at?->toIso8601String(),
            'lost_at'        => $this->lost_at?->toIso8601String(),
            'assigned_at'    => $this->assigned_at?->toIso8601String(),
            'created_at'     => $this->created_at->toIso8601String(),
            // when it was last contacted (a logged call / message …) and the date of its open follow-up — only on list rows
            'last_contact_at'   => ($t = $this->last_contact_at ?? $this->followed_up_at) ? \Illuminate\Support\Carbon::parse($t)->toIso8601String() : null,   // the latest logged call, else when the lead was first followed up (moving a lead to Contacted / Proposal … counts as contact)
            'next_follow_up_at' => isset($this->next_follow_up_at) ? \Illuminate\Support\Carbon::parse($this->next_follow_up_at)->toIso8601String() : null,
            // latest logged activity (stage change, assignment, note …); falls back to the last edit, then creation
            'last_activity_at' => ($this->last_event_at ? \Illuminate\Support\Carbon::parse($this->last_event_at) : ($this->updated_at ?? $this->created_at))->toIso8601String(),
            // Opportunity — the catalog item + amount this lead converts on. Set both and reach
            // "enrolled" to auto-record a sale and post the counsellor's incentive.
            'referred_by' => $this->whenLoaded('referrer', fn () => \App\Modules\Lead\Http\Controllers\LeadReferralController::shape($this->referrer)),
            'listing_id'  => $this->listing_id,
            'sale_value'  => $this->sale_value !== null ? (float) $this->sale_value : null,
            'cost'        => $this->cost !== null ? (float) $this->cost : null,   // what the lead cost to get (feeds cost per converted lead)
            'verified_at' => $this->verified_at?->toIso8601String(),
            'verified_by' => $this->verified_by,
            'verification_rejected_at' => $this->verification_rejected_at?->toIso8601String(),
            'verification_reject_reason' => $this->verification_reject_reason,
            'listing'     => $this->whenLoaded('listing', fn() => $this->listing ? [
                'id' => $this->listing->id, 'title' => $this->listing->title, 'price' => (float) $this->listing->price,
            ] : null),
            'sale'        => $this->whenLoaded('sale', fn() => $this->sale ? [
                'id' => $this->sale->id, 'amount' => (float) $this->sale->amount, 'sold_at' => $this->sale->sold_at?->toDateString(),
            ] : null),
            'contact'    => $this->whenLoaded('contact', fn() => [
                'id'    => $this->contact->id,
                'name'  => $this->contact->name,
                'phone' => $this->contact->phone,
                'email' => $this->contact->email,
                // The originating WhatsApp chat id (@c.us or @lid) — an @lid contact never had a
                // phone-derived chat id to re-derive, so callers matching a WA chat to this lead
                // (e.g. the mobile app's Mine/Unassigned chat-list tabs) must match on this first
                // and fall back to `phone` only when it's absent.
                'wa_id' => $this->contact->wa_id,
                'phone_is_real' => $this->contact->phoneLooksReal(),   // false = an @lid id, not a dialable number
                'labels'=> $this->contact->relationLoaded('labels')
                    ? $this->contact->labels->map(fn($l) => ['id' => $l->id, 'name' => $l->name, 'color' => $l->color])
                    : [],
            ]),
            'assigned_to' => $this->whenLoaded('assignedTo', fn() => $this->assignedTo ? [
                'id'         => $this->assignedTo->id,
                'name'       => $this->assignedTo->name,
                'email'      => $this->assignedTo->email,
                'department' => $this->assignedTo->department,
            ] : null),
            // original owner (fixed) · current owner (assigned_to above) · who holds the open follow-up — three different people after a transfer, switch or cover
            'original_owner' => $this->whenLoaded('originalOwner', fn () => ($o = $this->originalOwner ?: $this->assignedTo) ? ['id' => $o->id, 'name' => $o->name] : null),
            'follow_up_user' => $this->when(isset($this->follow_up_user_id), fn () => $this->follow_up_user_id ? ['id' => (int) $this->follow_up_user_id, 'name' => $this->follow_up_user_name] : null),
            // who holds each role: lists show the original owner, follow-up staff and closer side by side
            'roles' => $this->whenLoaded('activeRoles', fn () => collect(['owner', 'follow_up', 'closer', 'receiver'])->mapWithKeys(fn ($r) => [$r => $this->activeRoles->where('role', $r)->map(fn ($x) => ['id' => $x->user_id, 'name' => $x->user?->name])->values()])),
            'assigned_by' => $this->whenLoaded('assignedBy', fn() => $this->assignedBy?->name),
            'flow_node'   => $this->whenLoaded('flowNode', fn() => $this->flowNode ? ['id' => $this->flowNode->id, 'title' => $this->flowNode->title] : null),
            'campaign'    => $this->whenLoaded('campaign', fn() => $this->campaign ? ['id' => $this->campaign->id, 'name' => $this->campaign->name] : null),
            'wa_open_campaign' => $this->whenLoaded('waOpenCampaign', fn() => $this->waOpenCampaign ? ['id' => $this->waOpenCampaign->id, 'name' => $this->waOpenCampaign->campaign_name] : null),
            'events'      => $this->whenLoaded('events', fn() => $this->events->map(fn($e) => [
                'id'         => $e->id,
                'event'      => $e->event,
                'payload'    => $e->payload,
                'user'       => $e->user?->name,
                'created_at' => $e->created_at->toIso8601String(),
            ])),
        ];
    }
}

