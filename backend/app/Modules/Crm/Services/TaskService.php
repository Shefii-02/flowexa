<?php

namespace App\Modules\Crm\Services;

use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\Services\LeadFollowUpService;
use App\Support\PlanLimits;
use Illuminate\Support\Facades\DB;

/** Task rules shared by the portal's TaskController and the MCP task tools: who sees which task, creating one, finishing one. */
class TaskService
{
    /** Admin / owner / team lead (the "parent" staff) monitor every task in the company. */
    public function isMonitor(User $u): bool
    {
        return $u->isSuperAdmin() || $u->isOwner() || in_array($u->role?->name, ['admin', 'team_lead'], true)
            || in_array('company_admin', $u->accessSectionKeys(), true);   // a custom-named role that holds the Company Admin section is an admin too
    }

    /** Company tasks; everyone else only sees tasks assigned to them or created by them. */
    public function scopedFor(User $u)
    {
        return CrmTask::where('company_id', (int) $u->company_id)
            ->when(!$this->isMonitor($u), fn ($q) => $q->where(fn ($w) => $w->where('assigned_to', $u->id)->orWhere('created_by', $u->id)));
    }

    /**
     * Create a task for `$actor`'s company (`$data` already validated; `sync_todo` is read from it). Applies the plan cap on open to-do
     * items per person (throws the portal's HttpResponseException 403) and, for a lead follow-up, cancels the lead's earlier open ones.
     *
     * @return array{0: CrmTask, 1: array} the task and the cancelled follow-ups
     */
    public function create(User $actor, array $data): array
    {
        $companyId = (int) $actor->company_id;
        $sync = (bool) ($data['sync_todo'] ?? false);
        unset($data['sync_todo']);
        $data['company_id'] = $companyId;
        $data['created_by'] = $actor->id;
        $data['assigned_to'] = $data['assigned_to'] ?? $actor->id;   // nobody picked (or the person can't see the staff list): it is theirs

        // a lead-based follow-up carries the lead's contact so it shows who to call
        if (!empty($data['lead_id']) && empty($data['contact_id'])) {
            $data['contact_id'] = Lead::where('company_id', $companyId)->whereKey($data['lead_id'])->value('contact_id');
        }

        // plan cap on open to-do items per person (a "also add to my to-do list" copy counts too)
        $isTodo = ($data['type'] ?? null) === 'todo';
        $wantsTodoFor = fn () => (int) ($data['assigned_to'] ?? $actor->id);
        if ($isTodo && ($data['status'] ?? 'open') === 'open') { PlanLimits::assertUserCanAdd($actor, 'todos_per_user', 1, $wantsTodoFor()); }
        if ($sync && ($data['type'] ?? null) === 'followup') { PlanLimits::assertUserCanAdd($actor, 'todos_per_user', 1, $wantsTodoFor()); }

        // a lead has ONE live follow-up: the new one replaces (cancels) the earlier open one(s), and the answer says which were cancelled
        $cancelled = [];
        $isLeadFollowup = ($data['type'] ?? null) === 'followup' && !empty($data['lead_id']);

        $task = DB::transaction(function () use ($data, $sync, $isLeadFollowup, $actor, &$cancelled) {
            $task = CrmTask::create($data);
            if ($isLeadFollowup) { $cancelled = LeadFollowUpService::cancelOthers($task); }
            // booking a follow-up on a New / Contacted lead moves it to Follow-up on the pipeline (same rule as "Next follow-up" on a logged call)
            if ($isLeadFollowup) {
                $lead = Lead::where('company_id', $task->company_id)->whereKey($task->lead_id)->first();
                if ($lead && in_array($lead->stage, ['new', 'contacted'], true)) {
                    app(\App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface::class)->update($lead, new \App\Modules\Lead\DTOs\UpdateLeadDTO(stage: 'follow_up'));
                }
            }
            // "Also add to my to-do list": a linked to-do copy for whoever owns the follow-up; completing either completes both
            if ($sync && ($data['type'] ?? null) === 'followup') {
                $todo = CrmTask::create(array_merge($data, [
                    'type' => 'todo', 'assigned_to' => $data['assigned_to'] ?? $actor->id, 'synced_task_id' => $task->id,
                ]));
                $task->update(['synced_task_id' => $todo->id]);
            }
            return $task;
        });

        return [$task, $cancelled];
    }

    /** Mark an open task done (a finished or cancelled one is left alone) and its paired to-do / follow-up copy with it. */
    public function complete(CrmTask $task): CrmTask
    {
        if ($task->status === 'open') {
            $task->update(['status' => 'done', 'completed_at' => now()]);
            $this->mirror($task, ['status' => 'done', 'completed_at' => $task->completed_at]);
        }

        return $task;
    }

    /** Keep the paired follow-up ⇄ to-do copy in step. */
    public function mirror(CrmTask $task, array $patch): void
    {
        if ($task->synced_task_id && $patch) {
            CrmTask::where('company_id', $task->company_id)->whereKey($task->synced_task_id)->update($patch);
        }
    }
}
