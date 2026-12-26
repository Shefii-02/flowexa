<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An admission with several contributors waits for the company admin to split target credit, points and commission. Decisions are appended, never edited. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('admission_splits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->string('status', 10)->default('pending');          // pending | approved | rejected
            $t->json('proposed');                                  // [{user_id, role, target, points, commission}] the system suggested
            $t->unsignedBigInteger('snapshot_id')->nullable();     // the allocation saved on approval
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 1000)->nullable();
            $t->timestamps();
        });
        Schema::create('admission_split_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('split_id')->index();
            $t->string('event', 12);                               // requested | approved | rejected
            $t->unsignedBigInteger('by')->nullable();
            $t->string('note', 1000)->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void { Schema::dropIfExists('admission_split_events'); Schema::dropIfExists('admission_splits'); }
};
