<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // who did what, company-wide (roles, staff, settings, data, security …)
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();   // the person who did it (null = the system)
            $t->string('module', 30)->index();                        // roles | staff | security | data | integrations | org | billing …
            $t->string('action', 40);                                 // created | updated | deleted | disabled | exported …
            $t->string('summary', 255);
            $t->json('meta')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        // every sign-in attempt, good or bad
        Schema::create('login_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('email', 190)->nullable();
            $t->boolean('success')->default(true);
            $t->string('channel', 10)->default('web');                // web | mobile
            $t->string('reason', 60)->nullable();                     // why a failure failed
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::table('companies', function (Blueprint $t) { $t->json('security_policy')->nullable(); });
        Schema::table('users', function (Blueprint $t) { $t->timestamp('sessions_revoked_at')->nullable(); });   // "log out everywhere": every token issued before this moment stops working

        // departments and branches as real lists (users.department stays the chosen value)
        Schema::create('company_org_units', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('kind', 12);                                    // department | branch
            $t->string('name', 80);
            $t->timestamps();
            $t->unique(['company_id', 'kind', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_org_units');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('sessions_revoked_at'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('security_policy'));
        Schema::dropIfExists('login_events');
        Schema::dropIfExists('audit_logs');
    }
};
