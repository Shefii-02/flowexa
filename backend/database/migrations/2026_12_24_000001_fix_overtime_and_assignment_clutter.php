<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // overtime can never be longer than the time worked (it used to be counted from the shift end even for someone who clocked in after it)
        DB::table('hr_attendance')->whereNotNull('clock_out_at')->where('worked_minutes', '>', 0)->whereColumn('overtime_minutes', '>', 'worked_minutes')
            ->update(['overtime_minutes' => DB::raw('worked_minutes')]);
        // a company minimum for overtime also applies to what is already waiting
        foreach (DB::table('hr_settings')->where('overtime_min_minutes', '>', 0)->get(['company_id', 'overtime_min_minutes']) as $s) {
            DB::table('hr_attendance')->where('company_id', $s->company_id)->where('overtime_status', 'pending')->where('overtime_minutes', '<', $s->overtime_min_minutes)->update(['overtime_status' => 'none']);
        }
        // the "dropped" rows left by every failed re-routing attempt (they only clutter the Assignment Queue — nothing refers to them)
        DB::table('lead_assignments')->where('status', 'dropped')->whereNull('staff_id')
            ->where(fn ($q) => $q->where('transfer_reason', 'like', 'Handed from the AI agent back%')->orWhere('transfer_reason', 'like', 'Duplicate of an open AI hand-off%')->orWhere('transfer_reason', 'like', 'The lead%no AI hand-off%')->orWhere('transfer_reason', 'like', 'Another assignment%'))
            ->delete();
    }

    public function down(): void {}
};
