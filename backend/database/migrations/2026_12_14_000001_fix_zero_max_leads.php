<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** New staff used to be saved with a lead cap of 0 (the form hid the field), and 0 now means "takes no leads". Give those accounts the normal default of 50. */
return new class extends Migration {
    public function up(): void
    {
        DB::table('users')->where('max_leads', 0)->update(['max_leads' => 50]);
    }

    public function down(): void {}
};
