<?php

namespace Tests\Feature\LeadHandover;

use App\Models\CrmTask;
use App\Models\Lead;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Just the tables a handover touches, on the in-memory sqlite DB. */
abstract class HandoverTestCase extends TestCase
{
    protected const CO = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();   // UserNotifier pings the chat server; never let a test reach the network
        Schema::create('companies', function (Blueprint $t) { $t->id(); $t->string('name')->default('Co'); $t->json('settings')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->boolean('is_active')->default(true); $t->unsignedInteger('max_leads')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('leads', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->unsignedBigInteger('assigned_by')->nullable();
            $t->string('stage')->default('new'); $t->timestamp('assigned_at')->nullable(); $t->timestamp('enrolled_at')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('crm_tasks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('synced_task_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable(); $t->string('title')->default('Follow up'); $t->string('type')->default('followup'); $t->string('status')->default('open'); $t->dateTime('due_at')->nullable();
            $t->dateTime('completed_at')->nullable(); $t->timestamps();
        });
        Schema::create('lead_events', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->string('event'); $t->json('payload')->nullable(); $t->timestamps(); });
        Schema::create('contacts', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name')->nullable(); $t->string('phone')->nullable(); $t->timestamps(); });
        Schema::create('lead_activities', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->dateTime('next_follow_up_at')->nullable(); $t->text('notes')->nullable(); $t->dateTime('happened_at')->nullable(); $t->timestamps(); });
        Schema::create('lead_stages', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('key'); $t->string('label'); $t->string('color')->nullable(); $t->string('type'); $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_default')->default(false); $t->timestamps(); $t->unique(['company_id', 'key']);
        });
        Schema::create('user_notifications', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id'); $t->string('category')->nullable(); $t->string('type'); $t->string('title'); $t->text('body')->nullable();
            $t->json('data')->nullable(); $t->timestamp('read_at')->nullable(); $t->timestamps();
        });
        (require base_path('database/migrations/2027_01_17_000001_create_lead_handovers.php'))->up();
        (require base_path('database/migrations/2027_01_18_000001_add_return_to_to_lead_handovers.php'))->up();
        \Illuminate\Support\Facades\DB::table('companies')->insert(['id' => self::CO, 'name' => 'Co', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['A', 'B', 'C', 'D'] as $i => $n) { \Illuminate\Support\Facades\DB::table('users')->insert(['id' => $i + 1, 'company_id' => self::CO, 'name' => "Staff $n", 'created_at' => now(), 'updated_at' => now()]); }
    }

    protected const A = 1, B = 2, C = 3, D = 4;

    protected function lead(int $owner = self::A, string $stage = 'follow_up'): Lead
    {
        $l = new Lead(); $l->forceFill(['company_id' => self::CO, 'assigned_to' => $owner, 'stage' => $stage])->save();
        return $l;
    }

    protected function task(Lead $lead, int $to, string $status = 'open', string $title = 'Follow up'): CrmTask
    {
        $t = new CrmTask(); $t->forceFill(['company_id' => self::CO, 'lead_id' => $lead->id, 'assigned_to' => $to, 'status' => $status, 'title' => $title, 'type' => 'followup', 'due_at' => now()->addDay()])->save();
        return $t;
    }
}
