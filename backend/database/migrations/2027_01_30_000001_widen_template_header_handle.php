<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp's upload handle for a template's header image/video/document is a long string (the file name and mime type are embedded in it) and
 * easily passes 255 characters — saving it failed with "Data too long for column 'header_handle'". TEXT holds any handle Meta returns.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['wa_templates', 'wa_cloud_api_configs'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'header_handle')) {
                Schema::table($table, fn (Blueprint $t) => $t->text('header_handle')->nullable()->change());
            }
        }
    }

    public function down(): void
    {
        foreach (['wa_templates' => 255, 'wa_cloud_api_configs' => 500] as $table => $len) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'header_handle')) {
                Schema::table($table, fn (Blueprint $t) => $t->string('header_handle', $len)->nullable()->change());
            }
        }
    }
};
