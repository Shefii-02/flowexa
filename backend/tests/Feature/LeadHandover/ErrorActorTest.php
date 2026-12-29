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
        $this->actingAs(User::find(self::D));

        report(new \RuntimeException('boom'));

        $row = DB::table('error_logs')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame(self::D, (int) $row->user_id);
        $this->assertSame(self::CO, (int) $row->company_id);
    }
}
