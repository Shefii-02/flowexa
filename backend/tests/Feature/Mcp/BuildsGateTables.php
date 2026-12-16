<?php

namespace Tests\Feature\Mcp;

use App\Models\McpOAuthGrant;
use App\Models\McpToolSetting;
use App\Models\User;
use App\Support\Entitlements;
use App\Support\PlanLimits;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The tables AccessGate and TeamzoTool read (sqlite :memory:, no migrations), plus small row builders. */
trait BuildsGateTables
{
    protected function createGateTables(): void
    {
        Entitlements::forget();
        PlanLimits::forgetCache();
        McpToolSetting::forgetCache();

        Schema::create('plans', function (Blueprint $t) {
            $t->id(); $t->string('name')->nullable(); $t->json('modules')->nullable(); $t->json('permissions')->nullable(); $t->json('complimentary')->nullable();
            $t->json('lead_assign_methods')->nullable(); $t->integer('max_contacts')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('companies', function (Blueprint $t) {
            $t->id(); $t->string('name')->nullable(); $t->unsignedBigInteger('plan_id')->nullable(); $t->json('security_policy')->nullable();
            $t->boolean('ai_connectors_enabled')->default(false); $t->string('status')->default('active');
            $t->timestamp('plan_expires_at')->nullable(); $t->timestamp('trial_ends_at')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->json('permissions')->nullable();
            $t->string('access_main')->nullable(); $t->json('access_subs')->nullable(); $t->string('hr_scope')->nullable(); $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('role_id')->nullable();
            $t->string('name')->nullable(); $t->string('email')->nullable(); $t->string('password')->nullable(); $t->json('extra_permissions')->nullable();
            $t->boolean('is_active')->default(true); $t->boolean('ai_access')->default(true); $t->timestamp('sessions_revoked_at')->nullable();
            $t->boolean('portal_access')->default(true); $t->boolean('mobile_access')->default(true); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('staff_access_sections', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id'); $t->string('section_key'); $t->boolean('is_main')->default(false); $t->timestamps();
        });
        Schema::create('contacts', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('mcp_oauth_clients', function (Blueprint $t) {
            $t->id(); $t->string('client_id', 64)->unique(); $t->string('name', 150); $t->json('redirect_uris'); $t->string('created_ip', 45)->nullable(); $t->timestamps();
        });
        Schema::create('mcp_oauth_grants', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->unsignedBigInteger('company_id')->index();
            $t->string('client_id', 64)->index(); $t->string('client_name', 150); $t->json('scopes');
            $t->string('access_hash', 64)->nullable(); $t->timestamp('access_expires_at')->nullable();
            $t->string('refresh_hash', 64)->nullable(); $t->timestamp('refresh_expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable(); $t->timestamp('revoked_at')->nullable();
            $t->string('prev_refresh_hash', 64)->nullable()->index(); $t->timestamp('rotated_at')->nullable(); $t->timestamps();
        });
        Schema::create('mcp_tool_settings', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('tool', 80); $t->boolean('enabled')->default(true);
            $t->unsignedBigInteger('updated_by')->nullable(); $t->timestamps();
        });
        Schema::create('mcp_tool_calls', function (Blueprint $t) {
            $t->id(); $t->string('kind', 20)->default('tool_call'); $t->unsignedBigInteger('grant_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('client_name', 150)->nullable();
            $t->string('module', 40)->nullable(); $t->string('tool', 80)->nullable(); $t->json('arguments')->nullable();
            $t->string('result_summary', 500)->nullable(); $t->boolean('ok')->default(true); $t->string('error', 500)->nullable();
            $t->unsignedInteger('duration_ms')->nullable(); $t->timestamp('created_at')->nullable();
        });
    }

    /** A plan row; `modules` null = every module, `max_contacts` null = unlimited. */
    protected function makePlan(?array $modules = null, ?int $maxContacts = null): int
    {
        return DB::table('plans')->insertGetId(['name' => 'P', 'modules' => $modules === null ? null : json_encode($modules), 'max_contacts' => $maxContacts, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function makeCompany(?int $planId = null): int
    {
        return DB::table('companies')->insertGetId(['name' => 'Acme', 'plan_id' => $planId, 'ai_connectors_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A user whose role is `$roleName` with `$perms`; returned fresh from the database. */
    protected function makeUser(int $companyId, string $roleName = 'staff', array $perms = []): User
    {
        $roleId = DB::table('roles')->insertGetId(['company_id' => $companyId, 'name' => $roleName, 'permissions' => json_encode($perms), 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('users')->insertGetId(['company_id' => $companyId, 'role_id' => $roleId, 'name' => 'Asha', 'email' => 'a' . $roleId . '@x.test', 'created_at' => now(), 'updated_at' => now()]);
        return User::findOrFail($id);
    }

    protected function makeGrant(User $u, array $scopes): McpOAuthGrant
    {
        return McpOAuthGrant::forceCreate(['user_id' => $u->id, 'company_id' => $u->company_id, 'client_id' => 'c1', 'client_name' => 'Claude', 'scopes' => $scopes]);
    }
}
