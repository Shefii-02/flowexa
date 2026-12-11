<?php

namespace App\Console\Commands;

use App\Models\CrmTask;
use App\Services\StaffPush;
use Illuminate\Console\Command;

/** A push 10 minutes before a follow-up / call / scheduled task is due (only ones that have a time of day; each is reminded once). */
class SendTaskReminders extends Command
{
    protected $signature = 'tasks:remind';
    protected $description = 'Push a reminder for follow-ups and tasks due in about 10 minutes';

    public function handle(): int
    {
        $n = 0;
        CrmTask::where('status', 'open')->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->whereNull('reminder_sent_at')->whereNotNull('assigned_to')->where('type', '!=', 'todo')
            ->whereBetween('due_at', [now()->addMinutes(1), now()->addMinutes(11)])->with('lead.contact:id,name,phone')->limit(500)->get()
            ->each(function (CrmTask $t) use (&$n) {
                if ($t->due_at->format('H:i') === '00:00') { return; }   // a date with no time of day has nothing to remind about
                $who = $t->lead?->contact?->name ?: ($t->lead?->contact?->phone ?: null);
                StaffPush::toStaff((int) $t->assigned_to, 'task_reminders', 'task_reminder', $t->type === 'followup' ? '🔁 Follow-up in 10 minutes' : '⏰ Due in 10 minutes',
                    ($who ? "{$who} — " : '') . $t->title . ' · ' . $t->due_at->format('h:i A'), ['action' => $t->lead_id ? 'open_lead' : 'open_tasks', 'lead_id' => (string) ($t->lead_id ?? ''), 'task_id' => (string) $t->id]);
                $t->forceFill(['reminder_sent_at' => now()])->saveQuietly();
                $n++;
            });
        $this->info("Reminded {$n} task(s).");
        return self::SUCCESS;
    }
}
