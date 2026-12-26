<?php

namespace Tests\Feature\LeadRoles;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ApprovedAdmissions\ApprovalTestCase;

class LeadRolesApiTest extends ApprovalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_20_000001_create_lead_roles.php'))->up();
        DB::table('users')->insert(['id' => 12, 'company_id' => self::CO, 'name' => 'Cover', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware();   // permission + company middleware are covered by their own tests
        $u = new User(); $u->forceFill(['id' => self::LEAD_BOSS, 'company_id' => self::CO]); $this->actingAs($u);
    }

    public function test_add_list_reassign_and_remove_roles_over_http(): void
    {
        $lead = $this->lead(false, 'new');
        $this->postJson("/api/v1/leads/{$lead->id}/roles", ['role' => 'follow_up', 'user_id' => self::STAFF])->assertCreated();
        $r = $this->postJson("/api/v1/leads/{$lead->id}/roles", ['role' => 'follow_up', 'user_id' => 12])->assertCreated()->json('role.id');
        $this->getJson("/api/v1/leads/{$lead->id}/roles")->assertOk()->assertJsonCount(2, 'roles.follow_up');
        $this->postJson("/api/v1/leads/roles/{$r}/reassign", ['user_id' => self::LEAD_BOSS, 'reason' => 'leave'])->assertOk();
        $this->deleteJson("/api/v1/leads/roles/{$r}", ['reason' => ''])->assertStatus(422);
    }

    public function test_a_role_of_another_company_is_not_reachable(): void
    {
        DB::table('companies')->insert(['id' => 2, 'name' => 'B', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('lead_roles')->insertGetId(['company_id' => 2, 'lead_id' => 1, 'user_id' => 12, 'role' => 'closer', 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson("/api/v1/leads/roles/{$id}", ['reason' => 'x'])->assertNotFound();
    }
}
