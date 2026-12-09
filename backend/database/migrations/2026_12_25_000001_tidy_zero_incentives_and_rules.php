<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // ₹0 incentive rows carry nothing — including the ones payroll already "approved" and linked to a pay line (unlinked first, then removed).
        // Rows that were paid out are history and stay.
        $ids = DB::table('hr_incentives')->where('amount', '<=', 0)->where('status', '!=', 'paid')->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('hr_incentives')->whereIn('id', $ids)->update(['payroll_item_id' => null]);
            DB::table('hr_incentives')->whereIn('id', $ids)->delete();
        }
        // an incentive rule that pays nothing (a fixed rule saved with ₹0, a % rule at 0%) is switched off — edit its amount and enable it again
        DB::table('hr_incentive_rules')->where('is_active', true)->where(fn ($q) => $q->where(fn ($w) => $w->where('kind', 'fixed')->where('fixed_amount', '<=', 0))
            ->orWhere(fn ($w) => $w->where('kind', '!=', 'fixed')->where('percent', '<=', 0)))->update(['is_active' => false]);
    }

    public function down(): void {}
};
