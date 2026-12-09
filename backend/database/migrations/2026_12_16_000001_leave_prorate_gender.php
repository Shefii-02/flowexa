<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Leave types: pro-rate the first year for mid-year joiners, and restrict a type (maternity / paternity) to one gender. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_leave_types', function (Blueprint $t) {
            $t->boolean('prorate_joiners')->default(true);
            $t->string('eligible_gender', 10)->nullable();   // male | female | null = everyone
        });
    }

    public function down(): void
    {
        Schema::table('hr_leave_types', fn (Blueprint $t) => $t->dropColumn(['prorate_joiners', 'eligible_gender']));
    }
};
