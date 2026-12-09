<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Overtime on hand-made or corrected attendance days was saved with status "none", so it never reached the approval list and was never paid. Put it in the flow. */
return new class extends Migration {
    public function up(): void
    {
        foreach (DB::table('hr_settings')->get(['company_id', 'overtime_needs_approval']) as $s) {
            DB::table('hr_attendance')->where('company_id', $s->company_id)->where('overtime_minutes', '>', 0)
                ->where(fn ($q) => $q->whereNull('overtime_status')->orWhere('overtime_status', 'none'))
                ->update(['overtime_status' => $s->overtime_needs_approval ? 'pending' : 'approved']);
        }
    }

    public function down(): void {}
};
