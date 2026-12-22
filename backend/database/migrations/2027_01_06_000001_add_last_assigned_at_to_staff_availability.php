<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('staff_availability', 'last_assigned_at')) {
            Schema::table('staff_availability', fn (Blueprint $t) => $t->timestamp('last_assigned_at')->nullable()->after('last_seen_at'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('staff_availability', 'last_assigned_at')) {
            Schema::table('staff_availability', fn (Blueprint $t) => $t->dropColumn('last_assigned_at'));
        }
    }
};
