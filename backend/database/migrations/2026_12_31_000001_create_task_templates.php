<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Routine tasks: a template says what, for whom and how often; the daily generator turns it into a crm_tasks row for each due day. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('task_templates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('title', 200);
            $t->text('description')->nullable();
            $t->string('category', 40)->nullable();            // hr | attendance | reports | accounts | … (free text, used to group the HR task report)
            $t->string('priority', 10)->default('medium');
            $t->json('assignee_ids');                          // staff who each get their own task
            $t->string('frequency', 12)->default('daily');     // daily | weekly | biweekly | monthly | dates | once
            $t->json('weekdays')->nullable();                  // 0 (Sun) … 6 (Sat) for weekly / biweekly
            $t->unsignedTinyInteger('month_day')->nullable();  // 1-31 for monthly (31 = last day when the month is shorter)
            $t->json('dates')->nullable();                     // ['2027-01-05', …] for "selected dates" and the one date for "once"
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->time('due_time')->nullable();                  // default end of the day
            $t->boolean('skip_weekly_off')->default(true);
            $t->boolean('skip_on_leave')->default(true);
            $t->boolean('is_active')->default(true);
            $t->date('last_generated_on')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::table('crm_tasks', function (Blueprint $t) {
            $t->unsignedBigInteger('template_id')->nullable()->index();
            $t->date('generated_for')->nullable();
            $t->string('category', 40)->nullable();
            $t->unique(['template_id', 'assigned_to', 'generated_for'], 'crm_tasks_template_day_unique');   // a day's routine task is only ever made once per person
        });
    }

    public function down(): void
    {
        Schema::table('crm_tasks', function (Blueprint $t) {
            $t->dropUnique('crm_tasks_template_day_unique');
            $t->dropColumn(['template_id', 'generated_for', 'category']);
        });
        Schema::dropIfExists('task_templates');
    }
};
