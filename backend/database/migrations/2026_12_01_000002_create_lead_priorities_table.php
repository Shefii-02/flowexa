<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each company's own lead priorities. Low / Medium / High are prefilled on first use (LeadPriorityService::ensure).
        Schema::create('lead_priorities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('key', 10);                       // stored in leads.priority
            $t->string('label', 30);
            $t->string('color', 9)->default('#f59e0b');
            $t->unsignedSmallInteger('sort')->default(0);
            $t->boolean('is_default')->default(false);   // built-in: can be renamed / recoloured, not deleted
            $t->timestamps();
            $t->unique(['company_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_priorities');
    }
};
