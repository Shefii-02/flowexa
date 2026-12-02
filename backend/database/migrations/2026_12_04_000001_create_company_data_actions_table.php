<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A record of every backup, clean-up and restore a company admin runs under Settings → Data cleanup.
        Schema::create('company_data_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action', 20);                 // export | clear | import
            $t->json('sections')->nullable();
            $t->json('counts')->nullable();           // rows per table
            $t->string('ip', 45)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_data_actions');
    }
};
