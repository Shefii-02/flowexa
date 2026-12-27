<?php

namespace Tests\Unit;

use App\Modules\Review\Services\ReviewFormRules as R;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReviewFormRulesTest extends TestCase
{
    public function test_defaults_have_an_overall_rating_question_first_and_a_message_with_all_placeholders(): void
    {
        $d = R::defaults();
        $this->assertSame('rating', $d['questions'][0]['type']);
        foreach (['{customer}', '{staff}', '{course}'] as $p) { $this->assertStringContainsString($p, $d['message_template']); }
        $this->assertSame($d['questions'], R::validateQuestions($d['questions']));
    }

    public function test_validate_questions_rejects_choice_without_options_duplicate_keys_and_scale_7(): void
    {
        foreach ([
            [['key' => 'a', 'type' => 'choice', 'label' => 'Pick', 'required' => true]],
            [['key' => 'a', 'type' => 'text', 'label' => 'A', 'required' => false], ['key' => 'a', 'type' => 'text', 'label' => 'B', 'required' => false]],
            [['key' => 'a', 'type' => 'rating', 'label' => 'A', 'required' => true, 'scale' => 7]],
            [],
        ] as $bad) {
            try { R::validateQuestions($bad); $this->fail('should reject ' . json_encode($bad)); } catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
    }

    public function test_validate_answers_rejects_missing_required_rating_above_scale_and_choice_not_in_options(): void
    {
        $q = [
            ['key' => 'r', 'type' => 'rating', 'label' => 'R', 'required' => true, 'scale' => 5],
            ['key' => 'c', 'type' => 'choice', 'label' => 'C', 'required' => false, 'options' => ['Yes', 'No']],
            ['key' => 't', 'type' => 'text', 'label' => 'T', 'required' => false],
        ];
        foreach ([[], ['r' => 6], ['r' => 0], ['r' => 3, 'c' => 'Maybe']] as $bad) {
            try { R::validateAnswers($q, $bad); $this->fail('should reject ' . json_encode($bad)); } catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
        $this->assertSame(['r' => 4, 'c' => 'Yes'], R::validateAnswers($q, ['r' => '4', 'c' => 'Yes', 't' => '  ', 'junk' => 'x']));
    }

    public function test_overall_normalises_a_10_scale_answer_to_5_and_averages(): void
    {
        $q = [['key' => 'a', 'type' => 'rating', 'label' => 'A', 'required' => true, 'scale' => 10], ['key' => 'b', 'type' => 'rating', 'label' => 'B', 'required' => true, 'scale' => 5]];
        $this->assertSame(4.5, R::overall($q, ['a' => 10, 'b' => 4]));
        $this->assertNull(R::overall([['key' => 't', 'type' => 'text', 'label' => 'T', 'required' => false]], ['t' => 'x']));
    }
}
