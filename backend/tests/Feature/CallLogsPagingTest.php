<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Lead\Http\Controllers\LeadActivityController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Mcp\BuildsCrmTables;
use Tests\Feature\Mcp\BuildsGateTables;
use Tests\TestCase;

/** GET /leads/call-logs: the whole list as before (up to 300) when no page is asked for, and a page at a time with has_more when it is. */
class CallLogsPagingTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private User $me;
    private int $co;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCrmTables();
        Schema::table('lead_activities', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id')->nullable(); $t->string('kind')->nullable(); $t->string('direction')->nullable(); $t->string('outcome')->nullable();
            $t->integer('duration_seconds')->nullable(); $t->text('notes')->nullable(); $t->timestamp('next_follow_up_at')->nullable();
        });
        $this->co = $this->makeCompany($this->makePlan(null));
        $this->me = $this->makeUser($this->co, 'owner');
        Auth::setUser($this->me);
        $lead = $this->crmLead($this->co, $this->crmContact($this->co), $this->me->id);
        foreach (range(1, 12) as $i) {   // 12 calls, newest first: ids 12..1; 4 are missed, 3 are received (incoming + connected)
            DB::table('lead_activities')->insert([
                'company_id' => $this->co, 'lead_id' => $lead, 'user_id' => $this->me->id, 'kind' => 'call',
                'direction' => $i % 3 === 0 ? 'missed' : ($i % 3 === 1 ? 'incoming' : 'outgoing'), 'outcome' => $i % 3 === 1 ? 'connected' : null,
                'happened_at' => now()->subMinutes(100 - $i)->toDateTimeString(),
            ]);
        }
    }

    private function logs(array $q = []): array
    {
        return app(LeadActivityController::class)->callLogs(Request::create('/', 'GET', $q))->getData(true);
    }

    public function test_without_page_it_returns_the_whole_list_as_before(): void
    {
        $r = $this->logs();

        $this->assertCount(12, $r['data']);
        $this->assertNull($r['page']);
        $this->assertFalse($r['has_more']);
        $this->assertSame(['all' => 12, 'incoming' => 4, 'outgoing' => 4, 'missed' => 4, 'received' => 4], $r['counts']);
    }

    public function test_with_page_it_returns_a_page_at_a_time_and_says_if_there_is_more(): void
    {
        $p1 = $this->logs(['page' => 1, 'per_page' => 5]);
        $p3 = $this->logs(['page' => 3, 'per_page' => 5]);

        $this->assertCount(5, $p1['data']);
        $this->assertTrue($p1['has_more']);
        $this->assertSame(1, $p1['page']);
        $this->assertSame([12, 11, 10, 9, 8], array_column($p1['data'], 'id'), 'newest first');
        $this->assertSame([2, 1], array_column($p3['data'], 'id'));
        $this->assertFalse($p3['has_more']);
        $this->assertSame($p1['counts'], $p3['counts'], 'the chip counts do not depend on the page');
    }

    public function test_pages_follow_the_direction_chips_and_never_overlap(): void
    {
        $missed1 = $this->logs(['direction' => 'missed', 'page' => 1, 'per_page' => 5]);
        $this->assertCount(4, $missed1['data']);
        $this->assertFalse($missed1['has_more']);
        $this->assertSame(['missed'], array_unique(array_column($missed1['data'], 'direction')));

        $received = $this->logs(['status' => 'received', 'page' => 1, 'per_page' => 5]);
        $this->assertCount(4, $received['data']);
        $this->assertSame(['incoming'], array_unique(array_column($received['data'], 'direction')));

        $ids = array_merge(array_column($this->logs(['page' => 1, 'per_page' => 5])['data'], 'id'), array_column($this->logs(['page' => 2, 'per_page' => 5])['data'], 'id'));
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_per_page_is_kept_between_5_and_50(): void
    {
        $this->assertCount(5, $this->logs(['page' => 1, 'per_page' => 1])['data']);
        $this->assertCount(12, $this->logs(['page' => 1, 'per_page' => 500])['data']);
    }
}
