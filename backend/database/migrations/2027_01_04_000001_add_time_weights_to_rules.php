<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            if (!Schema::hasColumn('lead_assignment_rules', 'weight_response')) {
                $t->unsignedTinyInteger('weight_response')->default(0);   // Weighted algorithm: reply speed (0 = not considered)
                $t->unsignedTinyInteger('weight_idle')->default(0);       // Weighted algorithm: time since the person last got a lead (0 = not considered)
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            $t->dropColumn(['weight_response', 'weight_idle']);
        });
    }
};
