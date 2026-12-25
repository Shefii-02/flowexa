<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Flow Chat Button: flows, surveys and an activity log that run on the Baileys button gateway, separate from the Cloud flow builder. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('baileys_flows', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('name');
            $t->json('trigger_keywords')->nullable();
            $t->string('status', 20)->default('draft');          // draft | active
            $t->timestamps();
        });

        Schema::create('baileys_nodes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('flow_id')->index();
            $t->unsignedBigInteger('parent_id')->nullable()->index();
            $t->string('type', 20);                              // text | button | list | media | delay | capture
            $t->string('title')->nullable();                     // the label the parent shows for this option
            $t->text('message')->nullable();
            $t->string('reply_id', 100)->nullable();
            $t->string('media_type', 20)->nullable();            // image | video | document
            $t->string('media_url', 1000)->nullable();
            $t->unsignedInteger('delay_seconds')->nullable();
            $t->string('capture_key', 60)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
        });

        Schema::create('baileys_flow_sessions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('flow_id');
            $t->string('chat_id', 100);
            $t->unsignedBigInteger('node_id')->nullable();
            $t->json('vars')->nullable();
            $t->string('state', 20)->default('waiting');         // waiting | done
            $t->string('last_message_id', 100)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'chat_id', 'state']);
        });

        Schema::create('baileys_surveys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('name');
            $t->json('trigger_keywords')->nullable();
            $t->text('thank_you')->nullable();
            $t->string('status', 20)->default('draft');
            $t->timestamps();
        });

        Schema::create('baileys_survey_questions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('survey_id')->index();
            $t->string('key', 60);
            $t->text('text');
            $t->string('type', 20)->default('text');             // text | number | choice
            $t->json('options')->nullable();
            $t->boolean('required')->default(true);
            $t->unsignedInteger('sort_order')->default(0);
        });

        Schema::create('baileys_survey_responses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('survey_id')->index();
            $t->string('chat_id', 100);
            $t->string('phone', 40)->nullable();
            $t->string('state', 20)->default('waiting');         // waiting | done
            $t->unsignedBigInteger('current_question_id')->nullable();
            $t->string('last_message_id', 100)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'chat_id', 'state']);
        });

        Schema::create('baileys_survey_answers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('response_id')->index();
            $t->unsignedBigInteger('question_id');
            $t->text('value')->nullable();
            $t->timestamps();
        });

        Schema::create('baileys_activity_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('type', 40)->index();
            $t->string('summary', 500);
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::table('companies', function (Blueprint $t) {
            if (!Schema::hasColumn('companies', 'baileys_node_limit')) {
                $t->unsignedInteger('baileys_node_limit')->nullable();   // per-flow node cap override; null = 30
            }
        });
    }

    public function down(): void
    {
        foreach (['baileys_activity_logs', 'baileys_survey_answers', 'baileys_survey_responses', 'baileys_survey_questions',
                  'baileys_surveys', 'baileys_flow_sessions', 'baileys_nodes', 'baileys_flows'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('companies', function (Blueprint $t) {
            if (Schema::hasColumn('companies', 'baileys_node_limit')) { $t->dropColumn('baileys_node_limit'); }
        });
    }
};
