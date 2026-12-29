<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where an error came from: the phone app ('app') or the website ('portal'); null = a command / queue job / rows from before this column. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('error_logs', function (Blueprint $table) {
            $table->string('client', 10)->nullable()->after('source');
            $table->string('user_agent', 255)->nullable()->after('url');
            $table->index(['source', 'client', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('error_logs', function (Blueprint $table) {
            $table->dropIndex(['source', 'client', 'created_at']);
            $table->dropColumn(['client', 'user_agent']);
        });
    }
};
