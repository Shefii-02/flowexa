<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who added a contact — a salesperson sees the contacts of their own leads plus the ones they added themselves. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('contacts') && !Schema::hasColumn('contacts', 'created_by')) {
            Schema::table('contacts', function (Blueprint $t) { $t->unsignedBigInteger('created_by')->nullable()->index(); });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('contacts', 'created_by')) { Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn('created_by')); }
    }
};
