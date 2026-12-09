<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the person paying installments is called in this business (Customer, Client, Student, Patient …) — shown as the column heading. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('installment_settings', function (Blueprint $t) { $t->string('party_term', 20)->default('Customer'); });
    }

    public function down(): void
    {
        Schema::table('installment_settings', fn (Blueprint $t) => $t->dropColumn('party_term'));
    }
};
