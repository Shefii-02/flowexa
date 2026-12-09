<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Maternity / paternity leave types that were never limited to one gender showed up for everyone — set them from their names (change them under Leave Types if needed). */
return new class extends Migration {
    public function up(): void
    {
        DB::table('hr_leave_types')->whereNull('eligible_gender')->where('name', 'like', '%maternity%')->update(['eligible_gender' => 'female']);
        DB::table('hr_leave_types')->whereNull('eligible_gender')->where('name', 'like', '%paternity%')->update(['eligible_gender' => 'male']);
    }

    public function down(): void {}
};
