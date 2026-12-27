<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class RoleMainSectionRequiredTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 1, 'company_id' => 1]); $this->actingAs($u);
    }

    public function test_a_new_role_without_a_main_access_section_is_refused_with_a_clear_reason(): void
    {
        $r = $this->postJson('/api/v1/roles', ['name' => 'Front desk', 'permission_ids' => []])->assertStatus(422);
        $this->assertArrayHasKey('access_main', $r->json('errors'));
        $this->assertStringContainsString('main access section', $r->json('errors.access_main.0'));
    }

    public function test_an_unknown_section_is_refused_too(): void
    {
        $this->postJson('/api/v1/roles', ['name' => 'Front desk', 'access_main' => 'nope'])->assertStatus(422)->assertJsonValidationErrors('access_main');
    }
}
