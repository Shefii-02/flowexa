<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 'company' = HR managers see every employee; 'team' = only themselves and the people they oversee (users.accessible_user_ids)
        Schema::table('roles', function (Blueprint $t) { $t->string('hr_scope', 10)->default('company'); });
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn('hr_scope'));
    }
};
