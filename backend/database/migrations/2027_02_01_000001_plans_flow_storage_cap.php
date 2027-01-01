<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A plan's own cap (MB) for flow attachments, separate from media storage. Null = use the company's own flow allowance.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $t) {
            if (!Schema::hasColumn('plans', 'max_flow_storage_mb')) { $t->unsignedInteger('max_flow_storage_mb')->nullable()->after('max_media_storage_mb'); }
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $t) {
            if (Schema::hasColumn('plans', 'max_flow_storage_mb')) { $t->dropColumn('max_flow_storage_mb'); }
        });
    }
};
