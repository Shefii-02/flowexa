<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CrmTask;
use App\Modules\Crm\Services\TaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    public function __construct(private readonly TaskService $tasks) {}

    private function companyId(): int
    {
        return (int) auth()->user()->company_id;
    }

    /** Admin / owner / team lead (the "parent" staff) monitor every task in the company. */
    private function isMonitor(): bool
    {
        return $this->tasks->isMonitor(auth()->user());
    }

    /** Company tasks; everyone else only sees tasks assigned to them or created by them. */
    private function scoped()
    {
        return $this->tasks->scopedFor(auth()->user());
    }

    /** Full edit/delete: monitors and whoever created the task. The assignee can only update progress (see update/toggle). */
    private function canManage(CrmTask $t): bool
    {
        return $this->isMonitor() || (int) $t->created_by === (int) auth()->id();
    }

    public function index(Request $request): JsonResponse
    {
        $tasks = $this->scoped()
            ->with(['contact:id,name,phone', 'assignee:id,name', 'creator:id,name', 'deal:id,title', 'lead:id,contact_id,stage', 'lead.contact:id,name,phone'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('assigned_to'), fn ($q) => $q->where('assigned_to', $request->integer('assigned_to')))
            // tabs: todo = to-do list items, scheduled = dated calls/emails/chats/meetings, followup = follow-ups
            ->when($request->query('tab') === 'todo', fn ($q) => $q->where('type', 'todo'))
            ->when($request->query('tab') === 'scheduled', fn ($q) => $q->whereIn('type', ['call', 'email', 'whatsapp', 'meeting']))
            ->when($request->query('tab') === 'followup', fn ($q) => $q->where('type', 'followup'))
            ->when($request->query('exclude_type'), fn ($q, $t) => $q->where('type', '!=', $t))
            ->when($request->filled('lead_id'), fn ($q) => $q->where('lead_id', $request->integer('lead_id')))
            ->when($request->boolean('by_me'), fn ($q) => $q->where('created_by', auth()->id()))
            ->when($request->boolean('mine'), fn ($q) => $q->where('assigned_to', auth()->id()))
            ->when($request->filled('contact_id'), fn ($q) => $q->where('contact_id', $request->integer('contact_id')))
            ->when($request->filled('deal_id'), fn ($q) => $q->where('deal_id', $request->integer('deal_id')))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByRaw('due_at IS NULL, due_at ASC')
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $tasks, 'monitor' => $this->isMonitor()]);
    }

    public function store(Request $request): JsonResponse
    {
        [$task, $cancelled] = $this->tasks->create(auth()->user(), $this->validated($request));

        return response()->json(['data' => $task->fresh()->load($this->with()), 'cancelled' => $cancelled, 'leave_warning' => $this->leaveWarning($task), 'clash_warning' => $this->clashWarning($task)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $task = $this->scoped()->findOrFail($id);
        $data = $this->validated($request, isUpdate: true);
        if (!$this->canManage($task)) {
            // the assignee may move the status along and snooze (change the due time); nothing else
            $data = array_intersect_key($data, ['status' => 1, 'cancel_reason' => 1] + ((int) $task->assigned_to === (int) auth()->id() ? ['due_at' => 1] : []));
        }
        unset($data['sync_todo']);
        if (isset($data['status'])) {
            $data['completed_at'] = $data['status'] === 'done' ? ($task->completed_at ?? now()) : null;
            $data['cancelled_at'] = $data['status'] === 'cancelled' ? now() : null;
            if ($data['status'] !== 'cancelled') { unset($data['cancel_reason']); }
        }
        $task->update($data);
        if (array_key_exists('due_at', $data)) { $task->forceFill(['reminder_sent_at' => null])->saveQuietly(); }   // a moved / snoozed task is reminded again at its new time
        $this->mirror($task, array_intersect_key($data, array_flip(['status', 'completed_at', 'title', 'due_at'])));

        return response()->json(['data' => $task->fresh()->load('contact:id,name,phone', 'assignee:id,name', 'creator:id,name')] + (array_intersect_key($data, array_flip(['due_at', 'assigned_to'])) ? ['leave_warning' => $this->leaveWarning($task->fresh()), 'clash_warning' => $this->clashWarning($task->fresh())] : []));
    }

    /** Another open task of the same person at (about) the same time — a warning, never a block. */
    private function clashWarning(CrmTask $task): ?string
    {
        if (!$task->due_at || !$task->assigned_to || $task->status === 'done' || $task->type === 'todo') { return null; }
        $due = \Illuminate\Support\Carbon::parse($task->due_at);
        if ($due->format('H:i') === '00:00') { return null; }   // a date with no time cannot clash
        $other = CrmTask::where('company_id', $this->companyId())->where('assigned_to', $task->assigned_to)->where('status', 'open')->where('type', '!=', 'todo')->where('id', '!=', $task->id)
            ->whereBetween('due_at', [$due->copy()->subMinutes(14), $due->copy()->addMinutes(14)])->first();
        return $other ? '⏰ Already booked: "' . $other->title . '" is due at ' . \Illuminate\Support\Carbon::parse($other->due_at)->format('d M, h:i A') . ' for the same person.' : null;
    }

    /** POST /tasks/bulk { ids[], action: complete|reassign, assigned_to? } — finish or hand over many tasks at once (only ones the caller may manage). */
    public function bulk(Request $request): JsonResponse
    {
        $d = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer', 'action' => 'required|in:complete,reassign',
            'assigned_to' => ['required_if:action,reassign', 'nullable', 'integer', Rule::exists('users', 'id')->where('company_id', $this->companyId())->where('is_active', true)]]);
        $n = 0;
        foreach ($this->scoped()->whereIn('id', $d['ids'])->get() as $t) {
            if ($d['action'] === 'complete') {
                if ($t->status !== 'open') { continue; }
                $t->update(['status' => 'done', 'completed_at' => now()]);
                $this->mirror($t, ['status' => 'done', 'completed_at' => $t->completed_at]);
            } else {
                if (!$this->canManage($t)) { continue; }   // only the creator or a monitor can hand a task to someone else
                $t->update(['assigned_to' => $d['assigned_to']]);
                if ($t->synced_task_id) { CrmTask::whereKey($t->synced_task_id)->update(['assigned_to' => $d['assigned_to']]); }
            }
            $n++;
        }
        return response()->json(['message' => $n . ' task(s) ' . ($d['action'] === 'complete' ? 'completed' : 'reassigned') . '.', 'count' => $n]);
    }

    /** The task falls on a day its assignee is on (or has asked for) leave — says so, without blocking it. */
    private function leaveWarning(CrmTask $task): ?string
    {
        if (!$task->due_at || !$task->assigned_to || $task->status === 'done') { return null; }
        try { return app(\App\Modules\Hr\Support\AttendanceService::class)->leaveWarning($this->companyId(), (int) $task->assigned_to, \Illuminate\Support\Carbon::parse($task->due_at)->startOfDay()); } catch (\Throwable) { return null; }
    }

    /** POST /crm/tasks/{id}/toggle — flip open ⇄ done. */
    public function toggle(int $id): JsonResponse
    {
        $task = $this->scoped()->findOrFail($id);
        $done = $task->status !== 'done';
        if (!$done && $task->type === 'todo') { \App\Support\PlanLimits::assertUserCanAdd(auth()->user(), 'todos_per_user', 1, (int) $task->assigned_to ?: (int) auth()->id()); }   // re-opening a finished to-do counts again
        $patch = ['status' => $done ? 'done' : 'open', 'completed_at' => $done ? now() : null];
        $task->update($patch);
        $this->mirror($task, $patch);

        return response()->json(['data' => $task->fresh()->load('contact:id,name,phone', 'assignee:id,name', 'creator:id,name')]);
    }

    public function destroy(int $id): JsonResponse
    {
        $task = $this->scoped()->findOrFail($id);
        abort_unless($this->canManage($task), 403, 'Only the person who assigned this task, or an admin, can delete it.');
        if ($task->synced_task_id) { CrmTask::where('company_id', $this->companyId())->whereKey($task->synced_task_id)->delete(); }
        $task->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** Keep the paired follow-up ⇄ to-do copy in step. */
    private function mirror(CrmTask $task, array $patch): void
    {
        $this->tasks->mirror($task, $patch);
    }

    /** @return list<string> */
    private function with(): array
    {
        return ['contact:id,name,phone', 'assignee:id,name', 'creator:id,name', 'lead:id,contact_id,stage', 'lead.contact:id,name,phone'];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $isUpdate = false): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';

        return $request->validate([
            'title'       => [$req, 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'type'        => ['nullable', Rule::in(CrmTask::TYPES)],
            'priority'    => ['nullable', 'string', 'max:10', Rule::in(array_unique(array_merge(['low', 'medium', 'high'], \App\Modules\Lead\Services\LeadPriorityService::keys($this->companyId()))))],
            'status'      => ['nullable', 'in:open,done,cancelled'],
            'cancel_reason' => ['nullable', 'string', 'max:200'],   // why a task was rejected / cancelled (status = cancelled)
            'due_at'      => [$request->input('type') === 'followup' && $request->filled('lead_id') && !$isUpdate ? 'required' : 'nullable', 'date'],   // a lead follow-up is always for a date
            'contact_id'  => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $this->companyId())],
            'deal_id'     => ['nullable', 'integer', Rule::exists('crm_deals', 'id')->where('company_id', $this->companyId())],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where('company_id', $this->companyId())],
            'lead_id'     => ['nullable', 'integer', Rule::exists('leads', 'id')->where('company_id', $this->companyId())],
            'sync_todo'   => ['nullable', 'boolean'],
        ]);
    }
}
