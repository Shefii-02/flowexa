<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A company asking the platform team for a service, combo or add-on from the "Services & Pricing" page. The platform team works them from Service Requests. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('service_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->string('kind', 10)->default('service');          // service | combo | addon
            $t->string('item_id', 60)->nullable();
            $t->string('item_name', 160);
            $t->string('billing', 10)->nullable();               // yearly | monthly
            $t->decimal('quoted_price', 12, 2)->nullable();      // per month, before GST, as the company saw it
            $t->string('phone', 30)->nullable();
            $t->string('preferred_time', 60)->nullable();
            $t->text('message')->nullable();
            $t->string('status', 12)->default('new')->index();   // new | contacted | won | lost
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->text('notes')->nullable();
            $t->timestamp('last_contacted_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('service_requests'); }
};
