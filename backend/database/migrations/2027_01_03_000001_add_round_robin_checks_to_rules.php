<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            if (!Schema::hasColumn('lead_assignment_rules', 'rr_check_available')) {
                $t->boolean('rr_check_available')->default(true);   // Simple round robin: only people who are available / online
                $t->boolean('rr_check_load')->default(true);        // … least-loaded first (fewest leads today, per staff weightage)
                $t->boolean('rr_check_idle')->default(true);        // … then the one idle longest
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            $t->dropColumn(['rr_check_available', 'rr_check_load', 'rr_check_idle']);
        });
    }
};
