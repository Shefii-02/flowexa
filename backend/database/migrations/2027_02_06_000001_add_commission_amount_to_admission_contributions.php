<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('admission_contributions') || Schema::hasColumn('admission_contributions', 'commission_amount')) { return; }
        Schema::table('admission_contributions', function (Blueprint $t) {
            $t->decimal('commission_amount', 12, 2)->nullable()->after('commission_percent');   // set by hand when the split is approved; empty = worked out from the plan
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('admission_contributions', 'commission_amount')) { Schema::table('admission_contributions', fn (Blueprint $t) => $t->dropColumn('commission_amount')); }
    }
};
