<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sales_tracker_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->unique();
            $t->boolean('google_sync')->default(false);
            $t->timestamps();
        });

        // The column format an admin builds (preset columns + industry extras + custom fields).
        Schema::create('sales_tracker_templates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('name', 120);
            $t->json('columns');
            $t->string('industry', 40)->nullable();
            $t->boolean('is_default')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        // One sheet per company per month. `columns` is a snapshot of the template at creation, so old months keep their layout.
        Schema::create('sales_tracker_sheets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->char('month', 7);
            $t->unsignedBigInteger('template_id')->nullable();
            $t->json('columns');
            $t->string('google_spreadsheet_id', 120)->nullable();
            $t->string('google_url', 400)->nullable();
            $t->string('sync_state', 20)->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'month']);
        });

        Schema::create('sales_tracker_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sheet_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();      // the employee the row belongs to (null until a lead is assigned)
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->string('origin', 10)->default('manual');                 // lead | manual
            $t->json('data');                                            // cells keyed by column key
            $t->string('status', 40)->default('Lead');                   // Lead | Converted | Lost | Converted in <Mon YYYY>
            $t->string('dup_hash', 64)->nullable()->index();
            $t->unsignedBigInteger('duplicate_of')->nullable();
            $t->string('verification', 12)->default('pending');          // pending | verified | rejected
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->string('verification_note', 255)->nullable();
            $t->unsignedInteger('google_row')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();             // who typed it / added it for someone — never allowed to verify it
            $t->json('synced')->nullable();                               // what the lead last wrote into each cell, so a cell a person changed is left alone
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['sheet_id', 'lead_id', 'origin']);                // one row per lead per sheet (manual rows have no lead, so they are unlimited)
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_tracker_entries');
        Schema::dropIfExists('sales_tracker_sheets');
        Schema::dropIfExists('sales_tracker_templates');
        Schema::dropIfExists('sales_tracker_settings');
    }
};
