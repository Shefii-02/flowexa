<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Modules\Crm\Services\RecurringTaskService;
use App\Modules\Crm\Services\TaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Routine tasks — templates that create each person's daily tasks (daily / weekly / every 2 weeks / monthly / chosen dates / once). Monitors only. */
class TaskTemplateController extends Controller
{
    public function __construct(private readonly TaskService $tasks, private readonly RecurringTaskService $recurring) {}

    private function guard(): int
    {
        abort_unless($this->tasks->isMonitor(auth()->user()), 403, 'Only admins and team leads manage routine tasks.');

        return (int) auth()->user()->company_id;
    }

    private function rules(): array
    {
        return [
            'title' => 'required|string|max:200', 'description' => 'nullable|string|max:2000', 'category' => 'nullable|string|max:40',
            'priority' => ['sometimes', Rule::in(['low', 'medium', 'high'])],
            'assignee_ids' => 'required|array|min:1', 'assignee_ids.*' => 'integer',
            'frequency' => ['required', Rule::in(TaskTemplate::FREQUENCIES)],
            'weekdays' => 'nullable|array', 'weekdays.*' => 'integer|between:0,6',
            'month_day' => 'nullable|integer|between:1,31',
            'dates' => 'nullable|array|max:60', 'dates.*' => 'date_format:Y-m-d',
            'start_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:start_date',
            'due_time' => 'nullable|date_format:H:i',
            'skip_weekly_off' => 'sometimes|boolean', 'skip_on_leave' => 'sometimes|boolean', 'is_active' => 'sometimes|boolean',
        ];
    }

    private function check(array $d, int $cid): array
    {
        if (in_array($d['frequency'], ['weekly', 'biweekly'], true) && empty($d['weekdays'])) abort(422, 'Pick at least one weekday.');
        if ($d['frequency'] === 'monthly' && empty($d['month_day'])) abort(422, 'Pick the day of the month.');
        if (in_array($d['frequency'], ['dates', 'once'], true) && empty($d['dates'])) abort(422, 'Pick the date(s).');
        $d['assignee_ids'] = User::where('company_id', $cid)->whereIn('id', $d['assignee_ids'])->pluck('id')->all();
        abort_if(!$d['assignee_ids'], 422, 'Pick staff from your company.');

        return $d;
    }

    public function index(): JsonResponse
    {
        $cid = $this->guard();
        $rows = TaskTemplate::where('company_id', $cid)->orderByDesc('is_active')->orderBy('title')->get();
        $names = User::where('company_id', $cid)->whereIn('id', $rows->flatMap->assignee_ids->unique())->pluck('name', 'id');

        return response()->json(['templates' => $rows->map(fn ($t) => $t->toArray() + ['assignees' => collect($t->assignee_ids)->map(fn ($i) => ['id' => $i, 'name' => $names[$i] ?? '—'])->values()])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $cid = $this->guard();
        $d = $this->check($request->validate($this->rules()), $cid);
        $t = TaskTemplate::create($d + ['company_id' => $cid, 'created_by' => auth()->id()]);
        $this->recurring->generate(today(), $cid, $t->id);   // a template that is due today shows up today, not tomorrow

        return response()->json(['template' => $t], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $cid = $this->guard();
        $t = TaskTemplate::where('company_id', $cid)->findOrFail($id);
        $t->update($this->check($request->validate($this->rules()), $cid));
        $this->recurring->generate(today(), $cid, $t->id);

        return response()->json(['template' => $t->fresh()]);
    }

    public function toggle(int $id): JsonResponse
    {
        $t = TaskTemplate::where('company_id', $this->guard())->findOrFail($id);
        $t->update(['is_active' => !$t->is_active]);

        return response()->json(['template' => $t]);
    }

    public function destroy(int $id): JsonResponse
    {
        TaskTemplate::where('company_id', $this->guard())->findOrFail($id)->delete();   // tasks already made stay (template_id just points at nothing)

        return response()->json(['ok' => true]);
    }

    /** POST tasks/templates/run — make today's routine tasks now (e.g. after editing). */
    public function run(): JsonResponse
    {
        return response()->json(['created' => $this->recurring->generate(today(), $this->guard())]);
    }
}
