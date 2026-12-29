<?php

namespace Tests\Feature\LeadHandover;

use App\Models\User;
use App\Support\ErrorActor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An error row says which company and which staff member hit it. */
class ErrorActorTest extends HandoverTestCase
{
    public function test_the_signed_in_person_is_found_and_a_signed_out_request_gives_nobody(): void
    {
        $this->assertNull(ErrorActor::user());
        $this->actingAs(User::find(self::B));
        $this->assertSame(self::B, ErrorActor::user()?->id);
    }

    public function test_a_reported_exception_is_stored_with_its_company_and_staff_member(): void
    {
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('role_id')->nullable());
        (require base_path('database/migrations/2026_09_15_000002_create_error_logs_table.php'))->up();
        (require base_path('database/migrations/2026_09_17_000001_add_source_to_error_logs.php'))->up();
        (require base_path('database/migrations/2027_01_23_000001_add_client_to_error_logs.php'))->up();
        $this->actingAs(User::find(self::D));

        report(new \RuntimeException('boom'));

        $row = DB::table('error_logs')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame(self::D, (int) $row->user_id);
        $this->assertSame(self::CO, (int) $row->company_id);
    }

    private function errorTable(): void
    {
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('role_id')->nullable());
        (require base_path('database/migrations/2026_09_15_000002_create_error_logs_table.php'))->up();
        (require base_path('database/migrations/2026_09_17_000001_add_source_to_error_logs.php'))->up();
        (require base_path('database/migrations/2027_01_23_000001_add_client_to_error_logs.php'))->up();
    }

    public function test_an_error_says_whether_the_phone_app_or_the_website_hit_it(): void
    {
        $this->errorTable();
        $this->actingAs(User::find(self::D));

        $this->app->instance('request', \Illuminate\Http\Request::create('/api/v1/leads', 'GET', [], [], [], ['HTTP_X_CLIENT' => 'mobile', 'HTTP_USER_AGENT' => 'Dart/3.4 (dart:io)']));
        report(new \RuntimeException('from the app'));
        $this->app->instance('request', \Illuminate\Http\Request::create('/api/v1/leads', 'GET', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome']));
        report(new \RuntimeException('from the site'));

        $app = DB::table('error_logs')->where('message', 'from the app')->first();
        $web = DB::table('error_logs')->where('message', 'from the site')->first();
        $this->assertSame('app', $app->client);
        $this->assertStringStartsWith('Dart/', $app->user_agent);
        $this->assertSame('portal', $web->client);
    }

    public function test_the_superadmin_list_can_be_filtered_by_client(): void
    {
        $this->errorTable();
        foreach ([['app', 'a1'], ['app', 'a2'], ['portal', 'w1'], [null, 'cli']] as [$c, $m]) {
            DB::table('error_logs')->insert(['source' => 'laravel', 'client' => $c, 'exception_class' => 'X', 'message' => $m, 'created_at' => now()]);
        }
        $svc = app(\App\Modules\Settings\Services\SuperAdminService::class);

        $this->assertSame(4, $svc->errorLogs([])->total());
        $this->assertEqualsCanonicalizing(['a1', 'a2'], $svc->errorLogs(['client' => 'app'])->pluck('message')->all());
        $this->assertSame(['w1'], $svc->errorLogs(['client' => 'portal'])->pluck('message')->all());
        $this->assertSame(4, $svc->errorLogs(['client' => 'bogus'])->total());   // an unknown value is ignored, not an empty page
    }
}
