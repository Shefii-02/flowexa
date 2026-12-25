<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which WhatsApp channel the flow builder sends through: the Cloud API (default) or the Baileys button gateway. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            if (!Schema::hasColumn('companies', 'wa_channel')) {
                $t->string('wa_channel', 20)->default('cloud');          // cloud | baileys
            }
            if (!Schema::hasColumn('companies', 'baileys_session_id')) {
                $t->string('baileys_session_id', 64)->nullable();        // the button-gateway session this company sends from
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->dropColumn(['wa_channel', 'baileys_session_id']);
        });
    }
};
