<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // attendance rows that are tests (not real days) — left out of every HR figure, chart and table alike
        Schema::table('hr_attendance', function (Blueprint $t) { $t->boolean('is_test')->default(false); });

        // one holiday per date: drop the extra copies (keep the oldest), then forbid new ones at the database level
        foreach (DB::table('company_holidays')->select('company_id', 'date')->groupBy('company_id', 'date')->havingRaw('COUNT(*) > 1')->get() as $d) {
            $keep = DB::table('company_holidays')->where('company_id', $d->company_id)->where('date', $d->date)->min('id');
            DB::table('company_holidays')->where('company_id', $d->company_id)->where('date', $d->date)->where('id', '!=', $keep)->delete();
        }
        try { Schema::table('company_holidays', function (Blueprint $t) { $t->unique(['company_id', 'date'], 'company_holidays_company_date_unique'); }); } catch (\Throwable) { /* already unique */ }

        // leave types that are for one gender only, where nobody set it: maternity → women, paternity → men
        DB::table('hr_leave_types')->whereNull('eligible_gender')->where('name', 'like', '%maternity%')->update(['eligible_gender' => 'female']);
        DB::table('hr_leave_types')->whereNull('eligible_gender')->where('name', 'like', '%paternity%')->update(['eligible_gender' => 'male']);
    }

    public function down(): void
    {
        try { Schema::table('company_holidays', fn (Blueprint $t) => $t->dropUnique('company_holidays_company_date_unique')); } catch (\Throwable) {}
        Schema::table('hr_attendance', fn (Blueprint $t) => $t->dropColumn('is_test'));
    }
};
