<?php

namespace App\Modules\Calendar\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\CalendarEvent;
use App\Models\User;

/**
 * Shared by the calendar tools. The portal's calendar-events routes sit under the Tasks module (calendar.* permissions map to it) and
 * need no permission of their own; what a person may see or book for others is decided by calendar.view_all / calendar.manage_all.
 */
abstract class CalendarTool extends TeamzoTool
{
    protected ?string $module = 'tasks';

    protected function canViewAll(User $u): bool
    {
        return $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('calendar.view_all');
    }

    protected function canManageAll(User $u): bool
    {
        return $u->isOwner() || $u->isSuperAdmin() || $u->hasPermission('calendar.manage_all');
    }

    protected function shape(CalendarEvent $e): array
    {
        return [
            'id'          => $e->id,
            'title'       => $e->title,
            'description' => $e->description,
            'type'        => $e->type,
            'status'      => $e->status,
            'start'       => $e->starts_at?->toIso8601String(),
            'end'         => $e->ends_at?->toIso8601String(),
            'location'    => $e->location,
            'assigned_to' => $e->assignee ? ['id' => $e->assignee->id, 'name' => $e->assignee->name] : ($e->assigned_to ? ['id' => (int) $e->assigned_to, 'name' => null] : null),
            'lead_id'     => $e->lead_id,
            'contact_id'  => $e->contact_id,
            'url'         => $this->portalUrl('/tasks/calendar'),
        ];
    }
}
