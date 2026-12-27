<?php

namespace Tests\Feature\Review;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** In-memory tables just big enough for the review feature; middleware is off, the signed-in user is set per test. */
abstract class ReviewTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        (require base_path('database/migrations/2027_01_27_000001_create_review_tables.php'))->up();
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->unsignedBigInteger('company_id')->nullable(); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('role_id')->nullable(); $t->string('name')->nullable(); $t->string('email')->nullable(); $t->boolean('is_active')->default(true); $t->timestamps(); $t->softDeletes(); });
        Schema::create('contacts', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name')->nullable(); $t->string('phone')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('listings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('leads', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->unsignedBigInteger('original_owner_id')->nullable(); $t->unsignedBigInteger('listing_id')->nullable(); $t->string('stage')->default('new'); $t->timestamp('enrolled_at')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('lead_roles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('user_id'); $t->string('role', 12); $t->boolean('is_primary')->default(false); $t->unsignedBigInteger('added_by')->nullable(); $t->string('reason')->nullable(); $t->dateTime('ended_at')->nullable(); $t->unsignedBigInteger('ended_by')->nullable(); $t->timestamps(); });
        Schema::create('user_notifications', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id'); $t->string('category')->nullable(); $t->string('type'); $t->string('title'); $t->text('body')->nullable(); $t->text('data')->nullable(); $t->timestamp('read_at')->nullable(); $t->timestamps(); });
        foreach (['owner', 'admin', 'counsellor'] as $i => $n) { DB::table('roles')->insert(['id' => $i + 1, 'name' => $n]); }
        $this->withoutMiddleware();
    }

    protected function user(int $id, string $role, int $company = 1): User
    {
        $roleId = ['owner' => 1, 'admin' => 2, 'counsellor' => 3][$role];
        DB::table('users')->insert(['id' => $id, 'company_id' => $company, 'role_id' => $roleId, 'name' => ucfirst($role) . " $id", 'is_active' => 1]);
        return User::find($id);
    }

    protected function lead(int $id = 1, string $stage = 'enrolled', int $company = 1, ?int $assignedTo = null): int
    {
        DB::table('contacts')->insert(['id' => $id, 'company_id' => $company, 'name' => 'Asha', 'phone' => '919999900001']);
        DB::table('listings')->insert(['id' => $id, 'company_id' => $company, 'name' => 'IELTS Batch']);
        DB::table('leads')->insert(['id' => $id, 'company_id' => $company, 'contact_id' => $id, 'listing_id' => $id, 'assigned_to' => $assignedTo, 'stage' => $stage, 'enrolled_at' => now()]);
        return $id;
    }

    protected function role(int $lead, int $user, string $role): void
    {
        DB::table('lead_roles')->insert(['company_id' => 1, 'lead_id' => $lead, 'user_id' => $user, 'role' => $role, 'is_primary' => 1]);
    }
}
