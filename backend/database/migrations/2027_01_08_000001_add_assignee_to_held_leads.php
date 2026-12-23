<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('held_leads', function (Blueprint $t) {
            if (!Schema::hasColumn('held_leads', 'assigned_to')) {
                $t->unsignedBigInteger('assigned_to')->nullable()->after('contact_id');   // the staff member who checks this contact and decides: lead or not
                $t->timestamp('assigned_at')->nullable()->after('assigned_to');
                $t->index(['company_id', 'assigned_to', 'status']);
            }
            if (!Schema::hasColumn('held_leads', 'discard_reason')) {
                $t->string('discard_reason', 30)->nullable();   // doubt | technical | wrong_message | not_admission | other — why it was not a lead
            }
        });
    }

    public function down(): void
    {
        Schema::table('held_leads', function (Blueprint $t) {
            foreach (['assigned_to', 'assigned_at', 'discard_reason'] as $c) {
                if (Schema::hasColumn('held_leads', $c)) { $t->dropColumn($c); }
            }
        });
    }
};
