<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A reviewer can reject a converted / closed lead: it goes back to the stage it came from, and these remember who / when / why
        // (shown highlighted on the verification page and to the lead's owner) until the lead is approved.
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('verification_rejected_at')->nullable()->after('verified_by');
            $table->unsignedBigInteger('verification_rejected_by')->nullable()->after('verification_rejected_at');
            $table->string('verification_reject_reason', 255)->nullable()->after('verification_rejected_by');
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(['verification_rejected_at', 'verification_rejected_by', 'verification_reject_reason']));
    }
};
