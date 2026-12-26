<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\Company;
use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class NumbersApiTest extends BaileysTestCase
{
    private $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k']);
        $this->company = $this->makeCompany(['baileys_session_id' => null]);
        $this->actAs($this->company->id);
        Http::fake(['gw.test/*' => Http::response(['ok' => true, 'state' => 'qr', 'qr' => 'data:img', 'pairingCode' => 'ABCD1234', 'phone' => null, 'name' => null], 201)]);
    }

    private function actAs(int $companyId): void
    {
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $companyId]);
        $this->actingAs($u);
    }

    private function add(string $phone = '+91 98765 43210', string $label = 'Sales')
    {
        return $this->postJson('/api/v1/baileys/numbers', ['label' => $label, 'phone' => $phone]);
    }

    public function test_create_starts_a_gateway_session_with_the_phone_and_returns_the_pairing_code(): void
    {
        $r = $this->add()->assertCreated();
        $n = BaileysNumber::first();
        $this->assertSame("c{$this->company->id}n{$n->id}", $n->session_id);
        $this->assertSame(['Sales', '919876543210'], [$n->label, $n->phone]);
        $r->assertJsonPath('number.session_id', $n->session_id)->assertJsonPath('number.pairing_code', 'ABCD1234');
        Http::assertSent(fn (Request $q) => $q->method() === 'POST' && str_ends_with($q->url(), '/sessions') && $q['id'] === $n->session_id && $q['phone'] === '919876543210');
        $this->assertSame(['number.created'], BaileysActivityLog::pluck('type')->all());
        $this->assertSame($n->id, (int) BaileysActivityLog::value('number_id'));
    }

    public function test_bad_or_duplicate_phone_is_rejected(): void
    {
        $this->add('12')->assertStatus(422);
        $this->add('abc')->assertStatus(422);
        $this->add('9876543210')->assertCreated();
        $this->add('98765 43210', 'Again')->assertStatus(422);
    }

    public function test_limit_is_three_by_default_and_overridable(): void
    {
        foreach (['911111111111', '912222222222', '913333333333'] as $p) { $this->add($p)->assertCreated(); }
        $this->add('914444444444')->assertStatus(422)->assertJsonPath('message', 'You can connect up to 3 numbers.');
        Company::whereKey($this->company->id)->update(['baileys_number_limit' => 4]);
        $this->add('914444444444')->assertCreated();
    }

    public function test_gateway_down_leaves_no_half_created_number(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('refused')]);
        $this->add()->assertStatus(502);
        $this->assertSame(0, BaileysNumber::count());
    }

    public function test_list_shows_live_state_and_keeps_the_phone_in_sync(): void
    {
        $this->add('9876543210')->assertCreated();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/sessions/*' => Http::response(['ok' => true, 'state' => 'open', 'qr' => null, 'phone' => '919876543210', 'name' => 'Asha Shop'])]);
        $row = $this->getJson('/api/v1/baileys/numbers')->assertOk()->json('numbers.0');
        $this->assertSame(['open', 'Asha Shop', 0, 0], [$row['state'], $row['name'], $row['flows_count'], $row['surveys_count']]);
        $this->assertSame('919876543210', BaileysNumber::first()->phone);
    }

    public function test_rename_and_reconnect(): void
    {
        $id = $this->add()->json('number.id');
        $this->putJson("/api/v1/baileys/numbers/$id", ['label' => 'Support'])->assertOk();
        $this->assertSame('Support', BaileysNumber::find($id)->label);
        $this->postJson("/api/v1/baileys/numbers/$id/reconnect")->assertOk()->assertJsonPath('number.pairing_code', 'ABCD1234');
    }

    public function test_other_companies_number_is_not_reachable(): void
    {
        $other = $this->makeCompany(['baileys_session_id' => null]);
        $n = BaileysNumber::create(['company_id' => $other->id, 'label' => 'X', 'phone' => '911', 'session_id' => 'c99n1']);
        $this->getJson("/api/v1/baileys/numbers/{$n->id}")->assertNotFound();
        $this->putJson("/api/v1/baileys/numbers/{$n->id}", ['label' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/baileys/numbers/{$n->id}")->assertNotFound();
    }

    public function test_delete_is_refused_while_a_flow_is_active_otherwise_removes_the_number_and_its_drafts(): void
    {
        $id = $this->add()->json('number.id');
        $flow = BaileysFlow::create(['company_id' => $this->company->id, 'number_id' => $id, 'name' => 'Live', 'status' => 'active']);
        $this->deleteJson("/api/v1/baileys/numbers/$id")->assertStatus(422);
        $this->assertSame(1, BaileysNumber::count());

        $flow->update(['status' => 'draft']);
        BaileysNode::create(['flow_id' => $flow->id, 'type' => 'text', 'message' => 'x']);
        $this->deleteJson("/api/v1/baileys/numbers/$id")->assertOk();
        $this->assertSame([0, 0, 0], [BaileysNumber::count(), BaileysFlow::count(), BaileysNode::count()]);
        Http::assertSent(fn (Request $q) => $q->method() === 'DELETE' && str_contains($q->url(), '/sessions/'));
    }

    public function test_superadmin_can_set_the_number_limit(): void
    {
        $this->putJson("/api/v1/baileys/admin/companies/{$this->company->id}/number-limit", ['limit' => 5])->assertOk();
        $this->assertSame(5, (int) Company::whereKey($this->company->id)->value('baileys_number_limit'));
    }

    public function test_deleting_the_main_number_also_clears_the_companys_legacy_session_and_channel(): void
    {
        Company::whereKey($this->company->id)->update(['baileys_session_id' => 'c1', 'wa_channel' => 'baileys']);
        $main = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Main number', 'session_id' => 'c1']);
        $this->deleteJson("/api/v1/baileys/numbers/{$main->id}")->assertOk();

        $c = Company::find($this->company->id);
        $this->assertSame([null, 'cloud'], [$c->baileys_session_id, $c->wa_channel]);
    }

    public function test_delete_is_refused_when_the_gateway_cannot_remove_the_session(): void
    {
        $id = $this->add()->json('number.id');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('refused')]);
        $this->deleteJson("/api/v1/baileys/numbers/$id")->assertStatus(502);
        $this->assertSame(1, BaileysNumber::count());
    }

    public function test_the_database_refuses_the_same_phone_twice_in_one_company(): void
    {
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 's1']);
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Main', 'phone' => null, 'session_id' => 's2']);   // several unknown phones are fine
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Main 2', 'phone' => null, 'session_id' => 's3']);
        $other = $this->makeCompany(['baileys_session_id' => null]);
        BaileysNumber::create(['company_id' => $other->id, 'label' => 'Other co', 'phone' => '911', 'session_id' => 's4']);   // another company may use it
        $this->expectException(\Illuminate\Database\QueryException::class);
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Dup', 'phone' => '911', 'session_id' => 's5']);
    }

    public function test_a_phone_reported_by_the_gateway_never_duplicates_another_number(): void
    {
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '919876543210', 'session_id' => 's1']);
        $b = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Main', 'phone' => null, 'session_id' => 's2']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/sessions/*' => Http::response(['ok' => true, 'state' => 'open', 'phone' => '919876543210', 'name' => 'X'])]);
        $this->getJson('/api/v1/baileys/numbers')->assertOk();
        $this->assertNull($b->fresh()->phone);
    }

    public function test_listing_runs_the_same_number_of_queries_however_many_numbers_there_are(): void
    {
        $count = function () { DB::flushQueryLog(); DB::enableQueryLog(); $this->getJson('/api/v1/baileys/numbers')->assertOk(); return count(DB::getQueryLog()); };
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'A', 'phone' => '911', 'session_id' => 's1']);
        $one = $count();
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'B', 'phone' => '922', 'session_id' => 's2']);
        BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'C', 'phone' => '933', 'session_id' => 's3']);
        $this->assertSame($one, $count());
    }

    public function test_deleting_a_number_removes_its_chats_but_not_other_numbers_chats(): void
    {
        $id = $this->add()->json('number.id');
        $keep = $this->add('9111111111', 'Other')->json('number.id');
        $log = app(\App\Modules\BaileysButtons\Services\ChatLog::class);
        $log->inbound($this->company->id, $id, '919000000001@s.whatsapp.net', 'hi', 'text', 'W1');
        $log->inbound($this->company->id, $keep, '919000000002@s.whatsapp.net', 'hi', 'text', 'W2');

        $this->deleteJson("/api/v1/baileys/numbers/$id")->assertOk();
        $this->assertSame([$keep], \App\Modules\BaileysButtons\Models\BaileysConversation::pluck('number_id')->all());
        $this->assertSame([$keep], \App\Modules\BaileysButtons\Models\BaileysMessage::pluck('number_id')->all());
    }
}
