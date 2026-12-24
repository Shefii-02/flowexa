<?php

namespace App\Services\LeadAssignment;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\LeadAssignmentRule;
use App\Models\User;

class DuplicateLeadDetector
{
    public function check(
        Company $company,
        Contact $contact,
        ?int $campaignId = null,
        ?Lead $lead = null
    ): array {
        $rule = LeadAssignmentRule::where('company_id', $company->id)->first();
        $windowDays = $rule?->duplicate_window_days ?? 90;
        $defaultAction = $rule?->duplicate_action ?? 'assign_same_staff';

        // the SAME number under any spelling (91… / +91… / without 91) is one customer, even when older data holds it as two contact rows
        $sameIds = array_values(array_unique(array_merge([(int) $contact->id], $contact->phone ? Contact::sameNumberIds((int) $company->id, (string) $contact->phone) : [])));

        $previous = LeadAssignment::whereIn('contact_id', $sameIds)
            ->where('company_id', $company->id)
            ->latest()
            ->first();

        if (!$previous) {
            return [
                'is_duplicate'          => false,
                'previous_assignment'   => null,
                'previous_staff'        => null,
                'previous_campaign'     => null,
                'days_since_last_lead'  => 0,
                'recommended_action'    => 'create_new',
                'reason'                => 'First time lead',
            ];
        }

        $daysSince = (int) $previous->created_at->diffInDays(now());
        $previousStaff = $previous->staff_id ? User::find($previous->staff_id) : null;
        $previousCampaign = $previous->campaign_id ? \App\Models\Campaign::find($previous->campaign_id) : null;

        // "Same number again → same staff": any earlier lead / assignment of this number that was given to someone, within the window.
        // Off (the default) = nothing here, the normal rules below decide.
        if ($rule?->same_number_same_staff && $daysSince <= $windowDays) {
            $sharedId = ($lead ? Lead::where('company_id', $company->id)->whereIn('contact_id', $sameIds)->where('id', '!=', $lead->id)
                    ->whereNotNull('assigned_to')->latest('id')->value('assigned_to') : null)
                ?? $previous->staff_id;
            $shared = $sharedId ? User::where('company_id', $company->id)->find($sharedId) : null;
            if ($shared) {
                return [
                    'is_duplicate'         => true,
                    'previous_assignment'  => $previous,
                    'previous_staff'       => $shared,
                    'previous_campaign'    => $previousCampaign,
                    'days_since_last_lead' => $daysSince,
                    'recommended_action'   => 'assign_same_staff',
                    'reason'               => 'Same number came again — already shared with this staff member',
                ];
            }
        }

        // "Assign to same staff" only follows an OPEN lead of this contact (not enrolled / converted / closed / lost) that is the
        // same category + product item, or the same campaign — and whose owner is still set. Anything else is routed as a fresh lead.
        $openMatch = $lead ? $this->openMatchingLead($lead) : null;
        if ($lead && $defaultAction === 'assign_same_staff') {
            $matchStaff = $openMatch?->assigned_to ? User::find($openMatch->assigned_to) : null;
            if (!$matchStaff) {
                return [
                    'is_duplicate'         => false,
                    'previous_assignment'  => $previous,
                    'previous_staff'       => null,
                    'previous_campaign'    => $previousCampaign,
                    'days_since_last_lead' => $daysSince,
                    'recommended_action'   => 'create_new',
                    'reason'               => 'No open lead with the same category + product or campaign — routed as new',
                ];
            }
            if ($daysSince <= $windowDays) {
                return [
                    'is_duplicate'         => true,
                    'previous_assignment'  => $previous,
                    'previous_staff'       => $matchStaff,
                    'previous_campaign'    => $previousCampaign,
                    'days_since_last_lead' => $daysSince,
                    'recommended_action'   => 'assign_same_staff',
                    'reason'               => "Open lead #{$openMatch->id} (same category/product or campaign) is with this staff member",
                ];
            }
        }

        // Same campaign duplicate
        if ($campaignId && $previous->campaign_id === $campaignId) {
            return [
                'is_duplicate'         => true,
                'previous_assignment'  => $previous,
                'previous_staff'       => $previousStaff,
                'previous_campaign'    => $previousCampaign,
                'days_since_last_lead' => $daysSince,
                'recommended_action'   => 'merge',
                'reason'               => 'Same campaign duplicate',
            ];
        }

        // Existing converted customer
        if ($contact->lead_stage === 'converted') {
            return [
                'is_duplicate'         => true,
                'previous_assignment'  => $previous,
                'previous_staff'       => $previousStaff,
                'previous_campaign'    => $previousCampaign,
                'days_since_last_lead' => $daysSince,
                'recommended_action'   => 'assign_same_staff',
                'reason'               => 'Existing customer — reassigning to previous handler',
            ];
        }

        // Within duplicate window
        if ($daysSince <= $windowDays) {
            return [
                'is_duplicate'         => true,
                'previous_assignment'  => $previous,
                'previous_staff'       => $previousStaff,
                'previous_campaign'    => $previousCampaign,
                'days_since_last_lead' => $daysSince,
                'recommended_action'   => $defaultAction,
                'reason'               => "Duplicate within {$windowDays}-day window ({$daysSince} days ago)",
            ];
        }

        // Old lead — treat as new
        return [
            'is_duplicate'         => false,
            'previous_assignment'  => $previous,
            'previous_staff'       => $previousStaff,
            'previous_campaign'    => $previousCampaign,
            'days_since_last_lead' => $daysSince,
            'recommended_action'   => 'create_new',
            'reason'               => "Previous lead is {$daysSince} days old — treating as new",
        ];
    }

    public function isSameCampaignLead(Contact $contact, int $campaignId): bool
    {
        return LeadAssignment::where('contact_id', $contact->id)
            ->where('campaign_id', $campaignId)
            ->exists();
    }

    /** The contact's other open lead that matches this one by (category + product item) or by campaign, with an owner. */
    public function openMatchingLead(Lead $lead): ?Lead
    {
        $cats = array_map('mb_strtolower', $lead->categoryNames());
        return Lead::where('company_id', $lead->company_id)
            ->where('contact_id', $lead->contact_id)
            ->where('id', '!=', $lead->id)
            ->whereNotNull('assigned_to')
            ->whereNotIn('stage', ['enrolled', 'lost', 'closed', 'converted'])
            ->latest('id')
            ->get()
            ->first(function (Lead $o) use ($lead, $cats) {
                if ($lead->campaign_id && $o->campaign_id === $lead->campaign_id) {
                    return true;
                }
                $sameProduct = $lead->listing_id && $o->listing_id === $lead->listing_id;
                $sameCat = $cats && array_intersect($cats, array_map('mb_strtolower', $o->categoryNames()));
                return $sameProduct && $sameCat;
            });
    }
}
