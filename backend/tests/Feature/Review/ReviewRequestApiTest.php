<?php

namespace Tests\Feature\Review;

use App\Modules\Review\Models\ReviewRequest;

class ReviewRequestApiTest extends ReviewTestCase
{
    public function test_only_enrolled_leads_can_request_a_review(): void
    {
        $this->actingAs($this->user(1, 'admin'));
        $this->lead(1, 'new'); $this->lead(2, 'lost');
        $this->postJson('/api/v1/reviews/leads/1/request')->assertStatus(422);
        $this->postJson('/api/v1/reviews/leads/2/request')->assertStatus(422);
    }

    public function test_primary_staff_is_the_closer_and_other_roles_are_in_staff_ids(): void
    {
        $this->actingAs($this->user(1, 'admin')); $this->user(2, 'counsellor'); $this->user(3, 'counsellor');
        $this->lead(1, 'enrolled', 1, 2); $this->role(1, 3, 'closer'); $this->role(1, 2, 'follow_up');
        $this->postJson('/api/v1/reviews/leads/1/request')->assertCreated();
        $r = ReviewRequest::first();
        $this->assertSame(3, $r->primary_staff_id);
        $this->assertEqualsCanonicalizing([2, 3], $r->staff_ids);
        $this->assertSame(40, strlen($r->token));
    }

    public function test_falls_back_to_lead_owner_when_no_closer_and_refuses_when_neither(): void
    {
        $this->actingAs($this->user(1, 'admin')); $this->user(2, 'counsellor');
        $this->lead(1, 'enrolled', 1, 2); $this->lead(2, 'enrolled', 1, null);
        $this->postJson('/api/v1/reviews/leads/1/request')->assertCreated();
        $this->assertSame(2, ReviewRequest::first()->primary_staff_id);
        $this->postJson('/api/v1/reviews/leads/2/request')->assertStatus(422);
    }

    public function test_second_post_returns_the_same_open_request_and_renew_issues_a_new_one(): void
    {
        $this->actingAs($this->user(1, 'admin')); $this->user(2, 'counsellor');
        $this->lead(1, 'enrolled', 1, 2);
        $a = $this->postJson('/api/v1/reviews/leads/1/request')->assertCreated()->json('request.url');
        $b = $this->postJson('/api/v1/reviews/leads/1/request')->assertOk()->json('request.url');
        $this->assertSame($a, $b);
        $c = $this->postJson('/api/v1/reviews/leads/1/request?renew=1')->assertCreated()->json('request.url');
        $this->assertNotSame($a, $c);
        $this->assertSame(['expired', 'sent'], ReviewRequest::orderBy('id')->pluck('status')->all());
    }

    public function test_message_fills_customer_staff_and_course_and_ends_with_the_link(): void
    {
        $this->actingAs($this->user(1, 'admin')); $this->user(2, 'counsellor');
        $this->lead(1, 'enrolled', 1, 2);
        $m = $this->postJson('/api/v1/reviews/leads/1/request')->json('request');
        $this->assertStringContainsString('Asha', $m['message']);
        $this->assertStringContainsString('IELTS Batch', $m['message']);
        $this->assertStringContainsString('Counsellor 2', $m['message']);
        $this->assertStringEndsWith('/review/' . ReviewRequest::first()->token, $m['message']);
    }

    public function test_other_companys_lead_is_404_and_someone_elses_lead_is_403_for_staff(): void
    {
        $this->user(2, 'counsellor'); $this->user(9, 'counsellor', 2);
        $this->lead(1, 'enrolled', 1, 2); $this->lead(2, 'enrolled', 2, 9);
        $this->user(3, 'counsellor');
        $this->actingAs(\App\Models\User::find(3));
        $this->postJson('/api/v1/reviews/leads/2/request')->assertNotFound();
        $this->postJson('/api/v1/reviews/leads/1/request')->assertForbidden();
    }
}
