<?php

namespace Tests\Feature\Review;

use App\Modules\Review\Models\ReviewAnswer;
use App\Modules\Review\Models\ReviewRequest;

class ReviewListApiTest extends ReviewTestCase
{
    /** Staff 2 and 3 each have one submitted review (5★ and 1★); staff 3 also has a link that was never used; lead 3 is enrolled with no request. */
    private function seedReviews(): void
    {
        $this->user(1, 'admin'); $this->user(2, 'counsellor'); $this->user(3, 'counsellor'); $this->user(4, 'counsellor');
        $q = \App\Modules\Review\Services\ReviewFormRules::defaults()['questions'];
        foreach ([[1, 2, 'submitted', 5.0], [2, 3, 'submitted', 1.0], [3, 3, 'sent', null]] as $i => [$lead, $staff, $status, $rating]) {
            $this->lead($lead, 'enrolled', 1, $staff);
            $r = ReviewRequest::create(['company_id' => 1, 'lead_id' => $lead, 'token' => str_pad((string) $lead, 40, 't'), 'questions' => $q, 'customer_name' => "Cust $lead", 'course' => 'IELTS', 'primary_staff_id' => $staff, 'staff_ids' => [$staff], 'status' => $status, 'submitted_at' => $rating ? now() : null]);
            if ($rating) { ReviewAnswer::create(['review_request_id' => $r->id, 'company_id' => 1, 'answers' => ['overall' => (int) $rating], 'overall_rating' => $rating, 'comment' => "c$lead"]); }
        }
        $this->lead(4, 'enrolled', 1, 2);
    }

    public function test_staff_sees_only_reviews_they_are_on_and_staff_id_filter_is_ignored(): void
    {
        $this->seedReviews();
        $this->actingAs(\App\Models\User::find(2));
        $r = $this->getJson('/api/v1/reviews?staff_id=3')->assertOk();
        $this->assertSame(['Cust 1'], collect($r->json('reviews.data'))->pluck('customer_name')->all());
        $this->assertSame(1, $r->json('stats.count')); $this->assertEquals(5.0, $r->json('stats.avg_rating'));
    }

    public function test_a_second_staff_on_the_lead_also_sees_the_review(): void
    {
        $this->seedReviews();
        ReviewRequest::where('lead_id', 1)->update(['staff_ids' => [2, 4]]);
        $this->actingAs(\App\Models\User::find(4));
        $this->assertSame(1, $this->getJson('/api/v1/reviews')->json('stats.count'));
    }

    public function test_admin_sees_all_can_filter_by_staff_and_by_rating(): void
    {
        $this->seedReviews();
        $this->actingAs(\App\Models\User::find(1));
        $this->assertSame(2, $this->getJson('/api/v1/reviews')->json('stats.count'));
        $this->assertSame(['Cust 2'], collect($this->getJson('/api/v1/reviews?staff_id=3')->json('reviews.data'))->pluck('customer_name')->all());
        $this->assertSame(['Cust 2'], collect($this->getJson('/api/v1/reviews?rating_max=2')->json('reviews.data'))->pluck('customer_name')->all());
    }

    public function test_summary_response_rate_and_average_and_is_admin_only(): void
    {
        $this->seedReviews();
        $this->actingAs(\App\Models\User::find(2));
        $this->getJson('/api/v1/reviews/summary')->assertForbidden();
        $this->actingAs(\App\Models\User::find(1));
        $rows = collect($this->getJson('/api/v1/reviews/summary')->assertOk()->json('staff'))->keyBy('staff_id');
        $this->assertEquals(['sent' => 2, 'submitted' => 1, 'response_rate' => 50, 'avg_rating' => 1.0, 'low_count' => 1], collect($rows[3])->only(['sent', 'submitted', 'response_rate', 'avg_rating', 'low_count'])->all());
        $this->assertSame(100, $rows[2]['response_rate']);
    }

    public function test_not_reviewed_lists_enrolled_leads_without_a_submitted_review_and_is_admin_only(): void
    {
        $this->seedReviews();
        $this->actingAs(\App\Models\User::find(2));
        $this->getJson('/api/v1/reviews/not-reviewed')->assertForbidden();
        $this->actingAs(\App\Models\User::find(1));
        $rows = collect($this->getJson('/api/v1/reviews/not-reviewed')->assertOk()->json('leads'))->keyBy('lead_id');
        $this->assertEqualsCanonicalizing([3, 4], $rows->keys()->all());
        $this->assertSame('sent', $rows[3]['request_status']); $this->assertNull($rows[4]['request_status']);
    }
}
