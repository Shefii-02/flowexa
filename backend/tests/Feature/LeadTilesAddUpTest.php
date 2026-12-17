<?php

namespace Tests\Feature;

use App\Modules\Lead\DTOs\LeadFilterDTO;
use App\Models\Lead;
use App\Modules\Lead\Repositories\LeadRepository;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mcp\BuildsCrmTables;
use Tests\Feature\Mcp\BuildsGateTables;
use Tests\TestCase;

/** The All leads tile: Unassigned + Assigned + Lost-with-no-owner always add up to Total. */
class LeadTilesAddUpTest extends TestCase
{
    use BuildsGateTables;
    use BuildsCrmTables;

    private int $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCrmTables();
        $this->company = $this->makeCompany($this->makePlan(null));
    }

    private function lead(string $stage, ?int $owner): int
    {
        return DB::table('leads')->insertGetId(['company_id' => $this->company, 'stage' => $stage, 'assigned_to' => $owner, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_unassigned_assigned_and_lost_no_owner_add_up_to_the_total(): void
    {
        // the reported shape: 71 assigned, 8 waiting for an owner, and 2 lost leads that never had one = 81
        foreach (range(1, 6) as $_) { $this->lead('new', 5); }
        foreach (range(1, 2) as $_) { $this->lead('new', null); }
        $this->lead('lost', 5);
        foreach (range(1, 2) as $_) { $this->lead('lost', null); }

        $a = app(LeadRepository::class)->headlineCounts(Lead::where('company_id', $this->company));

        $this->assertSame(11, $a['total']);
        $this->assertSame(2, $a['unassigned']);      // open and without an owner: waiting
        $this->assertSame(7, $a['assigned']);
        $this->assertSame(2, $a['lost_unowned']);    // the part that used to be missing
        $this->assertSame($a['total'], $a['unassigned'] + $a['assigned'] + $a['lost_unowned']);
    }

    public function test_the_lost_no_owner_part_opens_exactly_those_leads(): void
    {
        $lostNoOwner = $this->lead('lost', null);
        $this->lead('lost', 5);        // lost but owned: not in the part
        $this->lead('new', null);      // open, no owner: that is "Unassigned", not this part

        $page = app(LeadRepository::class)->paginate($this->company, 1, true, LeadFilterDTO::fromRequest(['stage' => 'lost', 'no_owner' => 1]));

        $this->assertSame([$lostNoOwner], collect($page->items())->pluck('id')->all());
    }

    public function test_the_unassigned_tile_still_means_waiting_for_an_owner(): void
    {
        $this->lead('lost', null);
        $open = $this->lead('new', null);

        $page = app(LeadRepository::class)->paginate($this->company, 1, true, LeadFilterDTO::fromRequest(['unassigned' => 1]));

        $this->assertSame([$open], collect($page->items())->pluck('id')->all());   // the old rule is unchanged: a lost lead is closed, not waiting
    }
}
