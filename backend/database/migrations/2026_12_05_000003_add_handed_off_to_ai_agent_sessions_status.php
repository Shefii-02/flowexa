<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ai_agent_sessions.status was ENUM('active','closed','transferred'), but lead assignment writes 'handed_off' when a lead goes from the
 * AI agent to a staff member — MySQL answered "1265 Data truncated for column 'status'", the whole assignment rolled back and the lead
 * stayed unassigned on every run. Add the value.
 */
return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE ai_agent_sessions MODIFY status ENUM('active','closed','transferred','handed_off') NOT NULL DEFAULT 'active'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('ai_agent_sessions')->where('status', 'handed_off')->update(['status' => 'transferred']);
            DB::statement("ALTER TABLE ai_agent_sessions MODIFY status ENUM('active','closed','transferred') NOT NULL DEFAULT 'active'");
        }
    }
};
