<?php

namespace App\Modules\Lead\Mcp\Tools;

use App\Mcp\Concerns\TranslatesModuleErrors;
use App\Mcp\TeamzoTool;
use App\Models\Lead;
use App\Models\User;

/** Shared by the lead tools: the module, the "see everyone's leads" rule and the shape of a lead. */
abstract class LeadTool extends TeamzoTool
{
    use TranslatesModuleErrors;

    protected ?string $module = 'leads';

    /** The same rule the portal's LeadController uses. */
    protected function viewAll(User $user): bool
    {
        return $user->hasPermission('leads.view_all');
    }

    protected function shape(Lead $l): array
    {
        return [
            'id'          => $l->id,
            'name'        => $l->contact?->name,
            'phone'       => $l->contact?->phone,
            'stage'       => $l->stage,
            'priority'    => $l->priority,
            'assigned_to' => $l->assignedTo ? ['id' => $l->assignedTo->id, 'name' => $l->assignedTo->name] : null,
            'source'      => $l->source,
            'created_at'  => $l->created_at?->toIso8601String(),
            'url'         => $this->portalUrl("/crm/leads/{$l->id}"),
        ];
    }
}
