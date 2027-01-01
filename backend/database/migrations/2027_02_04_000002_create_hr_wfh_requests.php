<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // One request = several chosen dates, decided together.
        Schema::create('hr_wfh_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status', 12)->default('pending');        // pending | approved | rejected | cancelled
            $t->string('reason', 500)->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
            $t->index(['company_id', 'user_id']);
        });

        // The chosen days. `status` mirrors the request so a day can be looked up (is this an approved home day?) without a join.
        Schema::create('hr_wfh_dates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->date('date');
            $t->string('status', 12)->default('pending');
            $t->timestamps();
            $t->index(['company_id', 'user_id', 'date']);
            $t->index('request_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_wfh_dates');
        Schema::dropIfExists('hr_wfh_requests');
    }
};
