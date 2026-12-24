<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// One-off clean-up: leads already enrolled / lost still had open follow-ups, to-dos and scheduled call-backs (they showed as pending / missed). Close them like the Lead model now does.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('crm_tasks')->where('status', 'open')
            ->whereIn('lead_id', DB::table('leads')->whereIn('stage', ['enrolled', 'lost'])->select('id'))
            ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Lead closed']);
        DB::table('calendar_events')->where('status', 'scheduled')->whereIn('type', ['followup', 'callback'])
            ->whereIn('lead_id', DB::table('leads')->whereIn('stage', ['enrolled', 'lost'])->select('id'))
            ->update(['status' => 'cancelled']);
    }

    public function down(): void {}
};
