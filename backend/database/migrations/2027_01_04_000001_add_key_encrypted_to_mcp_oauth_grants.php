<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** API keys: the key encrypted with the app key, so its owner can copy it again from the AI connections page. OAuth grants leave it null. */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('mcp_oauth_grants', function (Blueprint $t) { $t->text('key_encrypted')->nullable(); });
    }

    public function down(): void
    {
        Schema::table('mcp_oauth_grants', function (Blueprint $t) { $t->dropColumn('key_encrypted'); });
    }
};
