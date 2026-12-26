<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Who a cover hands the work back to: whoever held the lead when the cover started (kept through A → B → C), not a possibly stale "original owner". */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('lead_handovers', function (Blueprint $t) { $t->unsignedBigInteger('return_to_user_id')->nullable(); });
        DB::table('lead_handovers')->whereNull('return_to_user_id')->update(['return_to_user_id' => DB::raw('original_owner_id')]);
    }

    public function down(): void
    {
        Schema::table('lead_handovers', function (Blueprint $t) { $t->dropColumn('return_to_user_id'); });
    }
};
