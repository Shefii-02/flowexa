<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-staff weightage for lead routing: 1 = a normal share, 2 = twice the leads of a weight-1 colleague … (1–10). */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'lead_weight')) {
            Schema::table('users', function (Blueprint $t) { $t->unsignedTinyInteger('lead_weight')->default(1)->after('max_leads'); });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'lead_weight')) {
            Schema::table('users', function (Blueprint $t) { $t->dropColumn('lead_weight'); });
        }
    }
};
