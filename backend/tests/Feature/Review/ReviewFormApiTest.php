<?php

namespace Tests\Feature\Review;

class ReviewFormApiTest extends ReviewTestCase
{
    private function body(array $o = []): array
    {
        return array_replace(['questions' => [['key' => 'overall', 'type' => 'rating', 'label' => 'Rate us', 'required' => true, 'scale' => 10]], 'message_template' => 'Hi {customer}, review {staff}:', 'expiry_days' => 7], $o);
    }

    public function test_no_saved_form_returns_defaults(): void
    {
        $this->actingAs($this->user(1, 'counsellor'));
        $this->getJson('/api/v1/reviews/form')->assertOk()->assertJsonPath('is_default', true)->assertJsonPath('form.questions.0.type', 'rating');
    }

    public function test_put_creates_version_2_and_old_version_is_inactive(): void
    {
        $this->actingAs($this->user(1, 'admin'));
        $this->putJson('/api/v1/reviews/form', $this->body())->assertCreated()->assertJsonPath('version', 1);
        $this->putJson('/api/v1/reviews/form', $this->body(['expiry_days' => 30]))->assertCreated()->assertJsonPath('version', 2);
        $this->assertSame([false, true], \App\Modules\Review\Models\ReviewForm::orderBy('version')->pluck('is_active')->all());
        $this->getJson('/api/v1/reviews/form')->assertJsonPath('form.expiry_days', 30)->assertJsonPath('is_default', false);
    }

    public function test_staff_role_gets_403_on_put(): void
    {
        $this->actingAs($this->user(1, 'counsellor'));
        $this->putJson('/api/v1/reviews/form', $this->body())->assertForbidden();
    }

    public function test_message_template_must_contain_customer_placeholder_and_bad_questions_are_422(): void
    {
        $this->actingAs($this->user(1, 'owner'));
        $this->putJson('/api/v1/reviews/form', $this->body(['message_template' => 'Please review us']))->assertStatus(422)->assertJsonValidationErrors('message_template');
        $this->putJson('/api/v1/reviews/form', $this->body(['questions' => [['key' => 'x', 'type' => 'choice', 'label' => 'Pick', 'required' => true]]]))->assertStatus(422);
    }
}
