<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('lead_attend_rules')) { return; }
        Schema::create('lead_attend_rules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            $t->json('rules');               // new_leads / transferred_leads / missed_leads, each with its own switch, time and action
            $t->timestamp('last_run_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('lead_attend_rules'); }
};
