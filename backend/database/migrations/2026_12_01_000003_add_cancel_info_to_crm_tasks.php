<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A lead has one live follow-up: adding a new one cancels the old one, and the old one remembers why / by which.
        Schema::table('crm_tasks', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            $table->string('cancel_reason', 200)->nullable()->after('cancelled_at');
            $table->unsignedBigInteger('replaced_by_id')->nullable()->after('cancel_reason');
        });
    }

    public function down(): void
    {
        Schema::table('crm_tasks', fn (Blueprint $table) => $table->dropColumn(['cancelled_at', 'cancel_reason', 'replaced_by_id']));
    }
};
