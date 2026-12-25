<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysNumber;

class SampleFlowsTest extends BaileysTestCase
{
    private $company;
    private $number;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany();
        $this->number = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 'c1']);
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $this->company->id]); $this->actingAs($u);
    }

    public function test_one_call_creates_three_draft_samples_with_valid_steps(): void
    {
        $r = $this->postJson('/api/v1/baileys/flows/seed-samples', ['number_id' => $this->number->id])->assertCreated();
        $this->assertCount(3, $r->json('flows'));

        $flows = BaileysFlow::where('number_id', $this->number->id)->orderBy('id')->get();
        $this->assertSame(['Sample – Support Menu', 'Sample – Product Menu', 'Sample – Ask Name'], $flows->pluck('name')->all());
        $this->assertSame(['draft'], $flows->pluck('status')->unique()->all());
        $this->assertSame([['sample support'], ['sample menu'], ['sample name']], $flows->pluck('trigger_keywords')->all());

        $support = $flows[0]->nodes;
        $this->assertSame(['button', 'text', 'text', 'text'], $support->pluck('type')->all());
        $list = $flows[1]->nodes;
        $this->assertSame('list', $list[0]->type);
        $this->assertSame(4, $list->where('parent_id', $list[0]->id)->count());
        $ask = $flows[2]->nodes;
        $this->assertSame(['capture', 'text'], $ask->pluck('type')->all());
        $this->assertSame('name', $ask[0]->capture_key);
        $this->assertTrue($support->every(fn ($n) => filled($n->reply_id)));
    }

    public function test_a_second_call_creates_nothing_new(): void
    {
        $this->postJson('/api/v1/baileys/flows/seed-samples', ['number_id' => $this->number->id])->assertCreated();
        $this->postJson('/api/v1/baileys/flows/seed-samples', ['number_id' => $this->number->id])->assertOk()->assertJsonCount(0, 'flows');
        $this->assertSame(3, BaileysFlow::count());
    }

    public function test_another_number_gets_its_own_copies_and_every_flow_is_logged(): void
    {
        $b = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'B', 'phone' => '922', 'session_id' => 'c1nb']);
        $this->postJson('/api/v1/baileys/flows/seed-samples', ['number_id' => $this->number->id])->assertCreated();
        $this->postJson('/api/v1/baileys/flows/seed-samples', ['number_id' => $b->id])->assertCreated();
        $this->assertSame(6, BaileysFlow::count());
        $this->assertSame(6, BaileysActivityLog::where('type', 'flow.created')->count());
    }

    public function test_the_number_must_be_the_companys_own(): void
    {
        $other = $this->makeCompany(['baileys_session_id' => null]);
        $foreign = BaileysNumber::create(['company_id' => $other->id, 'label' => 'X', 'phone' => '933', 'session_id' => 'c9n9']);
        $this->postJson('/api/v1/baileys/flows/seed-samples', ['number_id' => $foreign->id])->assertStatus(422);
        $this->assertSame(0, BaileysNode::count());
    }
}
