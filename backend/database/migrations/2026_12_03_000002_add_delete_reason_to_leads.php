<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Deleting a lead asks why; the reason and who deleted it show on the Deleted Leads page (and go with a restore).
        Schema::table('leads', function (Blueprint $table) {
            $table->string('delete_reason', 255)->nullable()->after('close_reason');
            $table->unsignedBigInteger('deleted_by')->nullable()->after('delete_reason');
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(['delete_reason', 'deleted_by']));
    }
};
