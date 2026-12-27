<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The superadmin's edits to what each workspace (access section) gives, and to the default roles every company starts with. No row = the built-in default. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('access_section_overrides', function (Blueprint $t) {
            $t->id();
            $t->string('section_key', 40)->unique();
            $t->json('permissions');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        Schema::create('default_role_presets', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->json('permissions');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('default_role_presets');
        Schema::dropIfExists('access_section_overrides');
    }
};
