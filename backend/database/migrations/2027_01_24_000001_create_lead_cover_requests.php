<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A temporary assignment that waits for the company owner to approve it (when the company asks for that). The cover itself is only created on approval. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('lead_cover_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('from_user_id')->nullable();     // who holds the lead when it is asked for
            $t->unsignedBigInteger('to_user_id');
            $t->date('ends_on');
            $t->string('reason', 40)->nullable();
            $t->text('notes')->nullable();
            $t->boolean('move_lead')->default(true);
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->string('status', 10)->default('pending');           // pending | approved | rejected
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 1000)->nullable();
            $t->unsignedBigInteger('handover_id')->nullable();      // the cover created on approval
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });
    }

    public function down(): void { Schema::dropIfExists('lead_cover_requests'); }
};
