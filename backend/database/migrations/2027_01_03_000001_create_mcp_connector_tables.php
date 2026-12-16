<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MCP connector (Claude and other AI apps): OAuth clients/codes/grants, the activity log, per-company feature switches, and the on/off flags. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('mcp_oauth_clients', function (Blueprint $t) {
            $t->id();
            $t->string('client_id', 64)->unique();
            $t->string('name', 150);
            $t->json('redirect_uris');
            $t->string('created_ip', 45)->nullable();
            $t->timestamps();
        });

        Schema::create('mcp_oauth_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code_hash', 64)->unique();
            $t->string('client_id', 64)->index();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('company_id');
            $t->string('redirect_uri', 500);
            $t->string('code_challenge', 128);
            $t->json('scopes');
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });

        Schema::create('mcp_oauth_grants', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('client_id', 64)->index();
            $t->string('client_name', 150);
            $t->json('scopes');
            $t->string('access_hash', 64)->nullable()->index();
            $t->timestamp('access_expires_at')->nullable();
            $t->string('refresh_hash', 64)->nullable()->unique();
            $t->timestamp('refresh_expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('prev_refresh_hash', 64)->nullable()->index(); // the rotated-out refresh token (reuse detection)
            $t->timestamp('rotated_at')->nullable();          // when it was rotated out (parallel-refresh grace)
            $t->timestamps();
            $t->unique(['user_id', 'client_id']);            // one connection per user per AI app; re-connecting replaces it
        });

        // The activity log: tool calls plus connected / revoked / settings_changed events.
        Schema::create('mcp_tool_calls', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->default('tool_call');   // tool_call | connected | revoked | settings_changed
            $t->unsignedBigInteger('grant_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('client_name', 150)->nullable();
            $t->string('module', 40)->nullable();
            $t->string('tool', 80)->nullable();
            $t->json('arguments')->nullable();               // secrets redacted
            $t->string('result_summary', 500)->nullable();
            $t->boolean('ok')->default(true);
            $t->string('error', 500)->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['company_id', 'created_at']);
        });

        Schema::create('mcp_tool_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('tool', 80);
            $t->boolean('enabled')->default(true);          // a missing row means enabled
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'tool']);
        });

        Schema::table('companies', function (Blueprint $t) { $t->boolean('ai_connectors_enabled')->default(false); });
        Schema::table('users', function (Blueprint $t) { $t->boolean('ai_access')->default(true); });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) { $t->dropColumn('ai_access'); });
        Schema::table('companies', function (Blueprint $t) { $t->dropColumn('ai_connectors_enabled'); });
        foreach (['mcp_tool_settings', 'mcp_tool_calls', 'mcp_oauth_grants', 'mcp_oauth_codes', 'mcp_oauth_clients'] as $x) { Schema::dropIfExists($x); }
    }
};
