<?php

namespace Tests\Feature\SalesTracker;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Shared setup: the tracker tables on in-memory sqlite, and a signed-in user holding exactly the permissions a test names. */
abstract class TrackerTestCase extends TestCase
{
    protected int $companyId = 7;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2027_02_02_000001_create_sales_tracker_tables.php'))->up();
        Schema::create('staff_access_sections', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('section_key'); $t->boolean('is_main')->default(false); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->unsignedBigInteger('company_id')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('hr_staff_targets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->char('month', 7)->nullable();
            $t->decimal('monthly_target', 14, 2)->default(0); $t->timestamps(); $t->unique(['user_id', 'month']);
        });
        $this->withoutMiddleware();   // permissions are checked inside the controllers, so they stay under test
    }

    protected function actAs(array $permissions, int $id = 1, string $role = 'staff'): User
    {
        $u = new User();
        $u->forceFill(['id' => $id, 'company_id' => $this->companyId, 'name' => "User $id"]);
        $u->setRelation('role', new Role(['name' => $role, 'permissions' => $permissions]));
        $u->setRelation('company', null);
        $this->actingAs($u);
        return $u;
    }
}
