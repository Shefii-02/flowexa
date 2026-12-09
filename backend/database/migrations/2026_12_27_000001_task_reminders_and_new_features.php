<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Reminders for tasks, the end-of-day report, field visits, quick WhatsApp messages and lead voice notes. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('crm_tasks', function (Blueprint $t) { $t->timestamp('reminder_sent_at')->nullable(); });

        Schema::create('daily_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->date('report_date');
            $t->json('stats')->nullable();                 // calls, connected, follow-ups done, new leads, conversions, sales — worked out when it is sent
            $t->text('note')->nullable();                  // the person's own summary / blockers
            $t->boolean('auto')->default(false);           // true = sent by the system because the person did not
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'report_date']);
        });

        Schema::create('lead_visits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->decimal('lat', 10, 7);
            $t->decimal('lng', 10, 7);
            $t->unsignedInteger('accuracy_m')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamp('visited_at')->useCurrent();
            $t->timestamps();
        });

        Schema::create('quick_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('title', 80);
            $t->text('body');                              // may use {name} {staff} {company}
            $t->unsignedSmallInteger('sort')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_messages');
        Schema::dropIfExists('lead_visits');
        Schema::dropIfExists('daily_reports');
        Schema::table('crm_tasks', fn (Blueprint $t) => $t->dropColumn('reminder_sent_at'));
    }
};
