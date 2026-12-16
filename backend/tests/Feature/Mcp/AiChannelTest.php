<?php

namespace Tests\Feature\Mcp;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AiChannelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('role_id')->nullable();
            $t->string('name')->nullable();
            $t->boolean('portal_access')->default(true); $t->boolean('mobile_access')->default(true); $t->boolean('ai_access')->default(true);
            $t->timestamps(); $t->softDeletes();
        });
    }

    private function user(string $role, array $x = []): User
    {
        $r = Role::forceCreate(['company_id' => 1, 'name' => $role]);
        return User::forceCreate(['company_id' => 1, 'role_id' => $r->id, 'name' => 'u'] + $x)->fresh();
    }

    public function test_staff_with_ai_access_off_cannot_use_ai_channel(): void
    {
        $this->assertFalse($this->user('staff', ['ai_access' => false])->canUseChannel('ai'));
        $this->assertTrue($this->user('staff')->canUseChannel('ai'));
    }

    public function test_owner_always_can(): void
    {
        $this->assertTrue($this->user('owner', ['ai_access' => false])->canUseChannel('ai'));
    }

    public function test_portal_and_mobile_unchanged(): void
    {
        $u = $this->user('staff', ['portal_access' => false]);
        $this->assertFalse($u->canUseChannel('portal'));
        $this->assertTrue($u->canUseChannel('mobile'));
        $this->assertTrue($u->canUseChannel('ai'));
        $m = $this->user('staff', ['mobile_access' => false, 'ai_access' => false]);
        $this->assertFalse($m->canUseChannel('mobile'));
        $this->assertTrue($m->canUseChannel('portal'));
    }
}
