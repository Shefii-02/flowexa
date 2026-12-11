<?php

namespace App\Console\Commands;

use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\User;
use App\Services\StaffPush;
use Illuminate\Console\Command;

/** At the start of the working day: each person who has something on their plate gets one push — follow-ups due, overdue, new leads waiting. */
class SendDayStartReminders extends Command
{
    protected $signature = 'reports:morning';
    protected $description = 'Day-start push: today\'s follow-ups, overdue items and new leads, per staff member';

    public function handle(): int
    {
        $n = 0;
        foreach (User::where('is_active', true)->whereNotNull('company_id')->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->cursor() as $u) {
            try {
                $tasks = fn () => CrmTask::where('company_id', $u->company_id)->where('assigned_to', $u->id)->where('status', 'open');
                $today = (int) $tasks()->whereBetween('due_at', [today(), today()->endOfDay()])->count();
                $overdue = (int) $tasks()->where('due_at', '<', today())->count();
                $new = (int) Lead::where('company_id', $u->company_id)->where('assigned_to', $u->id)->where('stage', 'new')->count();
                if ($today + $overdue + $new === 0) { continue; }
                $bits = array_filter([$today ? "{$today} due today" : null, $overdue ? "{$overdue} overdue" : null, $new ? "{$new} new lead" . ($new === 1 ? '' : 's') . ' waiting' : null]);
                StaffPush::toStaff((int) $u->id, 'day_start', 'day_start', '☀️ Good morning, ' . explode(' ', trim($u->name))[0], implode(' · ', $bits) . ' — open My Day to start.', ['action' => 'open_my_day']);
                $n++;
            } catch (\Throwable $e) { \Log::warning('Day-start push failed: ' . $e->getMessage(), ['user' => $u->id]); }
        }
        $this->info("Sent {$n} day-start push(es).");
        return self::SUCCESS;
    }
}
