<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hr_settings', function (Blueprint $t) {
            $t->boolean('day_start_screen_enabled')->default(false);   // the screen after the first clock-in and every break-out
            $t->json('day_start_sections')->nullable();                // which blocks it shows, in order (null = all)
            $t->string('day_start_message', 500)->nullable();          // an optional note from HR at the top
        });
    }

    public function down(): void
    {
        Schema::table('hr_settings', fn (Blueprint $t) => $t->dropColumn(['day_start_screen_enabled', 'day_start_sections', 'day_start_message']));
    }
};
