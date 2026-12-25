<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Flow Chat Button with several numbers: each flow / survey / conversation / log row belongs to one number. */
return new class extends Migration {
    private const NUMBERED = ['baileys_flows', 'baileys_surveys', 'baileys_flow_sessions', 'baileys_survey_responses', 'baileys_activity_logs'];

    public function up(): void
    {
        Schema::create('baileys_numbers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('label', 100);
            $t->string('phone', 20)->nullable();
            $t->string('session_id', 64)->unique();             // the button-gateway session, e.g. c3n12
            $t->timestamps();
            $t->unique(['company_id', 'phone']);                 // one WhatsApp account once per company (several unknown phones are fine)
        });

        foreach (self::NUMBERED as $table) {
            Schema::table($table, function (Blueprint $t) { $t->unsignedBigInteger('number_id')->nullable()->index(); });
        }

        Schema::create('baileys_webhook_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable()->index();
            $t->unsignedBigInteger('number_id')->nullable()->index();
            $t->string('session', 64)->nullable();
            $t->string('type', 20);                             // reply | text | status
            $t->string('chat_id', 100)->nullable();
            $t->string('outcome', 20);                          // handled | ignored | failed
            $t->string('detail', 500)->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['number_id', 'id']);
        });

        Schema::table('companies', function (Blueprint $t) {
            if (!Schema::hasColumn('companies', 'baileys_number_limit')) { $t->unsignedInteger('baileys_number_limit')->nullable(); }   // null = 3
        });

        $this->backfill();
    }

    /** A company that already linked a number gets it as "Main number", and everything it built so far is attached to it. Safe to repeat. */
    public function backfill(): void
    {
        $companies = DB::table('companies')->whereNotNull('baileys_session_id')->where('baileys_session_id', '!=', '')->get(['id', 'baileys_session_id']);
        foreach ($companies as $c) {
            $number = DB::table('baileys_numbers')->where('session_id', $c->baileys_session_id)->first();
            $id = $number?->id ?? DB::table('baileys_numbers')->insertGetId([
                'company_id' => $c->id, 'label' => 'Main number', 'session_id' => $c->baileys_session_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (self::NUMBERED as $table) {
                DB::table($table)->where('company_id', $c->id)->whereNull('number_id')->update(['number_id' => $id]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('baileys_webhook_logs');
        foreach (self::NUMBERED as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) { $t->dropIndex("{$table}_number_id_index"); });
            Schema::table($table, function (Blueprint $t) { $t->dropColumn('number_id'); });
        }
        Schema::dropIfExists('baileys_numbers');
        Schema::table('companies', function (Blueprint $t) { if (Schema::hasColumn('companies', 'baileys_number_limit')) { $t->dropColumn('baileys_number_limit'); } });
    }
};
