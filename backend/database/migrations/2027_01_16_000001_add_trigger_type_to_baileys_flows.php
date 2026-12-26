<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A flow starts either on its keywords (default) or on a customer's first message (one such flow per number). */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('baileys_flows', function (Blueprint $t) { $t->string('trigger_type', 10)->default('keyword'); });   // keyword | any
    }

    public function down(): void
    {
        Schema::table('baileys_flows', function (Blueprint $t) { $t->dropColumn('trigger_type'); });
    }
};
