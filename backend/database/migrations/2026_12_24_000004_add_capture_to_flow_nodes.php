<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A button / node decides what a tap means for the customer:
//   capture_mode  null  = nothing (the older "lead_category" still captures a lead when set)
//                 lead  = make them a lead, in one or MORE categories (lead_categories; the first is also lead_category)
//                 other = NOT a lead (a technical issue, a complaint …): kept in Lead Review (Held) under capture_topic, where it can be moved to Leads
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow_nodes', function (Blueprint $t) {
            $t->json('lead_categories')->nullable();
            $t->string('capture_mode', 10)->nullable();
            $t->string('capture_topic', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('flow_nodes', fn (Blueprint $t) => $t->dropColumn(['lead_categories', 'capture_mode', 'capture_topic']));
    }
};
