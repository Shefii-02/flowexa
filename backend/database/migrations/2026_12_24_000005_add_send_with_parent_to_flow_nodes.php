<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A child node flagged send_with_parent is NOT a button / list row of its parent: it is an extra "card" the bot sends right after the parent's message
// (its own text, header and buttons / list), one by one — like a bank's welcome message followed by a "Tax season" list and a "More services" list.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow_nodes', fn (Blueprint $t) => $t->boolean('send_with_parent')->default(false));
    }

    public function down(): void
    {
        Schema::table('flow_nodes', fn (Blueprint $t) => $t->dropColumn('send_with_parent'));
    }
};
