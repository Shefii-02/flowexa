<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Leads for a team: route by the lead's language (staff list the languages they speak), switch-lead requests a manager approves,
 * and the switch that hands an absent person's leads to others when their leave starts.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $t) { $t->string('language', 30)->nullable()->after('category'); });
        Schema::table('users', function (Blueprint $t) { $t->json('languages')->nullable(); });
        Schema::table('lead_routing_rules', function (Blueprint $t) { $t->string('language', 30)->nullable()->after('category'); });
        if (DB::getDriverName() === 'mysql') {   // the rule type was an ENUM of category | campaign
            DB::statement("ALTER TABLE lead_routing_rules MODIFY match_type ENUM('category','campaign','language') NOT NULL");
        }
        Schema::table('hr_settings', function (Blueprint $t) { $t->boolean('auto_handover_on_leave')->default(false); });

        Schema::create('lead_switch_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('requested_by')->index();
            $t->unsignedBigInteger('to_user_id');
            $t->json('lead_ids');
            $t->unsignedSmallInteger('lead_count');
            $t->string('reason', 500)->nullable();
            $t->string('status', 10)->default('pending');          // pending | approved | rejected | cancelled
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->unsignedSmallInteger('moved_count')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_switch_requests');
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn('auto_handover_on_leave'));
        if (DB::getDriverName() === 'mysql') {
            DB::statement("DELETE FROM lead_routing_rules WHERE match_type = 'language'");
            DB::statement("ALTER TABLE lead_routing_rules MODIFY match_type ENUM('category','campaign') NOT NULL");
        }
        Schema::table('lead_routing_rules', fn (Blueprint $t) => $t->dropColumn('language'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('languages'));
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('language'));
    }
};
