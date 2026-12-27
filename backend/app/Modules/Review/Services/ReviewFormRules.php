<?php

namespace App\Modules\Review\Services;

use Illuminate\Validation\ValidationException;

/** What a review form may contain, and how an answer sheet is checked and scored. Pure — no database. */
class ReviewFormRules
{
    public const TYPES = ['rating', 'text', 'long_text', 'choice', 'yes_no'];
    public const PLACEHOLDERS = ['{customer}', '{staff}', '{course}'];

    public static function defaults(): array
    {
        return [
            'questions' => [
                ['key' => 'overall',    'type' => 'rating',    'label' => 'How was your overall experience?',        'required' => true,  'scale' => 5, 'low_label' => 'Poor', 'high_label' => 'Excellent'],
                ['key' => 'staff',      'type' => 'rating',    'label' => 'How was the behaviour of our staff?',      'required' => true,  'scale' => 5, 'low_label' => 'Poor', 'high_label' => 'Excellent'],
                ['key' => 'counselling', 'type' => 'rating',   'label' => 'How clear was the counselling you got?',   'required' => true,  'scale' => 5, 'low_label' => 'Unclear', 'high_label' => 'Very clear'],
                ['key' => 'recommend',  'type' => 'yes_no',    'label' => 'Would you recommend us to a friend?',      'required' => true],
                ['key' => 'comment',    'type' => 'long_text', 'label' => 'Anything else you would like to tell us?', 'required' => false],
            ],
            'message_template' => "Hi {customer}, thank you for joining {course}! {staff} looked after you. Could you share your experience in 1 minute? It helps us improve:",
            'expiry_days' => 14,
        ];
    }

    /** @throws ValidationException */
    public static function validateQuestions(array $questions): array
    {
        $err = [];
        if (!$questions || count($questions) > 30) { $err['questions'] = ['Add between 1 and 30 questions.']; }
        $clean = []; $seen = [];
        foreach (array_values($questions) as $i => $q) {
            $key = trim((string) ($q['key'] ?? '')); $type = $q['type'] ?? ''; $label = trim((string) ($q['label'] ?? ''));
            if (!preg_match('/^[a-z0-9_]{1,40}$/', $key)) { $err["questions.$i.key"] = ['The question id must be letters, numbers or _.']; continue; }
            if (isset($seen[$key])) { $err["questions.$i.key"] = ['Two questions have the same id.']; continue; }
            $seen[$key] = true;
            if (!in_array($type, self::TYPES, true)) { $err["questions.$i.type"] = ['Unknown question type.']; continue; }
            if ($label === '' || mb_strlen($label) > 200) { $err["questions.$i.label"] = ['Write the question (up to 200 characters).']; continue; }
            $row = ['key' => $key, 'type' => $type, 'label' => $label, 'required' => (bool) ($q['required'] ?? false)];
            if ($type === 'rating') {
                $scale = (int) ($q['scale'] ?? 5);
                if (!in_array($scale, [5, 10], true)) { $err["questions.$i.scale"] = ['The rating scale is 5 or 10.']; continue; }
                $row['scale'] = $scale;
                foreach (['low_label', 'high_label'] as $l) { if (filled($q[$l] ?? null)) { $row[$l] = mb_substr(trim((string) $q[$l]), 0, 40); } }
            }
            if ($type === 'choice') {
                $opts = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($q['options'] ?? [])), 'strlen')));
                if (count($opts) < 2 || count($opts) > 12) { $err["questions.$i.options"] = ['Give 2 to 12 choices.']; continue; }
                $row['options'] = $opts;
            }
            $clean[] = $row;
        }
        if ($err) { throw ValidationException::withMessages($err); }
        return $clean;
    }

    /** @throws ValidationException */
    public static function validateAnswers(array $questions, array $answers): array
    {
        $err = []; $clean = [];
        foreach ($questions as $q) {
            $k = $q['key']; $v = $answers[$k] ?? null; $v = is_string($v) ? trim($v) : $v;
            if ($v === null || $v === '') {
                if ($q['required']) { $err["answers.$k"] = ['Please answer this.']; }
                continue;
            }
            switch ($q['type']) {
                case 'rating':
                    $n = filter_var($v, FILTER_VALIDATE_INT);
                    if ($n === false || $n < 1 || $n > ($q['scale'] ?? 5)) { $err["answers.$k"] = ['Pick a rating from 1 to ' . ($q['scale'] ?? 5) . '.']; continue 2; }
                    $clean[$k] = $n; break;
                case 'yes_no':
                    $b = is_bool($v) ? $v : (in_array(strtolower((string) $v), ['yes', '1', 'true'], true) ? true : (in_array(strtolower((string) $v), ['no', '0', 'false'], true) ? false : null));
                    if ($b === null) { $err["answers.$k"] = ['Choose Yes or No.']; continue 2; }
                    $clean[$k] = $b ? 'Yes' : 'No'; break;
                case 'choice':
                    if (!in_array($v, $q['options'] ?? [], true)) { $err["answers.$k"] = ['Choose one of the options.']; continue 2; }
                    $clean[$k] = $v; break;
                default:
                    $max = $q['type'] === 'text' ? 200 : 2000;
                    if (!is_string($v) || mb_strlen($v) > $max) { $err["answers.$k"] = ["Keep it under $max characters."]; continue 2; }
                    $clean[$k] = $v;
            }
        }
        if ($err) { throw ValidationException::withMessages($err); }
        return $clean;
    }

    /** Average of the star answers, each scaled to 5. Null when the form had no star question answered. */
    public static function overall(array $questions, array $answers): ?float
    {
        $vals = [];
        foreach ($questions as $q) {
            if ($q['type'] === 'rating' && isset($answers[$q['key']])) { $vals[] = $answers[$q['key']] / ($q['scale'] ?? 5) * 5; }
        }
        return $vals ? round(array_sum($vals) / count($vals), 2) : null;
    }
}
