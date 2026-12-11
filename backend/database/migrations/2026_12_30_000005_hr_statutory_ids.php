<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_staff_profiles', function (Blueprint $t) {
            $t->string('uan', 20)->nullable();            // Universal Account Number — the PF ECR file is keyed on it
            $t->string('esi_ip_number', 20)->nullable();  // ESI insurance number — the ESI monthly upload is keyed on it
        });
    }

    public function down(): void
    {
        Schema::table('hr_staff_profiles', fn (Blueprint $t) => $t->dropColumn(['uan', 'esi_ip_number']));
    }
};
