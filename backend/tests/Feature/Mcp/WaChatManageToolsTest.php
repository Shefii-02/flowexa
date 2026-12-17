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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Sessions, media, read, groups and assign tools over real /mcp calls. The open-wa gateway is always faked. */
class WaChatManageToolsTest extends TestCase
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

        $plan = $this->makePlan(['wa_chat', 'ai_connector']);
        $this->company = $this->makeCompany($plan);
        $this->other = $this->makeCompany($plan);
        DB::table('companies')->where('id', $this->company)->update(['wa_chat_token' => 'key-mine']);
        DB::table('companies')->where('id', $this->other)->update(['wa_chat_token' => 'key-theirs']);
        $this->sessA = $this->waSession($this->company, 'sess-a', 'Sales line');
        $this->sessB = $this->waSession($this->company, 'sess-b', 'Support line');
        $this->otherSess = $this->waSession($this->other, 'sess-x', 'Their line');
        $this->admin = $this->makeUser($this->company, 'manager', ['wa_chat.chats.view', 'wa_chat.chats.manage', 'wa_chat.sessions.view', 'wa_chat.sessions.manage', 'wa_chat.sessions.view_all']);
    }

    private function waSession(int $companyId, string $name, string $display): int
    {
        return DB::table('openwa_sessions')->insertGetId(['company_id' => $companyId, 'session_name' => $name, 'display_name' => $display, 'status' => 'connected', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Staff who may only see `$sessionIds` (StaffAccountAccess rows, no view_all). */
    private function narrowStaff(array $sessionIds, array $extra = []): User
    {
        $u = $this->makeUser($this->company, 'agent', array_merge(['wa_chat.chats.view', 'wa_chat.chats.manage'], $extra));
        foreach ($sessionIds as $id) {
            DB::table('staff_account_access')->insert(['user_id' => $u->id, 'account_type' => 'wa_session', 'account_id' => $id]);
        }
        return $u;
    }

    public function test_list_sessions_shows_live_status_with_the_company_key(): void
    {
        Http::fake(['gw.test/api/sessions' => Http::response(['data' => [['id' => 'sess-a', 'status' => 'ready'], ['id' => 'sess-b', 'status' => 'disconnected'], ['id' => 'sess-x', 'status' => 'ready']]])]);

        $out = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'list_sessions'));

        $this->assertCount(2, $out['items']);   // never the other company's number
        $byName = collect($out['items'])->keyBy('name');
        $this->assertTrue($byName['Sales line']['connected']);
        $this->assertFalse($byName['Support line']['connected']);
        Http::assertSent(fn (HttpRequest $r) => $r->header('X-API-Key') === ['key-mine']);
    }

    public function test_mark_read_posts_the_chat_and_hides_other_companys_session(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/chats/read' => Http::response(['success' => true])]);
        $t = $this->bearerFor($this->admin, ['teamzo.write']);

        $out = $this->toolJson($this->callTool($t, 'mark_conversation_read', ['conversation_id' => "{$this->sessA}:919800000001@c.us"]));
        $this->assertTrue($out['read']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sessions/sess-a/chats/read') && $r['chatId'] === '919800000001@c.us');

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'mark_conversation_read', ['conversation_id' => "{$this->otherSess}:919800000001@c.us"])));
    }

    public function test_send_media_needs_the_send_scope_and_refuses_private_links(): void
    {
        Http::fake();
        $args = ['type' => 'document', 'url' => 'https://127.0.0.1/a.pdf', 'conversation_id' => "{$this->sessA}:919800000001@c.us"];

        $this->assertStringContainsString('send', strtolower($this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.read', 'teamzo.write']), 'send_whatsapp_media', $args))));
        $this->assertStringContainsString('not a public address', $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.send']), 'send_whatsapp_media', $args)));
        $this->assertStringContainsString('https', $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.send']), 'send_whatsapp_media', ['url' => 'http://8.8.8.8/a.pdf'] + $args)));
        Http::assertNothingSent();
    }

    public function test_group_invite_link_resets_through_the_company_key_only(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/groups/*/invite-code/revoke' => Http::response(['inviteCode' => 'NEW', 'inviteLink' => 'https://chat.whatsapp.com/NEW'])]);
        $t = $this->bearerFor($this->admin, ['teamzo.write']);
        $gid = '120363012345678901@g.us';

        $out = $this->toolJson($this->callTool($t, 'group_invite_link', ['session_id' => $this->sessA, 'group_id' => $gid, 'action' => 'reset']));
        $this->assertSame('https://chat.whatsapp.com/NEW', $out['invite_link']);
        $this->assertTrue($out['reset']);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->header('X-API-Key') === ['key-mine']);

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'group_invite_link', ['session_id' => $this->otherSess, 'group_id' => $gid])));
        $this->assertStringContainsString('group', strtolower($this->toolError($this->callTool($t, 'group_invite_link', ['session_id' => $this->sessA, 'group_id' => 'not-a-group']))));
    }

    public function test_group_admin_refusal_is_explained(): void
    {
        Http::fake(['gw.test/api/sessions/sess-a/groups/*/invite-code' => Http::response(['message' => 'forbidden'], 403)]);

        $err = $this->toolError($this->callTool($this->bearerFor($this->admin, ['teamzo.write']), 'group_invite_link', ['session_id' => $this->sessA, 'group_id' => '120363012345678901@g.us']));

        $this->assertStringContainsString('not an admin', $err);
    }

    public function test_inbox_analytics_totals_only_visible_numbers_for_limited_staff(): void
    {
        Http::fake([
            'gw.test/api/stats/sessions/sess-a' => Http::response(['session' => ['name' => 'Sales line', 'status' => 'ready'], 'messages' => ['sent' => 10, 'received' => 20, 'today' => 3, 'failed' => 1], 'hourlyActivity' => [['hour' => 10, 'sent' => 5, 'received' => 9]], 'topChats' => [['chatId' => '919800000001@c.us', 'chatName' => 'Asha', 'count' => 7, 'lastActive' => '2026-12-17']]]),
            'gw.test/api/stats/sessions/sess-b' => Http::response(['session' => ['name' => 'Support line', 'status' => 'ready'], 'messages' => ['sent' => 100, 'received' => 200, 'today' => 30, 'failed' => 10]]),
        ]);

        $all = $this->toolJson($this->callTool($this->bearerFor($this->admin, ['teamzo.read']), 'get_inbox_analytics'));
        $this->assertSame(110, $all['overview']['messages_sent']);
        $this->assertSame(2, $all['overview']['numbers']);
        $this->assertSame(10, $all['busiest_hours'][0]['hour']);
        $this->assertStringNotContainsString('919800000001@', json_encode($all));   // the chat id is masked

        $staff = $this->narrowStaff([$this->sessA]);
        $one = $this->toolJson($this->callTool($this->bearerFor($staff, ['teamzo.read']), 'get_inbox_analytics'));
        $this->assertSame(10, $one['overview']['messages_sent']);
        $this->assertSame(1, $one['overview']['numbers']);
        $this->assertArrayNotHasKey('top_chats', $one);       // company-wide blocks are for people who see every number
        $this->assertArrayNotHasKey('busiest_hours', $one);
    }

    public function test_audit_log_is_filtered_to_the_staffs_numbers(): void
    {
        $rows = [
            'sess-a' => [['id' => 1, 'sessionId' => 'sess-a', 'severity' => 'error', 'message' => 'send failed', 'createdAt' => '2026-12-17T10:00:00Z', 'meta' => ['x' => 1]]],
            'sess-b' => [['id' => 2, 'sessionId' => 'sess-b', 'severity' => 'info', 'message' => 'connected', 'createdAt' => '2026-12-17T09:00:00Z']],
        ];
        Http::fake(['gw.test/api/audit*' => fn (HttpRequest $r) => Http::response(['data' => $rows[$r['sessionId']] ?? []])]);
        $staff = $this->narrowStaff([$this->sessA], ['wa_chat.sessions.view']);

        $out = $this->toolJson($this->callTool($this->bearerFor($staff, ['teamzo.read']), 'get_wa_chat_audit_log'));

        $this->assertSame(1, $out['total']);
        $this->assertSame('send failed', $out['items'][0]['message']);
        $this->assertArrayNotHasKey('meta', $out['items'][0]);   // nested data is not passed on
    }

    private function exportTable(): void
    {
        Schema::create('openwa_export_jobs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('created_by')->nullable(); $t->string('export_type'); $t->string('session_id')->nullable();
            $t->json('filters')->nullable(); $t->string('status')->default('processing'); $t->string('file_url')->nullable(); $t->integer('row_count')->nullable(); $t->text('error_message')->nullable(); $t->timestamps();
        });
    }

    public function test_label_export_starts_a_job_for_my_number_only(): void
    {
        $this->exportTable();
        Queue::fake();
        $u = $this->makeUser($this->company, 'exporter', ['reports.manage']);
        $t = $this->bearerFor($u, ['teamzo.write']);

        $out = $this->toolJson($this->callTool($t, 'export_wa_data', ['session_id' => $this->sessA, 'type' => 'label_chats', 'label_id' => 'L7']));
        $this->assertSame('label_chats', $out['type']);
        $job = DB::table('openwa_export_jobs')->first();
        $this->assertSame('sess-a', $job->session_id);                       // our id was mapped to the gateway name
        $this->assertSame(['label_id' => 'L7'], json_decode($job->filters, true));
        Queue::assertPushed(\App\Modules\WaChat\Jobs\RunWaExport::class);

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'export_wa_data', ['session_id' => $this->otherSess, 'type' => 'chats'])));
        $this->assertStringContainsString('label_id', $this->toolError($this->callTool($t, 'export_wa_data', ['session_id' => $this->sessA, 'type' => 'label_chats'])));
        $this->assertStringContainsString('already running', $this->toolError($this->callTool($t, 'export_wa_data', ['session_id' => $this->sessA, 'type' => 'contacts'])));   // one at a time
    }

    public function test_export_needs_the_reports_permission(): void
    {
        $this->exportTable();
        $noReports = $this->narrowStaff([$this->sessA]);

        $this->assertNotSame('', $this->toolError($this->callTool($this->bearerFor($noReports, ['teamzo.write']), 'export_wa_data', ['session_id' => $this->sessA, 'type' => 'chats'])));
        $this->assertSame(0, DB::table('openwa_export_jobs')->count());
    }

    public function test_export_file_link_only_for_my_finished_exports(): void
    {
        $this->exportTable();
        $mine = DB::table('openwa_export_jobs')->insertGetId(['company_id' => $this->company, 'export_type' => 'chat_list', 'status' => 'done', 'file_url' => 'https://files.test/e.csv', 'row_count' => 12, 'created_at' => now(), 'updated_at' => now()]);
        $theirs = DB::table('openwa_export_jobs')->insertGetId(['company_id' => $this->other, 'export_type' => 'chat_list', 'status' => 'done', 'file_url' => 'https://files.test/x.csv', 'row_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $u = $this->makeUser($this->company, 'exporter', ['reports.manage']);
        $t = $this->bearerFor($u, ['teamzo.write']);

        $out = $this->toolJson($this->callTool($t, 'get_export_file', ['export_id' => $mine]));
        $this->assertSame('https://files.test/e.csv', $out['file_url']);
        $this->assertSame(12, $out['rows']);
        $this->assertNotSame('', $this->toolError($this->callTool($t, 'get_export_file', ['export_id' => $theirs])));
    }

    public function test_list_labels_counts_chats_and_conversations_filter_by_label(): void
    {
        Http::fake([
            'gw.test/api/sessions/sess-a/labels/5/chats' => Http::response([['id' => '919800000001@c.us']]),
            'gw.test/api/sessions/sess-a/labels' => Http::response([['id' => '5', 'name' => 'Fee enquiry', 'hexColor' => '#00ff00']]),
            'gw.test/api/sessions/sess-a/chats' => Http::response([
                ['id' => '919800000001@c.us', 'name' => 'Asha', 'timestamp' => 1765000000], ['id' => '919800000002@c.us', 'name' => 'Bob', 'timestamp' => 1765000100],
            ]),
        ]);
        $t = $this->bearerFor($this->admin, ['teamzo.read']);

        $labels = $this->toolJson($this->callTool($t, 'list_labels', ['session_id' => $this->sessA]));
        $this->assertSame('Fee enquiry', $labels['items'][0]['name']);
        $this->assertSame(1, $labels['items'][0]['chat_count']);

        $only = $this->toolJson($this->callTool($t, 'list_conversations', ['session_id' => $this->sessA, 'label_id' => '5']));
        $this->assertSame(1, $only['total']);
        $this->assertSame('Asha', $only['items'][0]['name']);
        $this->assertSame([['id' => '5', 'name' => 'Fee enquiry']], $only['items'][0]['labels']);

        $all = $this->toolJson($this->callTool($t, 'list_conversations', ['session_id' => $this->sessA, 'with_labels' => true]));
        $this->assertSame(2, $all['total']);
        $bob = collect($all['items'])->firstWhere('name', 'Bob');
        $this->assertSame([], $bob['labels']);

        $plain = $this->toolJson($this->callTool($t, 'list_conversations', ['session_id' => $this->sessA]));
        $this->assertArrayNotHasKey('labels', $plain['items'][0]);   // labels only on request: no extra gateway calls by default
    }

    public function test_label_export_job_builds_the_csv_from_the_gateway(): void
    {
        $this->exportTable();
        Http::fake(['gw.test/api/sessions/sess-a/labels/L7/chats' => Http::response([['id' => '919800000001@c.us', 'name' => 'Asha', 'isGroup' => false, 'kind' => 'individual', 'unreadCount' => 1, 'lastMessage' => 'hi']])]);
        $id = DB::table('openwa_export_jobs')->insertGetId(['company_id' => $this->company, 'export_type' => 'label_chats', 'session_id' => 'sess-a', 'filters' => json_encode(['label_id' => 'L7']), 'status' => 'processing', 'created_at' => now(), 'updated_at' => now()]);

        $job = new \App\Modules\WaChat\Jobs\RunWaExport($id);
        $m = new \ReflectionMethod($job, 'build');
        $m->setAccessible(true);
        [$csv, $rows, $slug] = $m->invoke($job, \App\Modules\WaChat\Models\WaExportJob::find($id));

        $this->assertSame(1, $rows);
        $this->assertSame('label_chats', $slug);
        $this->assertStringContainsString('"L7","919800000001@c.us","Asha"', $csv);
        Http::assertSent(fn (HttpRequest $r) => $r->header('X-API-Key') === ['key-mine']);
    }

    public function test_chat_export_without_a_number_lists_mine_to_choose_from(): void
    {
        $this->exportTable();
        $u = $this->makeUser($this->company, 'exporter', ['reports.manage']);

        $out = $this->toolJson($this->callTool($this->bearerFor($u, ['teamzo.write']), 'export_wa_data', ['type' => 'chats']));

        $this->assertSame([$this->sessA, $this->sessB], array_column($out['choose_sessions'], 'session_id'));   // never the other company's number
        $this->assertSame(0, DB::table('openwa_export_jobs')->count());
    }

    public function test_chat_export_over_several_numbers_makes_one_combined_job(): void
    {
        $this->exportTable();
        Queue::fake();
        $u = $this->makeUser($this->company, 'exporter', ['reports.manage']);
        $t = $this->bearerFor($u, ['teamzo.write']);

        $out = $this->toolJson($this->callTool($t, 'export_wa_data', ['type' => 'chats', 'session_ids' => [$this->sessA, $this->sessB]]));
        $this->assertSame(['Sales line', 'Support line'], $out['sessions']);
        $job = DB::table('openwa_export_jobs')->first();
        $f = json_decode($job->filters, true);
        $this->assertSame(['sess-a', 'sess-b'], $f['session_ids']);
        $this->assertTrue($f['resolve_hidden']);   // real numbers are looked up unless the person says not to

        $this->assertSame('Not found.', $this->toolError($this->callTool($t, 'export_wa_data', ['type' => 'chats', 'session_ids' => [$this->sessA, $this->otherSess]])));
        $this->assertStringContainsString('one number', $this->toolError($this->callTool($t, 'export_wa_data', ['type' => 'contacts', 'session_ids' => [$this->sessA, $this->sessB]])));
    }

    public function test_chat_export_job_separates_visible_hidden_and_real_numbers(): void
    {
        $this->exportTable();
        DB::table('contacts')->insert(['company_id' => $this->company, 'name' => 'Known', 'phone' => '919800000009', 'wa_id' => '1111111111@lid', 'created_at' => now(), 'updated_at' => now()]);
        Http::fake([
            'gw.test/api/sessions/sess-a/chats' => Http::response([
                ['id' => '919800000001@c.us', 'name' => 'Asha', 'isGroup' => false, 'unreadCount' => 2, 'lastMessage' => 'hi'],
                ['id' => '1111111111@lid', 'name' => 'Known', 'isGroup' => false],
                ['id' => '2222222222@lid', 'name' => 'Live', 'isGroup' => false],
                ['id' => '3333333333@lid', 'name' => 'Stays hidden', 'isGroup' => false],
                ['id' => '120363000000000001@g.us', 'name' => 'Class group', 'isGroup' => true],
            ]),
            'gw.test/api/sessions/sess-a/contacts/2222222222%40lid/phone' => Http::response(['phone' => '+91 98000 00002']),
            'gw.test/api/sessions/sess-a/contacts/3333333333%40lid/phone' => Http::response(['message' => 'unknown'], 404),
        ]);
        $id = DB::table('openwa_export_jobs')->insertGetId(['company_id' => $this->company, 'export_type' => 'chat_list', 'session_id' => 'sess-a',
            'filters' => json_encode(['session_ids' => ['sess-a'], 'resolve_hidden' => true]), 'status' => 'processing', 'created_at' => now(), 'updated_at' => now()]);

        $job = new \App\Modules\WaChat\Jobs\RunWaExport($id);
        $m = new \ReflectionMethod($job, 'build');
        $m->setAccessible(true);
        [$csv, $rows] = $m->invoke($job, \App\Modules\WaChat\Models\WaExportJob::find($id));

        $this->assertSame(5, $rows);
        $this->assertStringContainsString('"Sales line","919800000001@c.us","Asha","person","visible","919800000001","","2"', $csv);
        $this->assertStringContainsString('"1111111111@lid","Known","person","resolved","919800000009","1111111111@lid"', $csv);   // from a contact we already hold
        $this->assertStringContainsString('"2222222222@lid","Live","person","resolved","919800000002","2222222222@lid"', $csv);   // looked up live
        $this->assertStringContainsString('"3333333333@lid","Stays hidden","person","hidden","","3333333333@lid"', $csv);
        $this->assertStringContainsString('"Class group","group","n/a"', $csv);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '2222222222') && $r->header('X-API-Key') === ['key-mine']);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '1111111111%40lid/phone'));   // a number we already hold is never looked up again
    }
}
