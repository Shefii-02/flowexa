<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The final allocation of an admission's credit. Rows are never updated or deleted; an override is a new version with a reason. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('admission_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('policy_id')->nullable();
            $t->unsignedInteger('policy_version')->nullable();
            $t->json('shares');                                  // the role percentages used
            $t->string('follow_up_rule', 20);
            $t->string('override_reason', 255)->nullable();
            $t->unsignedBigInteger('split_id')->nullable();       // the approved split request this allocation came from
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['lead_id', 'version']);
        });
        Schema::create('admission_contributions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('snapshot_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('role', 12);
            $t->decimal('share_percent', 6, 3);
            $t->decimal('target_percent', 6, 3)->nullable();       // an approved split gives each of the three its own percentage; empty = share_percent
            $t->decimal('points_percent', 6, 3)->nullable();
            $t->decimal('commission_percent', 6, 3)->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void { Schema::dropIfExists('admission_contributions'); Schema::dropIfExists('admission_snapshots'); }
};
