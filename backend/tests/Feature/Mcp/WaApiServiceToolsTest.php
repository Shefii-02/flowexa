<?php

namespace Tests\Feature\Mcp;

use App\Models\Company;
use App\Models\User;
use App\Modules\WaChat\Models\WahaSession;
use App\Modules\WaChat\Services\WaChatBilling;
use App\Modules\WaChat\Services\WaChatSendService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** The WA Chat API Service tools (status, APIs, logs, settings, test send, export history) over real /mcp calls. */
class WaApiServiceToolsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;
    private int $other;
    private User $admin;
    private int $sessA;
    private int $sessB;
    private int $otherSess;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.open_wa.base_url' => 'http://gw.test/api']);
        $this->createCrmTables();
        Schema::table('companies', function (Blueprint $t) {
            $t->string('wa_chat_token')->nullable(); $t->timestamp('wa_chat_token_expires_at')->nullable();
        });
        Schema::create('openwa_sessions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('session_name'); $t->string('display_name')->nullable(); $t->string('requested_name')->nullable();
            $t->string('phone')->nullable(); $t->string('status')->nullable(); $t->string('webhook_url')->nullable(); $t->string('engine')->nullable();
            $t->timestamp('last_seen_at')->nullable(); $t->timestamp('gateway_created_at')->nullable(); $t->string('session_token')->nullable(); $t->timestamps();
        });

        Schema::create('openwa_otp_services', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('api_token')->nullable(); $t->timestamp('api_token_created_at')->nullable(); $t->boolean('is_active')->default(false);
            $t->json('allowed_domains')->nullable(); $t->json('allowed_packages')->nullable(); $t->boolean('allow_non_browser')->default(false); $t->json('allowed_ips')->nullable();
            $t->boolean('require_signature')->default(false); $t->text('signing_secret')->nullable(); $t->integer('rate_per_minute')->default(0); $t->integer('max_per_phone_hour')->default(0);
            $t->integer('otp_expiry_minutes')->nullable(); $t->integer('otp_length')->nullable(); $t->text('otp_message_template')->nullable(); $t->string('session_id')->nullable();
            $t->string('delivery_channel')->nullable(); $t->unsignedBigInteger('wa_phone_number_id')->nullable(); $t->timestamps();
        });
        Schema::create('openwa_otp_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('service_id'); $t->unsignedBigInteger('config_id')->nullable(); $t->string('session_id')->nullable();
            $t->string('phone')->nullable(); $t->string('action'); $t->string('ip_address')->nullable(); $t->string('domain')->nullable(); $t->integer('response_ms')->nullable(); $t->timestamps();
        });
        Schema::create('openwa_api_configs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('kind'); $t->string('name'); $t->unsignedBigInteger('prebuilt_template_id')->nullable(); $t->text('custom_content')->nullable();
            $t->integer('otp_length')->nullable(); $t->integer('otp_expiry_minutes')->nullable(); $t->integer('max_attempts')->nullable(); $t->string('session_id')->nullable();
            $t->string('file_url')->nullable(); $t->string('filename')->nullable(); $t->text('caption')->nullable(); $t->boolean('is_active')->default(true); $t->integer('sort_order')->default(0); $t->timestamps();
        });
        Schema::create('wallets', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->bigInteger('balance')->default(0); $t->timestamps(); });
        $plan = $this->makePlan(['wa_chat', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->other = $this->makeCompany($plan);
        DB::table('companies')->where('id', $this->company)->update(['wa_chat_token' => 'key-mine']);
        DB::table('companies')->where('id', $this->other)->update(['wa_chat_token' => 'key-theirs']);
        $this->sessA = $this->waSession($this->company, 'sess-a', 'Sales line');
        $this->sessB = $this->waSession($this->company, 'sess-b', 'Support line');
        $this->otherSess = $this->waSession($this->other, 'sess-x', 'Their line');
        $this->admin = $this->makeUser($this->company, 'manager', ['wa_chat.api_keys.view', 'wa_chat.api_keys.manage', 'reports.manage']);
    }

    private function waSession(int $companyId, string $name, string $display): int
    {
        return DB::table('openwa_sessions')->insertGetId(['company_id' => $companyId, 'session_name' => $name, 'display_name' => $display, 'status' => 'connected', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Staff who may only see `$sessionIds` (StaffAccountAccess rows, no view_all). */
    private function narrowStaff(array $sessionIds): User
    {
        $u = $this->makeUser($this->company, 'agent', ['wa_chat.chats.view', 'wa_chat.chats.manage']);
        foreach ($sessionIds as $id) {
            DB::table('staff_account_access')->insert(['user_id' => $u->id, 'account_type' => 'wa_session', 'account_id' => $id]);
        }
        return $u;
    }

    public function test_status_never_shows_the_token_or_secret_and_reports_wallet(): void
    {
        DB::table('openwa_otp_services')->insert(['company_id' => $this->company, 'api_token' => 'SECRET-TOKEN-123', 'is_active' => true, 'rate_per_minute' => 30, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('openwa_api_configs')->insert(['company_id' => $this->company, 'kind' => 'auth', 'name' => 'Login OTP', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('wallets')->insert(['company_id' => $this->company, 'balance' => 20985, 'created_at' => now(), 'updated_at' => now()]);

        $res = $this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'get_api_service_status');
        $out = $this->toolJson($res);

        $this->assertTrue($out['active']);
        $this->assertTrue($out['has_api_token']);
        $this->assertSame(30, $out['rate_per_minute']);
        $this->assertSame(20985, $out['wallet_balance']);
        $this->assertSame(1, $out['apis']['auth']['total']);
        $this->assertStringNotContainsString('SECRET-TOKEN-123', json_encode($res->json()));
    }

    public function test_logs_mask_phone_numbers_and_stay_in_this_company(): void
    {
        $mine = DB::table('openwa_otp_services')->insertGetId(['company_id' => $this->company, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $theirs = DB::table('openwa_otp_services')->insertGetId(['company_id' => $this->other, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('openwa_otp_logs')->insert([
            ['company_id' => $this->company, 'service_id' => $mine, 'phone' => '919800000001', 'action' => 'sent', 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $this->other, 'service_id' => $theirs, 'phone' => '919811111111', 'action' => 'sent', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'get_api_service_logs'));

        $this->assertSame(1, $out['total']);
        $this->assertStringNotContainsString('919800000001', json_encode($out));
        $this->assertStringContainsString('•', $out['items'][0]['phone']);
    }

    public function test_update_settings_needs_write_scope_and_saves_through_the_portal_rules(): void
    {
        $this->assertStringContainsString('changes', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'update_api_service_settings', ['is_active' => true]))));

        $t = $this->bearerFor($this->admin, ['teamzo.write']);
        $out = $this->toolJson($this->callTool($t, 'update_api_service_settings', ['is_active' => true, 'rate_per_minute' => 60, 'allowed_ips' => ['203.0.113.0/24']]));
        $this->assertTrue($out['active']);
        $this->assertSame(['203.0.113.0/24'], $out['allowed_ips']);

        // the portal's own IP validation applies
        $this->assertStringContainsString('not a valid IP', $this->toolError($this->callTool($t, 'update_api_service_settings', ['allowed_ips' => ['not-an-ip']])));
        $this->assertSame('Give at least one setting to change.', $this->toolError($this->callTool($t, 'update_api_service_settings', [])));
    }

    public function test_test_send_needs_the_send_scope_and_a_valid_phone(): void
    {
        Http::fake();
        $this->assertStringContainsString('send', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']), 'test_api_send', ['phone' => '919800000001']))));
        $this->assertStringContainsString('country code', $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.send']), 'test_api_send', ['phone' => '12'])));
        Http::assertNothingSent();
    }

    public function test_export_history_is_limited_to_this_company(): void
    {
        Schema::create('openwa_export_jobs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('created_by')->nullable(); $t->string('export_type'); $t->string('session_id')->nullable();
            $t->json('filters')->nullable(); $t->string('status')->default('done'); $t->string('file_url')->nullable(); $t->integer('row_count')->nullable(); $t->text('error_message')->nullable(); $t->timestamps();
        });
        DB::table('openwa_export_jobs')->insert([
            ['company_id' => $this->company, 'export_type' => 'chats', 'row_count' => 40, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $this->other, 'export_type' => 'groups', 'row_count' => 9, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'list_export_history'));

        $this->assertSame(1, $out['total']);
        $this->assertSame('chats', $out['items'][0]['type']);
    }
}
