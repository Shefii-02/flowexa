<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('company_notification_recipients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('type', 60);
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
            $t->unique(['company_id', 'type', 'user_id'], 'cnr_unique');
        });
    }

    public function down(): void { Schema::dropIfExists('company_notification_recipients'); }
};
