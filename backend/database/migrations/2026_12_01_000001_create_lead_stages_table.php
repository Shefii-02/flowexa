<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each company's own list of lead stages. The five built-in ones are prefilled on first use (LeadStageService::ensure);
        // the company can rename / recolour / reorder them and add its own "open" stages.
        Schema::create('lead_stages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('key', 20);                       // stored in leads.stage
            $t->string('label', 40);
            $t->string('color', 9)->default('#6366f1');
            $t->enum('type', ['open', 'won', 'lost'])->default('open');   // won = enrolled / converted, lost = closed lost
            $t->unsignedSmallInteger('sort')->default(0);
            $t->boolean('is_default')->default(false);   // built-in: can't be deleted or change type
            $t->timestamps();
            $t->unique(['company_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_stages');
    }
};
