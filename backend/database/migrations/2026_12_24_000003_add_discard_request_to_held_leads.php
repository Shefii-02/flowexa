<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('held_leads', function (Blueprint $t) {
            if (!Schema::hasColumn('held_leads', 'discard_requested_at')) { $t->timestamp('discard_requested_at')->nullable(); }
            if (!Schema::hasColumn('held_leads', 'discard_requested_by')) { $t->unsignedBigInteger('discard_requested_by')->nullable(); }
        });
    }

    public function down(): void
    {
        Schema::table('held_leads', function (Blueprint $t) { $t->dropColumn(['discard_requested_at', 'discard_requested_by']); });
    }
};
