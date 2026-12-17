<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            if (!Schema::hasColumn('lead_assignment_rules', 'use_staff_weightage')) {
                $t->boolean('use_staff_weightage')->default(true);   // "Rules for everyone": staff weightage (1-10) counts in both methods
                $t->boolean('skip_absent_staff')->default(true);     // "Rules for everyone": skip people who are on leave / not clocked in (when HR auto-availability is on)
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            $t->dropColumn(['use_staff_weightage', 'skip_absent_staff']);
        });
    }
};
