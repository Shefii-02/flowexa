<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\WaChat\Exceptions\WaChatGatewayException;
use App\Modules\WaChat\Models\WahaSession;
use App\Modules\WaChat\Services\WaChatInboxService;
use App\Services\Mobile\SalesTeam\SalesTeamLists;
use App\Services\Mobile\SalesTeam\TeamActions;
use App\Services\Mobile\SalesTeam\TeamInbox;
use App\Services\Mobile\SalesTeam\TeamScope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Mcp\BuildsCrmTables;
use Tests\Feature\Mcp\BuildsGateTables;
use Tests\TestCase;

/** The Team Home panel parts: no-owner / absent-staff leads, the actions block and the inbox unread counts. */
class SalesTeamPanelPartsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $co;
    private User $head;
    private User $in;
    private User $absent;
    private int $contact;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createCrmTables();
        Schema::create('hr_attendance', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->date('work_date'); $t->timestamp('clock_in_at')->nullable(); $t->timestamps(); });
        Schema::create('wa_phone_numbers', function (Blueprint $t) { $t->id(); $t->string('label')->nullable(); $t->string('display_number')->nullable(); });
        Schema::create('wa_conversations', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('wa_phone_number_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->integer('unread_count')->default(0); });
        Schema::create('instagram_accounts', function (Blueprint $t) { $t->id(); $t->string('channel'); $t->string('username')->nullable(); });
        Schema::create('instagram_conversations', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('instagram_account_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->integer('unread_count')->default(0); });
        Schema::create('chat_widgets', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name')->nullable(); });
        Schema::create('widget_conversations', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('chat_widget_id'); $t->unsignedBigInteger('lead_id')->nullable(); $t->string('case_status')->default('open'); });

        $this->co = $this->makeCompany($this->makePlan(null));
        $this->head = $this->makeUser($this->co, 'owner');
        $this->in = $this->makeUser($this->co, 'staff');
        $this->absent = $this->makeUser($this->co, 'staff');
        $this->contact = $this->crmContact($this->co);
        foreach ([$this->head, $this->in] as $present) {   // the owner and one salesperson clocked in; the other did not
            DB::table('hr_attendance')->insert(['company_id' => $this->co, 'user_id' => $present->id, 'work_date' => today()->toDateString(), 'clock_in_at' => now()->toDateTimeString()]);
        }
    }

    private function ids(string $kind): array
    {
        return collect(SalesTeamLists::for($kind)->page($this->head, Request::create('/', 'GET'))['items'])->pluck('id')->sort()->values()->all();
    }

    public function test_no_owner_lists_every_unowned_lead_even_lost_ones_and_absent_leads_lists_open_leads_of_people_not_in(): void
    {
        $waiting = $this->crmLead($this->co, $this->contact, null);
        $lostNoOwner = $this->crmLead($this->co, $this->contact, null, 'lost');
        $this->crmLead($this->co, $this->contact, $this->in->id);                    // owner is in today
        $mine = $this->crmLead($this->co, $this->contact, $this->absent->id);        // owner is absent: open
        $this->crmLead($this->co, $this->contact, $this->absent->id, 'enrolled');    // absent but closed: nothing to move
        $this->crmLead($this->co, $this->contact, $this->absent->id, 'lost');

        $this->assertSame([$waiting, $lostNoOwner], $this->ids('no_owner'));
        $this->assertSame([$mine], $this->ids('absent_leads'));
        $this->assertSame([$this->absent->id], TeamScope::for($this->head)->absentIds());
    }

    public function test_the_actions_block_lists_what_needs_doing_biggest_first(): void
    {
        $a = TeamActions::build(['unassigned' => 8, 'absent_staff_leads' => 21, 'absent_followups' => 0, 'overdue' => 3, 'pending' => 0]);

        $this->assertSame(['absent_leads', 'unassigned', 'overdue'], array_column(array_filter($a, fn ($x) => $x['needed']), 'key'));
        $this->assertSame('/sales/team/absent_leads', $a[0]['list']);
        $this->assertSame('reassign', $a[0]['action']);
        $this->assertSame('auto_assign', $a[1]['action']);
        $this->assertSame('none', collect($a)->firstWhere('key', 'pending')['severity']);
        $this->assertCount(5, $a, 'every action is listed so the app can show it as done');
    }

    private function stubGateway(array $bySession, bool $down = false): void
    {
        $s1 = new WahaSession(); $s1->id = 1; $s1->session_name = 'sales-1'; $s1->display_name = 'Sales line';
        $s2 = new WahaSession(); $s2->id = 2; $s2->session_name = 'quiet'; $s2->display_name = 'Quiet line';
        $this->mock(WaChatInboxService::class, function ($m) use ($bySession, $down, $s1, $s2) {
            $m->shouldReceive('visibleSessions')->andReturn(collect([$s1, $s2]));
            $down ? $m->shouldReceive('chats')->andThrow(new WaChatGatewayException('Could not reach the WhatsApp gateway.', 502))
                  : $m->shouldReceive('chats')->andReturnUsing(fn ($co, $s) => $bySession[$s->id] ?? []);
        });
    }

    public function test_inbox_unread_counts_every_channel_for_the_whole_team(): void
    {
        $this->stubGateway([1 => [['unreadCount' => 3], ['unreadCount' => 2], ['unreadCount' => 0]], 2 => [['unreadCount' => 0]]]);
        DB::table('wa_phone_numbers')->insert(['id' => 1, 'label' => 'Main number']);
        DB::table('wa_conversations')->insert([
            ['company_id' => $this->co, 'wa_phone_number_id' => 1, 'assigned_to' => $this->in->id, 'unread_count' => 4],
            ['company_id' => $this->co, 'wa_phone_number_id' => 1, 'assigned_to' => null, 'unread_count' => 1],
            ['company_id' => $this->co, 'wa_phone_number_id' => 1, 'assigned_to' => $this->in->id, 'unread_count' => 0],   // read: not counted
        ]);
        DB::table('instagram_accounts')->insert([['id' => 1, 'channel' => 'instagram', 'username' => 'shop'], ['id' => 2, 'channel' => 'facebook', 'username' => 'Shop page']]);
        $lead = $this->crmLead($this->co, $this->contact, $this->in->id);
        DB::table('instagram_conversations')->insert([
            ['company_id' => $this->co, 'instagram_account_id' => 1, 'lead_id' => $lead, 'unread_count' => 2],
            ['company_id' => $this->co, 'instagram_account_id' => 2, 'lead_id' => $lead, 'unread_count' => 7],
        ]);
        DB::table('chat_widgets')->insert(['id' => 1, 'company_id' => $this->co, 'name' => 'Pricing page']);
        DB::table('widget_conversations')->insert([['chat_widget_id' => 1, 'lead_id' => null, 'case_status' => 'unread'], ['chat_widget_id' => 1, 'lead_id' => null, 'case_status' => 'attended']]);

        $inbox = app(TeamInbox::class)->summary($this->head, TeamScope::for($this->head));
        $by = collect($inbox['channels'])->keyBy('key');

        $this->assertSame(['wa_chat', 'wa_cloud', 'instagram', 'messenger', 'widget'], array_keys($by->all()));
        $this->assertSame(5, $by['wa_chat']['unread']);
        $this->assertSame(2, $by['wa_chat']['chats']);
        $this->assertSame('Sales line', $by['wa_chat']['sources'][0]['label']);
        $this->assertCount(1, $by['wa_chat']['sources'], 'a session with nothing unread is left out');
        $this->assertSame(5, $by['wa_cloud']['unread']);       // 4 + 1 (an owner sees unassigned ones too)
        $this->assertSame(2, $by['wa_cloud']['chats']);
        $this->assertSame('Main number', $by['wa_cloud']['sources'][0]['label']);
        $this->assertSame(2, $by['instagram']['unread']);
        $this->assertSame(7, $by['messenger']['unread']);
        $this->assertSame(1, $by['widget']['unread']);
        $this->assertSame('conversations', $by['widget']['unit']);
        $this->assertSame('messages', $by['wa_cloud']['unit']);
        $this->assertSame(5 + 5 + 2 + 7 + 1, $inbox['total_unread']);
        $this->assertTrue($by->every(fn ($c) => $c['available']));
    }

    public function test_a_down_gateway_marks_wa_chat_unavailable_without_losing_the_other_channels(): void
    {
        $this->stubGateway([], true);
        DB::table('wa_conversations')->insert(['company_id' => $this->co, 'wa_phone_number_id' => null, 'assigned_to' => $this->in->id, 'unread_count' => 6]);

        $by = collect(app(TeamInbox::class)->build($this->head, TeamScope::for($this->head))['channels'])->keyBy('key');

        $this->assertFalse($by['wa_chat']['available']);
        $this->assertSame(0, $by['wa_chat']['unread']);
        $this->assertTrue($by['wa_cloud']['available']);
        $this->assertSame(6, $by['wa_cloud']['unread']);
    }

    public function test_a_missing_table_makes_only_that_channel_unavailable(): void
    {
        $this->stubGateway([]);
        Schema::drop('widget_conversations');

        $by = collect(app(TeamInbox::class)->build($this->head, TeamScope::for($this->head))['channels'])->keyBy('key');

        $this->assertFalse($by['widget']['available']);
        $this->assertTrue($by['instagram']['available']);
    }

    public function test_the_inbox_is_cached_for_a_minute_so_the_panel_does_not_ask_the_gateway_every_time(): void
    {
        $this->stubGateway([1 => [['unreadCount' => 2]]]);
        $scope = TeamScope::for($this->head);
        $first = app(TeamInbox::class)->summary($this->head, $scope);
        DB::table('wa_conversations')->insert(['company_id' => $this->co, 'wa_phone_number_id' => null, 'assigned_to' => $this->in->id, 'unread_count' => 9]);

        $this->assertSame($first, app(TeamInbox::class)->summary($this->head, $scope), 'second call is served from the cache');
        Cache::flush();
        $this->assertSame($first['total_unread'] + 9, app(TeamInbox::class)->summary($this->head, $scope)['total_unread']);
    }
}
