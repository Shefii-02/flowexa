<?php

namespace App\Console\Commands;

use App\Modules\Crm\Services\RecurringTaskService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Creates today's routine tasks from the templates. Safe to run often: a task is made once per template, person and day. */
class GenerateRecurringTasks extends Command
{
    protected $signature = 'tasks:generate-recurring {--date=} {--company=}';
    protected $description = 'Create the day\'s routine tasks from the task templates';

    public function handle(RecurringTaskService $svc): int
    {
        $day = $this->option('date') ? Carbon::parse($this->option('date'))->startOfDay() : today();
        $this->info('Created ' . $svc->generate($day, $this->option('company') ? (int) $this->option('company') : null) . ' routine tasks.');

        return self::SUCCESS;
    }
}
