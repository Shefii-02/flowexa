<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A sale whose incentive was held back until its admission is approved. Only these get an incentive when the approval comes (never an instalment sale, a ₹0 one, or one HR removed). */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('listing_sales', function (Blueprint $t) { $t->boolean('incentive_deferred')->default(false); });
    }

    public function down(): void
    {
        Schema::table('listing_sales', function (Blueprint $t) { $t->dropColumn('incentive_deferred'); });
    }
};
