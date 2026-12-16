<?php

namespace App\Modules\Crm\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\CrmTask;

/** Shared by the task tools: the module and the shape of a task. Calendar permissions map to the same "tasks" module. */
abstract class TaskTool extends TeamzoTool
{
    protected ?string $module = 'tasks';

    protected function shape(CrmTask $t): array
    {
        return [
            'id'           => $t->id,
            'title'        => $t->title,
            'description'  => $t->description,
            'type'         => $t->type,
            'priority'     => $t->priority,
            'status'       => $t->status,
            'due_at'       => $t->due_at?->toIso8601String(),
            'completed_at' => $t->completed_at?->toIso8601String(),
            'assigned_to'  => $t->assignee ? ['id' => $t->assignee->id, 'name' => $t->assignee->name] : ($t->assigned_to ? ['id' => (int) $t->assigned_to, 'name' => null] : null),
            'lead_id'      => $t->lead_id,
            'contact_id'   => $t->contact_id,
            'deal_id'      => $t->deal_id,
            'url'          => $this->portalUrl('/tasks'),
        ];
    }
}
