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

        // every lead already has an owner of record and a follow-up holder: copied in two set-based inserts (no row-by-row loop on a big table)
        $now = now();
        foreach ([['owner', 'original_owner_id'], ['follow_up', 'assigned_to']] as [$role, $col]) {
            DB::table('lead_roles')->insertUsing(['company_id', 'lead_id', 'user_id', 'role', 'is_primary', 'created_at', 'updated_at'],
                DB::table('leads')->whereNotNull($col)->select(['company_id', 'id', $col, DB::raw("'{$role}'"), DB::raw('1'), DB::raw("'{$now}'"), DB::raw("'{$now}'")]));
        }
    }

    public function down(): void { Schema::dropIfExists('lead_roles'); }
};
