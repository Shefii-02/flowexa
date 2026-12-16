<?php

namespace Tests\Feature\Mcp;

use App\Mcp\OAuth\McpOAuthService;
use App\Models\McpOAuthGrant;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/** Leads / contacts tables for the lead and contact tools (sqlite :memory:, no migrations), plus a real-HTTP tools/call helper. Needs BuildsGateTables. */
trait BuildsCrmTables
{
    protected function createCrmTables(): void
    {
        $this->createGateTables();
        Schema::table('plans', fn (Blueprint $t) => $t->integer('max_leads_per_month')->nullable());
        Schema::table('users', fn (Blueprint $t) => $t->integer('max_leads')->default(10));
        Schema::drop('contacts');
        Schema::create('contacts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('phone')->nullable(); $t->json('phone_aliases')->nullable(); $t->string('name')->nullable();
            $t->string('email')->nullable(); $t->string('wa_id')->nullable(); $t->string('source')->nullable(); $t->json('custom_fields')->nullable();
            $t->boolean('opted_in')->default(true); $t->timestamp('opted_out_at')->nullable(); $t->timestamp('last_message_at')->nullable(); $t->string('crm_id')->nullable();
            $t->unsignedBigInteger('current_assignment_id')->nullable(); $t->unsignedBigInteger('created_by')->nullable();
            $t->integer('lead_score')->nullable(); $t->string('lead_stage')->nullable(); $t->text('conversation_summary')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('leads', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('assigned_by')->nullable(); $t->unsignedBigInteger('flow_node_id')->nullable(); $t->unsignedBigInteger('campaign_id')->nullable();
            $t->unsignedBigInteger('wa_open_campaign_id')->nullable(); $t->string('stage')->default('new'); $t->string('priority')->default('medium');
            $t->string('category')->nullable(); $t->string('language')->nullable(); $t->string('source')->nullable(); $t->string('origin_type')->nullable();
            $t->unsignedBigInteger('origin_id')->nullable(); $t->string('origin_label')->nullable(); $t->text('notes')->nullable(); $t->string('crm_id')->nullable();
            $t->timestamp('followed_up_at')->nullable(); $t->timestamp('enrolled_at')->nullable(); $t->timestamp('lost_at')->nullable(); $t->timestamp('assigned_at')->nullable();
            $t->unsignedBigInteger('listing_id')->nullable(); $t->decimal('sale_value', 12, 2)->nullable(); $t->decimal('cost', 12, 2)->nullable();
            $t->timestamp('verified_at')->nullable(); $t->unsignedBigInteger('verified_by')->nullable(); $t->timestamp('verification_rejected_at')->nullable();
            $t->unsignedBigInteger('verification_rejected_by')->nullable(); $t->string('verification_reject_reason')->nullable(); $t->string('close_reason', 500)->nullable();
            $t->string('lost_reason_category')->nullable(); $t->string('delete_reason')->nullable(); $t->unsignedBigInteger('deleted_by')->nullable();
            $t->unsignedBigInteger('referred_by_contact_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('lead_events', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('event'); $t->json('payload')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('lead_stages', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('key'); $t->string('label'); $t->string('color')->nullable(); $t->string('type'); $t->integer('sort')->default(0);
            $t->boolean('is_default')->default(false); $t->timestamps();
            $t->unique(['company_id', 'key']);
        });
        Schema::create('lead_priorities', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('key'); $t->string('label'); $t->string('color')->nullable(); $t->integer('sort')->default(0);
            $t->boolean('is_default')->default(false); $t->timestamps();
            $t->unique(['company_id', 'key']);
        });
        Schema::create('lead_activities', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->timestamp('happened_at')->nullable(); });
        Schema::create('crm_tasks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('type')->nullable(); $t->string('status')->nullable(); $t->timestamp('due_at')->nullable(); $t->softDeletes();
        });
        Schema::create('lead_stars', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('lead_id'); $t->timestamps(); });
        Schema::create('lead_category_links', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('lead_id'); $t->string('category')->nullable(); $t->timestamps(); });
        Schema::create('contact_labels', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('name'); $t->string('color')->nullable(); $t->timestamps(); });
        Schema::create('contact_label_pivot', function (Blueprint $t) { $t->unsignedBigInteger('contact_id'); $t->unsignedBigInteger('contact_label_id'); });
        Schema::create('staff_account_access', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('account_type'); $t->unsignedBigInteger('account_id'); });
        // auto-assign off: a new lead stays with whoever it was given to, the routing engine is not involved
        Schema::create('lead_assignment_rules', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->boolean('auto_assign_enabled')->default(false); $t->string('auto_assign_run_mode')->nullable(); $t->timestamps(); });
        Schema::create('listing_sales', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('lead_id')->nullable(); $t->decimal('amount', 12, 2)->default(0); $t->date('sold_at')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('message_logs', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('company_id')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('lead_assignments', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('staff_id')->nullable(); $t->timestamps(); });
        Schema::create('listings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('title')->nullable(); $t->decimal('price', 12, 2)->default(0); $t->timestamps(); $t->softDeletes(); });
    }

    protected function crmContact(int $companyId, string $phone = '919800000001', string $name = 'Ravi'): int
    {
        return DB::table('contacts')->insertGetId(['company_id' => $companyId, 'phone' => $phone, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function crmLead(int $companyId, int $contactId, ?int $assignedTo = null, string $stage = 'new'): int
    {
        return DB::table('leads')->insertGetId([
            'company_id' => $companyId, 'contact_id' => $contactId, 'assigned_to' => $assignedTo, 'stage' => $stage, 'priority' => 'medium', 'source' => 'manual',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A live access token for `$u`; returns the plain bearer. */
    protected function bearerFor(User $u, array $scopes = ['teamzo.read', 'teamzo.write']): string
    {
        $plain = 'tzm_' . bin2hex(random_bytes(24));
        McpOAuthGrant::forceCreate([
            'user_id' => $u->id, 'company_id' => $u->company_id, 'client_id' => 'c1', 'client_name' => 'Claude', 'scopes' => $scopes,
            'access_hash' => McpOAuthService::hash($plain), 'access_expires_at' => now()->addHour(),
        ]);
        return $plain;
    }

    /** POST tools/call to /mcp. */
    protected function callTool(string $bearer, string $tool, array $args = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $bearer])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]]);
    }

    /** The decoded JSON a tool returned. */
    protected function toolJson(TestResponse $r): array
    {
        $r->assertOk();
        $this->assertNotTrue($r->json('result.isError'), (string) $r->json('result.content.0.text'));
        return json_decode((string) $r->json('result.content.0.text'), true);
    }

    protected function toolError(TestResponse $r): string
    {
        $r->assertOk();
        $this->assertTrue($r->json('result.isError'), 'expected an error result, got ' . (string) $r->json('result.content.0.text'));
        return (string) $r->json('result.content.0.text');
    }
}
