<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('permission_denials')) { return; }

        Schema::create('permission_denials', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('actor_role', 60)->nullable();
            $t->string('method', 10);
            $t->string('path', 500);
            $t->string('route_name', 190)->nullable();
            $t->string('client', 10)->default('portal');          // portal | app
            $t->string('error_code', 60)->nullable();
            $t->string('message', 500)->nullable();
            $t->string('required_permission', 500)->nullable();   // comma-separated; any one of them opens the door
            $t->text('solution')->nullable();
            $t->unsignedInteger('hits')->default(1);               // same person + same call repeats count up instead of adding rows
            $t->string('status', 10)->default('pending');         // pending | solved
            $t->timestamp('solved_at')->nullable();
            $t->unsignedBigInteger('solved_by')->nullable();
            $t->timestamp('last_at')->nullable()->index();
            $t->timestamps();

            $t->index(['company_id', 'status', 'last_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_denials');
    }
};
