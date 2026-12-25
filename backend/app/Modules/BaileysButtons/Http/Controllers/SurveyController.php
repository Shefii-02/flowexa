<?php

namespace App\Modules\BaileysButtons\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\BaileysButtons\Models\BaileysSurvey;
use App\Modules\BaileysButtons\Models\BaileysSurveyResponse;
use App\Modules\BaileysButtons\Services\ActivityLogger;
use App\Modules\BaileysButtons\Services\SessionCheck;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SurveyController extends Controller
{
    public function __construct(private ActivityLogger $log, private SessionCheck $session) {}

    private function survey(Request $r, int $id): BaileysSurvey
    {
        return BaileysSurvey::where('company_id', $r->user()->company_id)->findOrFail($id);
    }

    private function rules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes|' : '';
        return [
            'number_id'               => $partial ? 'prohibited' : 'required|integer',
            'name'                    => $req . 'required|string|max:150',
            'trigger_keywords'        => 'nullable|array',
            'trigger_keywords.*'      => 'string|max:100',
            'thank_you'               => 'nullable|string|max:1000',
            'questions'               => $req . 'required|array|min:1|max:50',
            'questions.*.key'         => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_]+$/'],
            'questions.*.text'        => 'required|string|max:1000',
            'questions.*.type'        => ['required', Rule::in(['text', 'number', 'choice'])],
            'questions.*.options'     => 'nullable|array|max:10',
            'questions.*.options.*'   => 'string|max:100',
            'questions.*.required'    => 'nullable|boolean',
        ];
    }

    /** @return string|null a 422 message, or null when the questions are fine */
    private function questionProblem(array $questions): ?string
    {
        $keys = array_column($questions, 'key');
        if (count($keys) !== count(array_unique($keys))) { return 'Question keys must be unique within the survey.'; }
        foreach ($questions as $q) {
            if ($q['type'] === 'choice' && count(array_filter($q['options'] ?? [], fn ($o) => trim((string) $o) !== '')) < 2) {
                return "Question \"{$q['key']}\" needs at least 2 options.";
            }
        }
        return null;
    }

    private function saveQuestions(BaileysSurvey $survey, array $questions): void
    {
        $kept = [];
        foreach (array_values($questions) as $i => $q) {
            $row = $survey->questions()->updateOrCreate(['key' => $q['key']], [
                'text' => $q['text'], 'type' => $q['type'], 'required' => $q['required'] ?? true, 'sort_order' => $i,
                'options' => $q['type'] === 'choice' ? array_values(array_filter($q['options'] ?? [], fn ($o) => trim((string) $o) !== '')) : null,
            ]);
            $kept[] = $row->id;
        }
        $survey->questions()->whereNotIn('id', $kept)->delete();   // questions are matched by key, so earlier answers keep their question
    }

    public function index(Request $r)
    {
        return response()->json(['surveys' => BaileysSurvey::where('company_id', $r->user()->company_id)->when($r->filled('number_id'), fn ($q) => $q->where('number_id', (int) $r->input('number_id')))->withCount(['questions', 'responses'])->orderByDesc('id')->get()]);
    }

    public function store(Request $r)
    {
        $d = $r->validate($this->rules());
        if ($problem = $this->questionProblem($d['questions'])) { return response()->json(['message' => $problem], 422); }
        if (!BaileysNumber::where('company_id', $r->user()->company_id)->whereKey($d['number_id'])->exists()) { return response()->json(['message' => 'Choose one of your connected numbers.'], 422); }
        $survey = BaileysSurvey::create(['company_id' => $r->user()->company_id, 'number_id' => $d['number_id'], 'name' => $d['name'], 'thank_you' => $d['thank_you'] ?? null, 'trigger_keywords' => array_values($d['trigger_keywords'] ?? [])]);
        $this->saveQuestions($survey, $d['questions']);
        $this->log->log($survey->company_id, 'survey.created', "Created survey \"{$survey->name}\"", $survey, [], $r->user()->id, $survey->number_id);
        return response()->json(['survey' => $survey->load('questions')], 201);
    }

    public function show(Request $r, int $id)
    {
        return response()->json(['survey' => $this->survey($r, $id)->load('questions')]);
    }

    public function update(Request $r, int $id)
    {
        $survey = $this->survey($r, $id);
        $d = $r->validate($this->rules(true));
        if (isset($d['questions']) && ($problem = $this->questionProblem($d['questions']))) { return response()->json(['message' => $problem], 422); }
        $survey->update(array_filter([
            'name' => $d['name'] ?? null, 'thank_you' => $d['thank_you'] ?? null,
            'trigger_keywords' => isset($d['trigger_keywords']) ? array_values($d['trigger_keywords']) : null,
        ], fn ($v) => $v !== null));
        if (isset($d['questions'])) { $this->saveQuestions($survey, $d['questions']); }
        $this->log->log($survey->company_id, 'survey.updated', "Updated survey \"{$survey->name}\"", $survey, [], $r->user()->id, $survey->number_id);
        return response()->json(['survey' => $survey->load('questions')]);
    }

    public function destroy(Request $r, int $id)
    {
        $survey = $this->survey($r, $id);
        $responseIds = $survey->responses()->pluck('id');
        \App\Modules\BaileysButtons\Models\BaileysSurveyAnswer::whereIn('response_id', $responseIds)->delete();
        $survey->responses()->delete();
        $survey->questions()->delete();
        $survey->delete();
        $this->log->log($survey->company_id, 'survey.deleted', "Deleted survey \"{$survey->name}\"", null, ['survey_id' => $survey->id], $r->user()->id, $survey->number_id);
        return response()->json(['message' => 'Deleted.']);
    }

    public function activate(Request $r, int $id)
    {
        $survey = $this->survey($r, $id);
        if (!$this->session->isOpen($survey->company_id, $survey->number_id)) { return response()->json(['message' => 'Connect a Baileys number first.'], 422); }
        $survey->update(['status' => 'active']);
        $this->log->log($survey->company_id, 'survey.activated', "Activated survey \"{$survey->name}\"", $survey, [], $r->user()->id, $survey->number_id);
        return response()->json(['survey' => $survey]);
    }

    public function deactivate(Request $r, int $id)
    {
        $survey = $this->survey($r, $id);
        $survey->update(['status' => 'draft']);
        $this->log->log($survey->company_id, 'survey.deactivated', "Deactivated survey \"{$survey->name}\"", $survey, [], $r->user()->id, $survey->number_id);
        return response()->json(['survey' => $survey]);
    }

    public function responses(Request $r, int $id)
    {
        $survey = $this->survey($r, $id);
        $keys = $survey->questions()->pluck('key', 'id');
        $page = BaileysSurveyResponse::where('survey_id', $survey->id)->with('answers')->orderByDesc('id')->paginate(25);
        $page->getCollection()->transform(fn ($resp) => [
            'id' => $resp->id, 'phone' => $resp->phone, 'state' => $resp->state, 'created_at' => $resp->created_at,
            'answers' => $resp->answers->filter(fn ($a) => isset($keys[$a->question_id]))->mapWithKeys(fn ($a) => [$keys[$a->question_id] => $a->value])->all(),
        ]);
        return response()->json($page);
    }
}
