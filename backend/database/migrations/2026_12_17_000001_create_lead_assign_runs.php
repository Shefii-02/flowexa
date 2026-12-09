<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per auto-assign run (the button, "Run now" or the scheduled sweep): how many were placed / left, and why — the skip-reason report. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('lead_assign_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('source', 12);                      // button | run_now | schedule
            $t->string('strategy', 20)->nullable();
            $t->unsignedInteger('assigned')->default(0);
            $t->unsignedInteger('skipped')->default(0);
            $t->json('reasons')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void { Schema::dropIfExists('lead_assign_runs'); }
};
