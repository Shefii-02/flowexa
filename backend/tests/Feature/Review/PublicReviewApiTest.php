<?php

namespace Tests\Feature\Review;

use App\Modules\Review\Models\ReviewAnswer;
use App\Modules\Review\Models\ReviewRequest;
use Illuminate\Support\Facades\DB;

class PublicReviewApiTest extends ReviewTestCase
{
    private function link(): string
    {
        $this->user(1, 'admin'); $this->user(2, 'counsellor');
        $this->lead(1, 'enrolled', 1, 2);
        $this->actingAs(\App\Models\User::find(1));
        $this->postJson('/api/v1/reviews/leads/1/request')->assertCreated();
        return ReviewRequest::first()->token;
    }

    private function good(): array { return ['answers' => ['overall' => 5, 'staff' => 4, 'counselling' => 5, 'recommend' => 'yes', 'comment' => 'Great help']]; }

    public function test_get_returns_prefilled_names_and_questions_and_marks_opened(): void
    {
        $t = $this->link();
        $this->getJson("/api/v1/public/review/$t")->assertOk()->assertJsonPath('customer_name', 'Asha')->assertJsonPath('course', 'IELTS Batch')->assertJsonPath('staff_name', 'Counsellor 2')
            ->assertJsonMissingPath('customer_phone')->assertJsonMissingPath('lead_id');
        $this->assertSame('opened', ReviewRequest::first()->status);
    }

    public function test_submit_stores_answers_and_overall_and_closes_the_link(): void
    {
        $t = $this->link();
        $this->postJson("/api/v1/public/review/$t", $this->good())->assertCreated();
        $a = ReviewAnswer::first();
        $this->assertSame(4.67, $a->overall_rating);
        $this->assertSame('Great help', $a->comment);
        $this->assertSame('submitted', ReviewRequest::first()->status);
        $this->getJson("/api/v1/public/review/$t")->assertStatus(410);
    }

    public function test_second_submit_is_410_and_only_one_answer_row_exists(): void
    {
        $t = $this->link();
        $this->postJson("/api/v1/public/review/$t", $this->good())->assertCreated();
        $this->postJson("/api/v1/public/review/$t", $this->good())->assertStatus(410);
        $this->assertSame(1, ReviewAnswer::count());
    }

    public function test_expired_unknown_and_used_tokens_return_identical_410_bodies(): void
    {
        $t = $this->link();
        ReviewRequest::first()->update(['expires_at' => now()->subMinute()]);
        $expired = $this->getJson("/api/v1/public/review/$t")->assertStatus(410)->json();
        $unknown = $this->getJson('/api/v1/public/review/' . str_repeat('x', 40))->assertStatus(410)->json();
        $short = $this->postJson('/api/v1/public/review/abc', $this->good())->assertStatus(410)->json();
        $this->assertSame($expired, $unknown); $this->assertSame($unknown, $short);
        $this->assertSame('expired', ReviewRequest::first()->status);
        $this->postJson("/api/v1/public/review/$t", $this->good())->assertStatus(410);
        $this->assertSame(0, ReviewAnswer::count());
    }

    public function test_old_questions_are_used_after_the_admin_edits_the_form(): void
    {
        $t = $this->link();
        $this->putJson('/api/v1/reviews/form', ['questions' => [['key' => 'only', 'type' => 'rating', 'label' => 'New form', 'required' => true, 'scale' => 10]], 'message_template' => 'Hi {customer}', 'expiry_days' => 5])->assertCreated();
        $q = $this->getJson("/api/v1/public/review/$t")->json('questions');
        $this->assertSame('overall', $q[0]['key']);
        $this->postJson("/api/v1/public/review/$t", ['answers' => ['only' => 9]])->assertStatus(422);
        $this->postJson("/api/v1/public/review/$t", $this->good())->assertCreated();
    }

    public function test_validation_errors_are_per_field_422_and_do_not_use_up_the_link(): void
    {
        $t = $this->link();
        $this->postJson("/api/v1/public/review/$t", ['answers' => ['overall' => 9, 'recommend' => 'maybe']])->assertStatus(422)
            ->assertJsonValidationErrors(['answers.overall', 'answers.staff', 'answers.counselling', 'answers.recommend']);
        $this->assertSame('sent', ReviewRequest::first()->status);
        $this->postJson("/api/v1/public/review/$t", $this->good())->assertCreated();
    }

    public function test_review_notifies_the_staff_and_a_low_rating_also_notifies_admins(): void
    {
        $t = $this->link();
        $this->postJson("/api/v1/public/review/$t", ['answers' => ['overall' => 1, 'staff' => 1, 'counselling' => 2, 'recommend' => 'no']])->assertCreated();
        $this->assertSame([2], DB::table('user_notifications')->where('type', 'review_received')->pluck('user_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame([1], DB::table('user_notifications')->where('type', 'review_low')->pluck('user_id')->map(fn ($i) => (int) $i)->all());
    }
}
