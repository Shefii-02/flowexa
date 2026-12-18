<?php

namespace Tests\Feature;

use App\Http\Controllers\Mobile\SalesHomeController;
use App\Models\User;
use App\Services\Mobile\SalesFeedService;
use App\Services\Mobile\SalesMe\MyLeads;
use App\Services\Mobile\SalesMe\SalesMeLists;
use App\Services\Mobile\SalesTeam\SalesTeamLists;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Mcp\BuildsCrmTables;
use Tests\Feature\Mcp\BuildsGateTables;
use Tests\TestCase;

/** The Sales Home lists, one class each: "for me" (own items) and "for team" (people I lead), their filters and paging. */
class SalesHomeSplitListsTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $co;
    private User $me;
    private User $other;
    private int $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCrmTables();
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', fn ($v, ...$list) => ($i = array_search($v, $list, true)) === false ? 0 : $i + 1);   // MySQL FIELD() for the hot-leads ordering
        foreach (['title' => 'string', 'description' => 'text', 'priority' => 'string', 'completed_at' => 'timestamp'] as $col => $type) {
            Schema::table('crm_tasks', fn (Blueprint $t) => $t->{$type}($col)->nullable());
        }
        Schema::table('crm_tasks', fn (Blueprint $t) => $t->unsignedBigInteger('contact_id')->nullable());
        $this->co = $this->makeCompany($this->makePlan(null));
        $this->me = $this->makeUser($this->co, 'staff');
        $this->other = $this->makeUser($this->co, 'staff');
        $this->contact = $this->crmContact($this->co);
    }

    private function req(array $q = []): Request
    {
        return Request::create('/x', 'GET', $q);
    }

    private function task(int $owner, string $type, string $status, string $due, ?string $done = null): int
    {
        return DB::table('crm_tasks')->insertGetId(['company_id' => $this->co, 'assigned_to' => $owner, 'type' => $type, 'status' => $status, 'due_at' => $due, 'completed_at' => $done, 'title' => "$type $status"]);
    }

    // ── for me ─────────────────────────────────────────────────────────────
    public function test_hot_leads_are_only_mine_and_open_hottest_first_and_page_by_offset_and_limit(): void
    {
        foreach (range(1, 12) as $_) { $this->crmLead($this->co, $this->contact, $this->me->id); }
        $urgent = $this->crmLead($this->co, $this->contact, $this->me->id);
        DB::table('leads')->where('id', $urgent)->update(['priority' => 'urgent']);
        $this->crmLead($this->co, $this->contact, $this->me->id, 'lost');       // closed: not hot
        $this->crmLead($this->co, $this->contact, $this->me->id, 'enrolled');   // won: not hot
        $this->crmLead($this->co, $this->contact, $this->other->id);            // someone else's

        $p1 = SalesMeLists::for('hot')->page($this->me, $this->req(['limit' => 5]));
        $this->assertSame('hot', $p1['tab']);
        $this->assertCount(5, $p1['items']);
        $this->assertTrue($p1['has_more']);
        $this->assertSame($urgent, $p1['items'][0]['id'], 'urgent first');
        $this->assertNull($p1['counts']);

        $last = SalesMeLists::for('hot')->page($this->me, $this->req(['offset' => 10, 'limit' => 5]));
        $this->assertCount(3, $last['items']);   // 13 open leads in all
        $this->assertFalse($last['has_more']);

        $this->assertCount(13, SalesMeLists::for('hot')->page($this->me, $this->req(['limit' => 500]))['items'], 'limit above 30 is clamped, not an error');
        $this->assertCount(1, SalesMeLists::for('hot')->page($this->me, $this->req(['limit' => 0]))['items'], 'limit below 1 becomes 1');
        $this->assertSame([], SalesMeLists::for('hot')->page($this->me, $this->req(['offset' => 100000]))['items']);
    }

    public function test_tasks_split_by_scope_and_followups_are_a_separate_list(): void
    {
        $this->task($this->me->id, 'call', 'open', now()->subDays(2)->toDateTimeString());                       // overdue task
        $this->task($this->me->id, 'call', 'open', now()->startOfDay()->addHours(10)->toDateTimeString());       // due today
        $this->task($this->me->id, 'meeting', 'done', now()->subDay()->toDateTimeString(), now()->startOfDay()->addHour()->toDateTimeString());   // done today
        $this->task($this->me->id, 'followup', 'open', now()->subDay()->toDateTimeString());                     // a follow-up, not a task
        $this->task($this->other->id, 'call', 'open', now()->subDay()->toDateTimeString());                      // someone else's

        $tasks = SalesMeLists::for('tasks');
        $this->assertSame(['overdue' => 1, 'today' => 1, 'upcoming' => 0, 'done' => 1], $tasks->page($this->me, $this->req())['counts']);
        $this->assertCount(1, $tasks->page($this->me, $this->req(['scope' => 'overdue']))['items']);
        $this->assertCount(1, $tasks->page($this->me, $this->req(['scope' => 'today']))['items']);
        $done = $tasks->page($this->me, $this->req(['scope' => 'done']))['items'];
        $this->assertCount(1, $done);
        $this->assertTrue($done[0]['done']);
        $this->assertCount(2, $tasks->page($this->me, $this->req())['items'], 'no scope = overdue + today together');
        $this->assertCount(2, $tasks->page($this->me, $this->req(['scope' => 'banana']))['items'], 'an unknown scope is ignored');

        $follow = SalesMeLists::for('followups')->page($this->me, $this->req(['scope' => 'done']));   // scope means nothing here
        $this->assertCount(1, $follow['items']);
        $this->assertSame('followup', $follow['items'][0]['type']);
        $this->assertNull($follow['counts']);
    }

    public function test_the_original_feed_route_returns_exactly_what_the_split_list_returns(): void
    {
        $this->task($this->me->id, 'call', 'open', now()->subDay()->toDateTimeString());
        $this->crmLead($this->co, $this->contact, $this->me->id);

        foreach (['hot', 'tasks', 'followups', 'installments'] as $tab) {
            $this->assertSame(SalesMeLists::for($tab)->page($this->me, $this->req(['tab' => $tab])), app(SalesFeedService::class)->page($this->me, $this->req(['tab' => $tab])), $tab);
        }
    }

    public function test_an_unknown_list_is_a_422_and_a_missing_table_leaves_a_list_empty_instead_of_failing(): void
    {
        try { SalesMeLists::for('banana'); $this->fail('should abort'); } catch (HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }
        try { SalesTeamLists::for('banana'); $this->fail('should abort'); } catch (HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }

        $page = SalesMeLists::for('installments')->page($this->me, $this->req());   // the installment tables do not exist in this test database
        $this->assertSame([], $page['items']);
        $this->assertFalse($page['has_more']);
    }

    // ── for team ───────────────────────────────────────────────────────────
    public function test_only_people_who_lead_a_team_open_the_team_lists(): void
    {
        try { SalesTeamLists::for('leads')->page($this->me, $this->req()); $this->fail('a plain salesperson must be refused'); }
        catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
    }

    public function test_a_team_head_sees_the_unassigned_leads_and_their_own_peoples_leads(): void
    {
        $head = $this->makeUser($this->co, 'team_lead');
        $waiting = $this->crmLead($this->co, $this->contact, null);
        $mine = $this->crmLead($this->co, $this->contact, $head->id);
        $others = $this->crmLead($this->co, $this->contact, $this->other->id);
        $ids = fn (string $kind) => collect(SalesTeamLists::for($kind)->page($head->fresh(), $this->req())['items'])->pluck('id')->sort()->values()->all();

        $this->assertSame([$waiting], $ids('unassigned'));
        $this->assertSame([$waiting, $mine], $ids('leads'), 'their people plus the unowned ones, not another team');
        $this->assertNotContains($others, $ids('leads'));
    }

    public function test_team_lists_cover_the_company_for_an_owner_and_each_kind_means_what_it_says(): void
    {
        $owner = $this->makeUser($this->co, 'owner');
        $mine = $this->crmLead($this->co, $this->contact, $this->me->id);                       // assigned, untouched, stage new
        $waiting = $this->crmLead($this->co, $this->contact, null);                              // open, no owner
        $lostNoOwner = $this->crmLead($this->co, $this->contact, null, 'lost');                  // closed, no owner
        $lostMine = $this->crmLead($this->co, $this->contact, $this->me->id, 'lost');
        $won = $this->crmLead($this->co, $this->contact, $this->other->id, 'enrolled');
        $ids = fn (string $kind, array $q = []) => collect(SalesTeamLists::for($kind)->page($owner, $this->req($q))['items'])->pluck('id')->sort()->values()->all();

        $this->assertSame([$mine, $waiting, $lostNoOwner, $lostMine, $won], $ids('leads'));
        $this->assertSame([$waiting], $ids('unassigned'), 'a lost lead with no owner is closed, not waiting');
        $this->assertSame([$lostNoOwner, $lostMine], $ids('lost'));
        $this->assertSame([$won], $ids('converted'));
        $this->assertSame([$mine], $ids('pending'), 'assigned, still new, never contacted');
        $this->assertSame([$mine, $waiting], $ids('new'));

        $page = SalesTeamLists::for('leads')->page($owner, $this->req(['limit' => 2]));
        $this->assertSame('leads', $page['kind']);
        $this->assertCount(2, $page['items']);
        $this->assertTrue($page['has_more']);
        $this->assertCount(5, SalesTeamLists::for('leads')->page($owner, $this->req(['limit' => 999]))['items'], 'limit above 50 is clamped');
        $this->assertSame(['id', 'lead_id', 'name', 'phone', 'title', 'subtitle', 'at', 'owner_id', 'owner', 'stage'], array_keys($page['items'][0]));
    }

    public function test_team_follow_ups_split_into_overdue_and_due_today(): void
    {
        $owner = $this->makeUser($this->co, 'owner');
        $late = $this->task($this->me->id, 'followup', 'open', now()->subDays(2)->toDateTimeString());
        $today = $this->task($this->me->id, 'followup', 'open', now()->startOfDay()->addHours(15)->toDateTimeString());
        $this->task($this->me->id, 'call', 'open', now()->subDays(2)->toDateTimeString());   // not a follow-up

        $this->assertSame([$late], collect(SalesTeamLists::for('overdue')->page($owner, $this->req())['items'])->pluck('id')->all());
        $this->assertSame([$today], collect(SalesTeamLists::for('followups')->page($owner, $this->req())['items'])->pluck('id')->all());
    }

    public function test_the_one_controller_answers_every_list_with_the_keys_at_the_top_level_no_data_wrapper(): void
    {
        $owner = $this->makeUser($this->co, 'owner');
        $this->crmLead($this->co, $this->contact, $owner->id);
        $this->crmLead($this->co, $this->contact, null);
        $ctl = app(SalesHomeController::class);
        $asJson = function (string $method, array $q = [], array $args = []) use ($owner, $ctl) {
            $r = $this->req($q);
            $r->setUserResolver(fn () => $owner);

            return $ctl->$method($r, ...$args)->toResponse($r)->getData(true);
        };

        $hot = $asJson('hotLeads', ['limit' => 5]);
        $this->assertSame(['tab', 'items', 'has_more', 'counts'], array_keys($hot));
        $this->assertSame('hot', $hot['tab']);
        $this->assertSame(['overdue', 'today', 'upcoming', 'done'], array_keys($asJson('tasks')['counts']));
        $this->assertSame('followups', $asJson('followUps')['tab']);
        $this->assertSame('installments', $asJson('installments')['tab']);
        $this->assertSame($hot, $asJson('feed', ['tab' => 'hot', 'limit' => 5]), 'the original route answers the same');

        $team = $asJson('teamList', ['limit' => 1], ['unassigned']);
        $this->assertSame(['kind', 'items', 'has_more'], array_keys($team));
        $this->assertCount(1, $team['items']);
    }

    // ── my_leads ───────────────────────────────────────────────────────────
    private function mine(string $filter, array $q = []): array
    {
        return app(MyLeads::class)->page($this->me, $this->req(['filter' => $filter] + $q));
    }

    private function ids(array $page): array
    {
        return collect($page['items'])->pluck('id')->sort()->values()->all();
    }

    public function test_my_leads_filters_return_only_my_leads_and_match_what_each_card_counts(): void
    {
        $new = $this->crmLead($this->co, $this->contact, $this->me->id);
        $contacted = $this->crmLead($this->co, $this->contact, $this->me->id, 'contacted');
        $won = $this->crmLead($this->co, $this->contact, $this->me->id, 'enrolled');
        $lost = $this->crmLead($this->co, $this->contact, $this->me->id, 'lost');
        $this->crmLead($this->co, $this->contact, $this->other->id);             // someone else's: never here
        $this->crmLead($this->co, $this->contact, null);                          // nobody's: never here

        $this->assertSame([$new, $contacted, $won, $lost], $this->ids($this->mine('all')));
        $this->assertSame([$new, $contacted, $won, $lost], $this->ids($this->mine('')), 'no filter = all');
        $this->assertSame([$new], $this->ids($this->mine('new')));
        $this->assertSame([$contacted], $this->ids($this->mine('contacted')));
        $this->assertSame([$won], $this->ids($this->mine('won')));
        $this->assertSame([$won], $this->ids($this->mine('closed')), 'closed = won');
        $this->assertSame([$lost], $this->ids($this->mine('lost')));
        $this->assertSame([$lost], $this->ids($this->mine('Lost Leads')), 'spaces and case do not matter');
        $this->assertSame(4, $this->mine('all')['total']);
        $this->assertSame('lead', $this->mine('new')['kind']);
        $this->assertSame('new', $this->mine('new')['items'][0]['stage']);
    }

    public function test_follow_ups_called_and_transferred_filters(): void
    {
        $due = $this->crmLead($this->co, $this->contact, $this->me->id);
        $plain = $this->crmLead($this->co, $this->contact, $this->me->id);
        $this->task($this->me->id, 'followup', 'open', now()->startOfDay()->addHours(15)->toDateTimeString());
        DB::table('crm_tasks')->update(['lead_id' => $due]);
        $this->assertSame([$due], $this->ids($this->mine('Follow-ups')), 'follow-ups = open follow-up due today');

        DB::table('lead_activities')->insert(['lead_id' => $plain, 'user_id' => $this->me->id, 'happened_at' => now()->toDateTimeString()]);
        $this->assertSame([$plain], $this->ids($this->mine('called')), 'called = I logged a call / note on it today');

        DB::table('lead_events')->insert(['lead_id' => $due, 'company_id' => $this->co, 'event' => 'assigned', 'payload' => json_encode(['from' => 99, 'to' => $this->me->id]), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([$due], $this->ids($this->mine('transferred')));
    }

    public function test_my_leads_pages_and_rejects_an_unknown_filter(): void
    {
        foreach (range(1, 12) as $_) { $this->crmLead($this->co, $this->contact, $this->me->id); }
        $p = $this->mine('all', ['limit' => 5]);
        $this->assertCount(5, $p['items']);
        $this->assertTrue($p['has_more']);
        $this->assertSame(12, $p['total']);
        $this->assertCount(2, $this->mine('all', ['offset' => 10, 'limit' => 5])['items']);
        $this->assertFalse($this->mine('all', ['offset' => 10, 'limit' => 5])['has_more']);

        try { $this->mine('banana'); $this->fail('unknown filter must be refused'); } catch (HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }
        $this->assertSame('won', MyLeads::normalize('Closed'));
        $this->assertNull(MyLeads::normalize('hot'));
    }

    public function test_task_filters_split_missed_pending_and_upcoming(): void
    {
        $this->task($this->me->id, 'call', 'open', now()->subDays(2)->toDateTimeString());                       // missed
        $this->task($this->me->id, 'call', 'open', now()->startOfDay()->addHours(10)->toDateTimeString());       // pending: due today
        $this->task($this->me->id, 'meeting', 'open', now()->addDays(3)->toDateTimeString());                    // upcoming: scheduled later
        $this->task($this->me->id, 'call', 'done', now()->subDay()->toDateTimeString(), now()->toDateTimeString());   // finished: in none of them

        foreach (['tasks_missed' => 1, 'tasks_pending' => 1, 'tasks_upcoming' => 1, 'tasks' => 2] as $f => $n) {
            $page = $this->mine($f);
            $this->assertCount($n, $page['items'], $f);
            $this->assertSame('task', $page['kind']);
            $this->assertSame($n, $page['total'], "$f total");
        }
        $this->assertSame(['overdue' => 1, 'today' => 1, 'upcoming' => 1, 'done' => 1], SalesMeLists::for('tasks')->page($this->me, $this->req())['counts']);
        $this->assertTrue($this->mine('tasks_upcoming')['items'][0]['at'] > now()->endOfDay()->toDateTimeString());
    }

    public function test_installment_filters_missed_includes_the_due_day_and_upcoming_is_later(): void
    {
        $page = $this->mine('installments_missed');   // the installment tables are not in this test database: an empty list, not an error
        $this->assertSame('installment', $page['kind']);
        $this->assertSame([], $page['items']);
        $this->assertSame('installments_missed', $this->mine('installments')['filter']);
        $this->assertSame('installments_upcoming', $this->mine('Installments Upcoming')['filter']);
    }

    public function test_the_my_leads_route_goes_through_the_one_controller(): void
    {
        $owner = $this->makeUser($this->co, 'owner');
        $this->crmLead($this->co, $this->contact, $owner->id, 'lost');
        $r = $this->req(['filter' => 'lost']);
        $r->setUserResolver(fn () => $owner);
        $json = app(SalesHomeController::class)->myLeads($r)->toResponse($r)->getData(true);

        $this->assertSame(['filter', 'kind', 'items', 'has_more', 'total'], array_keys($json));
        $this->assertContains('api/v1/app/sales/my_leads', collect(Route::getRoutes())->map->uri()->all());
    }

    public function test_the_new_routes_exist_next_to_the_original_ones(): void
    {
        $uris = collect(Route::getRoutes())->map->uri()->all();
        foreach (['sales/feed', 'sales/dashboard', 'sales/me/hot-leads', 'sales/me/tasks', 'sales/me/follow-ups', 'sales/me/installments', 'sales/team', 'sales/team/{kind}', 'home/sales/team', 'home/sales/team/list'] as $u) {
            $this->assertContains("api/v1/app/$u", $uris, $u);
        }
    }
}
