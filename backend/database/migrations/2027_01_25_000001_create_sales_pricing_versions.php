<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The superadmin's price list (services, add-ons, features, combos). Append-only: every save is a version that can be restored; `data` empty = the built-in price list. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_pricing_versions', function (Blueprint $t) {
            $t->id();
            $t->json('data')->nullable();
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void { Schema::dropIfExists('sales_pricing_versions'); }
};
