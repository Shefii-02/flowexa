<?php

namespace App\Modules\Crm\Services;

use App\Models\CrmTask;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Modules\Hr\Models\HrLeaveRequest;
use App\Modules\Hr\Models\HrStaffProfile;
use Illuminate\Support\Carbon;

/** Turns routine-task templates into the day's crm_tasks (one per assignee, never twice for the same day). */
class RecurringTaskService
{
    /** Does the template fall on this day? */
    public function isDue(TaskTemplate $t, Carbon $day): bool
    {
        if (!$t->is_active) return false;
        if ($t->start_date && $day->lt($t->start_date->copy()->startOfDay())) return false;
        if ($t->end_date && $day->gt($t->end_date->copy()->endOfDay())) return false;

        return match ($t->frequency) {
            'daily' => true,
            'weekly' => in_array($day->dayOfWeek, array_map('intval', (array) $t->weekdays), true),
            // every other week, counted from the start date's week (or the creation week)
            'biweekly' => in_array($day->dayOfWeek, array_map('intval', (array) $t->weekdays), true)
                && ((int) floor(($t->start_date ?? $t->created_at)->copy()->startOfWeek()->diffInDays($day->copy()->startOfWeek()) / 7)) % 2 === 0,
            'monthly' => $day->day === min((int) $t->month_day, $day->daysInMonth),
            'dates', 'once' => in_array($day->toDateString(), (array) $t->dates, true),
            default => false,
        };
    }

    /** Make the tasks for one day; returns how many were created. */
    public function generate(Carbon $day, ?int $companyId = null, ?int $templateId = null): int
    {
        $made = 0;
        TaskTemplate::where('is_active', true)
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->when($templateId, fn ($q) => $q->whereKey($templateId))
            ->cursor()->each(function (TaskTemplate $t) use ($day, &$made) {
                if (!$this->isDue($t, $day)) return;
                $users = User::where('company_id', $t->company_id)->where('is_active', true)->whereIn('id', (array) $t->assignee_ids)->pluck('id');
                $onLeave = $t->skip_on_leave
                    ? HrLeaveRequest::where('company_id', $t->company_id)->where('status', 'approved')->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day)->pluck('user_id')->all() : [];
                foreach ($users as $uid) {
                    if (in_array($uid, $onLeave, true)) continue;
                    if ($t->skip_weekly_off) {
                        $off = HrStaffProfile::where('company_id', $t->company_id)->where('user_id', $uid)->value('weekly_off');
                        if ($off && in_array($day->dayOfWeek, array_map('intval', (array) $off), true)) continue;
                    }
                    $due = $day->copy()->setTimeFromTimeString($t->due_time ?: '18:00:00');
                    $task = CrmTask::firstOrCreate(
                        ['template_id' => $t->id, 'assigned_to' => $uid, 'generated_for' => $day->toDateString()],
                        ['company_id' => $t->company_id, 'created_by' => $t->created_by, 'title' => $t->title, 'description' => $t->description,
                            'type' => 'todo', 'priority' => $t->priority, 'status' => 'open', 'due_at' => $due, 'category' => $t->category]
                    );
                    if ($task->wasRecentlyCreated) $made++;
                }
                $t->forceFill(['last_generated_on' => $day->toDateString()])->save();
            });

        return $made;
    }
}
