<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Minimal companies/users tables plus the Baileys Buttons migration, on the in-memory sqlite test DB. */
abstract class BaileysTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('companies', function (Blueprint $t) {
            $t->id(); $t->string('name')->default('Co'); $t->string('wa_channel')->default('cloud'); $t->string('baileys_session_id')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name')->default('U'); $t->string('email')->nullable(); $t->string('password')->nullable(); $t->timestamps();
        });
        (require base_path('database/migrations/2027_01_13_000001_create_baileys_buttons_tables.php'))->up();
        (require base_path('database/migrations/2027_01_14_000001_create_baileys_numbers.php'))->up();
        (require base_path('database/migrations/2027_01_15_000001_create_baileys_chats.php'))->up();
        (require base_path('database/migrations/2027_01_16_000001_add_trigger_type_to_baileys_flows.php'))->up();
    }

    protected function makeCompany(array $attrs = []): Company
    {
        $c = new Company();
        $c->forceFill($attrs + ['name' => 'Co', 'wa_channel' => 'baileys', 'baileys_session_id' => 'c1'])->save();
        return $c;
    }
}
