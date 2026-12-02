<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bearer tokens that let another system (a website form, an ad platform, a CRM, Zapier…) push leads in and read / update them.
        // Only a SHA-256 hash of the token is stored — the token itself is shown once, when it is created.
        Schema::create('lead_api_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('token_hash', 64)->unique();
            $t->string('token_prefix', 12);                     // first characters, to recognise it in the list
            $t->json('scopes');                                  // ["leads:read", "leads:write"]
            $t->string('default_source', 30)->default('api');    // lead source for leads that do not name one
            $t->string('default_category', 100)->nullable();
            $t->string('default_priority', 10)->nullable();
            $t->string('default_country_code', 5)->nullable();   // prefixed to a 10-digit local number, e.g. 91
            $t->unsignedBigInteger('default_assign_to')->nullable();   // null = the company's assignment rules decide
            $t->boolean('is_active')->default(true);
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->unsignedBigInteger('usage_count')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'is_active']);
        });

        // the recent calls each token made — for the "Recent calls" view (older rows are pruned as new ones arrive)
        Schema::create('lead_api_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lead_api_token_id')->constrained('lead_api_tokens')->cascadeOnDelete();
            $t->string('method', 8);
            $t->string('path', 200);
            $t->unsignedSmallInteger('status');
            $t->string('ip', 45)->nullable();
            $t->string('note', 200)->nullable();                 // e.g. the lead id, or why it failed
            $t->timestamp('created_at')->useCurrent();
            $t->index(['lead_api_token_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_api_logs');
        Schema::dropIfExists('lead_api_tokens');
    }
};
