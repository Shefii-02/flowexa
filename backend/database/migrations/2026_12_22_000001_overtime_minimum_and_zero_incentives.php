<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // overtime shorter than this many minutes is not counted (so the approval queue is not filled with 5-minute entries)
        Schema::table('hr_settings', function (Blueprint $t) { $t->unsignedSmallInteger('overtime_min_minutes')->default(0); });
        // ₹0 incentive rows (no rule / 0% for the item) were being "approved" by payroll — they carry nothing, so drop the ones still open
        DB::table('hr_incentives')->where('amount', '<=', 0)->whereIn('status', ['pending', 'approved'])->whereNull('payroll_item_id')->delete();
    }

    public function down(): void
    {
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn('overtime_min_minutes'));
    }
};
