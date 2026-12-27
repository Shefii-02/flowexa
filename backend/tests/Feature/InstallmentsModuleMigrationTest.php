<?php

namespace Tests\Feature;

use App\Support\Modules;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InstallmentsModuleMigrationTest extends TestCase
{
    public function test_plans_with_leads_keep_instalments_and_nothing_else_changes(): void
    {
        Schema::create('plans', function (Blueprint $t) { $t->id(); $t->json('modules')->nullable(); });
        DB::table('plans')->insert([
            ['id' => 1, 'modules' => json_encode(['crm', 'leads', 'hr'])],
            ['id' => 2, 'modules' => json_encode(['hr', 'finance'])],
            ['id' => 3, 'modules' => null],
            ['id' => 4, 'modules' => json_encode(['leads', 'installments'])],
        ]);
        (require base_path('database/migrations/2027_01_29_000001_add_installments_module_to_plans.php'))->up();
        $m = fn (int $id) => json_decode((string) DB::table('plans')->where('id', $id)->value('modules'), true);
        $this->assertSame(['crm', 'leads', 'hr', 'installments'], $m(1));
        $this->assertSame(['hr', 'finance'], $m(2));          // no Leads → untouched
        $this->assertNull(DB::table('plans')->where('id', 3)->value('modules'));   // all services already
        $this->assertSame(['leads', 'installments'], $m(4));  // not added twice
    }

    public function test_the_new_service_is_registered_with_its_url_prefix(): void
    {
        $this->assertContains('installments', Modules::keys());
        $this->assertSame('installments', Modules::forPath('api/v1/installments'));
        $this->assertSame('installments', Modules::forPath('api/v1/installments/12/pay'));
    }
}
