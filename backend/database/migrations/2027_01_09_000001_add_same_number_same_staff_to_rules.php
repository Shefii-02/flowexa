<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            if (!Schema::hasColumn('lead_assignment_rules', 'same_number_same_staff')) {
                $t->boolean('same_number_same_staff')->default(false);   // a number that comes again goes to the staff it was already shared with (off = normal assignment)
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_assignment_rules', function (Blueprint $t) {
            $t->dropColumn('same_number_same_staff');
        });
    }
};
