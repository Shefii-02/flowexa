<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Who holds which part of a lead: original owner, follow-up staff, admission closer, payment receiver — each may have several people. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('lead_roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('role', 12);                       // owner | follow_up | closer | receiver
            $t->boolean('is_primary')->default(false);
            $t->unsignedBigInteger('added_by')->nullable();
            $t->string('reason', 255)->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->unsignedBigInteger('ended_by')->nullable();
            $t->timestamps();
            $t->index(['lead_id', 'role', 'ended_at']);
        });

        $now = now();
        foreach (DB::table('leads')->whereNotNull('original_owner_id')->get(['id', 'company_id', 'original_owner_id']) as $l) {
            DB::table('lead_roles')->insert(['company_id' => $l->company_id, 'lead_id' => $l->id, 'user_id' => $l->original_owner_id, 'role' => 'owner', 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (DB::table('leads')->whereNotNull('assigned_to')->get(['id', 'company_id', 'assigned_to']) as $l) {
            DB::table('lead_roles')->insert(['company_id' => $l->company_id, 'lead_id' => $l->id, 'user_id' => $l->assigned_to, 'role' => 'follow_up', 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void { Schema::dropIfExists('lead_roles'); }
};
