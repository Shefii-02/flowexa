<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\Company;
use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use Illuminate\Support\Facades\Http;

class FlowCrudTest extends BaileysTestCase
{
    private $company;
    private $number;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k']);
        $this->company = $this->makeCompany();
        $this->number = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Main', 'phone' => '911', 'session_id' => 'c1']);
        $this->actAs($this->company->id);
    }

    private function actAs(int $companyId): void
    {
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $companyId]);
        $this->actingAs($u);
    }

    private function flow(?int $companyId = null): BaileysFlow
    {
        return BaileysFlow::create(['company_id' => $companyId ?? $this->company->id, 'number_id' => $companyId ? null : $this->number->id, 'name' => 'F', 'trigger_keywords' => ['hi']]);
    }

    public function test_creates_and_lists_only_own_flows(): void
    {
        $other = $this->makeCompany(['baileys_session_id' => 'c2']);
        $this->flow($other->id);
        $this->postJson('/api/v1/baileys/flows', ['name' => 'Menu', 'number_id' => $this->number->id, 'trigger_keywords' => ['hi', 'menu']])->assertCreated()->assertJsonPath('flow.name', 'Menu');

        $list = $this->getJson('/api/v1/baileys/flows')->assertOk()->json('flows');
        $this->assertSame(['Menu'], array_column($list, 'name'));
        $this->assertSame(['hi', 'menu'], $list[0]['trigger_keywords']);
        $this->assertSame(30, $this->getJson('/api/v1/baileys/flows')->json('node_limit'));
    }

    public function test_node_type_template_is_rejected(): void
    {
        $f = $this->flow();
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'template', 'message' => 'x'])->assertStatus(422);
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'message' => 'x'])->assertCreated();
    }

    public function test_31st_node_rejected_30th_allowed(): void
    {
        $f = $this->flow();
        for ($i = 0; $i < 29; $i++) { BaileysNode::create(['flow_id' => $f->id, 'type' => 'text', 'message' => "n$i"]); }
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'message' => 'n30'])->assertCreated();
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'message' => 'n31'])->assertStatus(422)->assertJsonPath('message', 'This flow has reached its limit of 30 nodes.');
    }

    public function test_company_override_limit_applies(): void
    {
        Company::whereKey($this->company->id)->update(['baileys_node_limit' => 2]);
        $f = $this->flow();
        BaileysNode::create(['flow_id' => $f->id, 'type' => 'text']); BaileysNode::create(['flow_id' => $f->id, 'type' => 'text']);
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'message' => 'x'])->assertStatus(422);
    }

    public function test_fourth_button_child_rejected_but_list_allows_ten(): void
    {
        $f = $this->flow();
        $btn = BaileysNode::create(['flow_id' => $f->id, 'type' => 'button', 'message' => 'pick']);
        $list = BaileysNode::create(['flow_id' => $f->id, 'type' => 'list', 'message' => 'pick']);
        for ($i = 0; $i < 3; $i++) { $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'parent_id' => $btn->id, 'title' => "b$i", 'message' => 'x'])->assertCreated(); }
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'parent_id' => $btn->id, 'title' => 'b3', 'message' => 'x'])->assertStatus(422);
        for ($i = 0; $i < 10; $i++) { $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'parent_id' => $list->id, 'title' => "l$i", 'message' => 'x'])->assertCreated(); }
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'parent_id' => $list->id, 'title' => 'l10', 'message' => 'x'])->assertStatus(422);
    }

    public function test_activate_requires_open_session(): void
    {
        $f = $this->flow();
        Http::fake(['gw.test/sessions/c1' => Http::sequence()
            ->push(['ok' => true, 'state' => 'connecting', 'qr' => null])
            ->push(['ok' => true, 'state' => 'open', 'qr' => null])]);
        $this->postJson("/api/v1/baileys/flows/{$f->id}/activate")->assertStatus(422)->assertJsonPath('message', 'Connect a Baileys number first.');

        $this->postJson("/api/v1/baileys/flows/{$f->id}/activate")->assertOk();
        $this->assertSame('active', $f->fresh()->status);
        $this->postJson("/api/v1/baileys/flows/{$f->id}/deactivate")->assertOk();
        $this->assertSame('draft', $f->fresh()->status);
    }

    public function test_other_companies_flow_is_not_reachable(): void
    {
        $other = $this->makeCompany(['baileys_session_id' => 'c2']);
        $f = $this->flow($other->id);
        $this->getJson("/api/v1/baileys/flows/{$f->id}")->assertNotFound();
        $this->postJson("/api/v1/baileys/flows/{$f->id}/nodes", ['type' => 'text', 'message' => 'x'])->assertNotFound();
    }

    public function test_writes_are_logged(): void
    {
        $id = $this->postJson('/api/v1/baileys/flows', ['name' => 'Menu', 'number_id' => $this->number->id])->json('flow.id');
        $this->postJson("/api/v1/baileys/flows/$id/nodes", ['type' => 'text', 'message' => 'x'])->assertCreated();
        $this->putJson("/api/v1/baileys/flows/$id", ['name' => 'Menu 2'])->assertOk();
        $this->deleteJson("/api/v1/baileys/flows/$id")->assertOk();

        $this->assertSame(['flow.created', 'node.created', 'flow.updated', 'flow.deleted'], BaileysActivityLog::orderBy('id')->pluck('type')->all());
    }

    public function test_superadmin_can_set_node_limit(): void
    {
        $this->putJson("/api/v1/baileys/admin/companies/{$this->company->id}/node-limit", ['limit' => 50])->assertOk();
        $this->assertSame(50, $this->company->fresh()->baileys_node_limit);
        $this->putJson("/api/v1/baileys/admin/companies/{$this->company->id}/node-limit", ['limit' => null])->assertOk();
        $this->assertNull($this->company->fresh()->baileys_node_limit);
    }

    public function test_media_needs_https_url_and_type_capture_needs_key_delay_needs_seconds(): void
    {
        $f = $this->flow();
        $url = "/api/v1/baileys/flows/{$f->id}/nodes";
        $this->postJson($url, ['type' => 'media', 'media_type' => 'image', 'media_url' => 'http://169.254.169.254/latest/meta-data'])->assertStatus(422);
        $this->postJson($url, ['type' => 'media', 'media_url' => 'https://x.test/a.png'])->assertStatus(422);
        $this->postJson($url, ['type' => 'media', 'media_type' => 'image', 'media_url' => 'https://x.test/a.png'])->assertCreated();
        $this->postJson($url, ['type' => 'capture', 'message' => 'Name?'])->assertStatus(422);
        $this->postJson($url, ['type' => 'delay'])->assertStatus(422);
    }

    public function test_only_option_nodes_can_have_several_children(): void
    {
        $f = $this->flow();
        $text = BaileysNode::create(['flow_id' => $f->id, 'type' => 'text', 'message' => 'a']);
        $url = "/api/v1/baileys/flows/{$f->id}/nodes";
        $this->postJson($url, ['type' => 'text', 'parent_id' => $text->id, 'message' => 'next'])->assertCreated();
        $this->postJson($url, ['type' => 'text', 'parent_id' => $text->id, 'message' => 'another'])->assertStatus(422);
    }

    public function test_activating_when_the_gateway_is_unreachable_is_a_clear_422(): void
    {
        $f = $this->flow();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['gw.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('refused')]);
        $this->postJson("/api/v1/baileys/flows/{$f->id}/activate")->assertStatus(422)->assertJsonPath('message', 'Connect a Baileys number first.');
    }

    public function test_create_needs_one_of_the_companys_own_numbers(): void
    {
        $this->postJson('/api/v1/baileys/flows', ['name' => 'X'])->assertStatus(422);
        $other = $this->makeCompany(['baileys_session_id' => null]);
        $foreign = BaileysNumber::create(['company_id' => $other->id, 'label' => 'Theirs', 'phone' => '922', 'session_id' => 'c9n9']);
        $this->postJson('/api/v1/baileys/flows', ['name' => 'X', 'number_id' => $foreign->id])->assertStatus(422);
    }

    public function test_list_can_be_filtered_by_number(): void
    {
        $second = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Second', 'phone' => '933', 'session_id' => 'c1n2']);
        $this->flow();
        BaileysFlow::create(['company_id' => $this->company->id, 'number_id' => $second->id, 'name' => 'On second']);
        $names = fn ($q) => array_column($this->getJson('/api/v1/baileys/flows' . $q)->json('flows'), 'name');
        $this->assertEqualsCanonicalizing(['F', 'On second'], $names(''));
        $this->assertSame(['On second'], $names('?number_id=' . $second->id));
    }

    public function test_activation_checks_the_flows_own_number(): void
    {
        $second = BaileysNumber::create(['company_id' => $this->company->id, 'label' => 'Second', 'phone' => '933', 'session_id' => 'c1n2']);
        $f = BaileysFlow::create(['company_id' => $this->company->id, 'number_id' => $second->id, 'name' => 'On second', 'trigger_keywords' => ['hi']]);
        Http::fake(['gw.test/sessions/c1n2' => Http::response(['state' => 'open']), 'gw.test/sessions/c1' => Http::response(['state' => 'none'])]);
        $this->postJson("/api/v1/baileys/flows/{$f->id}/activate")->assertOk();
    }

    public function test_a_flow_with_no_keywords_cannot_be_activated_unless_it_answers_any_first_message(): void
    {
        Http::fake(['gw.test/sessions/c1' => Http::response(['state' => 'open'])]);
        $f = $this->flow(); $f->update(['trigger_keywords' => []]);
        $this->postJson("/api/v1/baileys/flows/{$f->id}/activate")->assertStatus(422)->assertJsonPath('message', 'Add at least one keyword, or set the flow to start on a customer\'s first message.');

        $this->putJson("/api/v1/baileys/flows/{$f->id}", ['trigger_type' => 'any'])->assertOk();
        $this->postJson("/api/v1/baileys/flows/{$f->id}/activate")->assertOk();
    }

    public function test_trigger_type_is_validated_and_only_one_active_flow_per_number_answers_first_messages(): void
    {
        Http::fake(['gw.test/sessions/c1' => Http::response(['state' => 'open'])]);
        $this->postJson('/api/v1/baileys/flows', ['number_id' => $this->number->id, 'name' => 'X', 'trigger_type' => 'sometimes'])->assertStatus(422);
        $a = $this->postJson('/api/v1/baileys/flows', ['number_id' => $this->number->id, 'name' => 'Welcome', 'trigger_type' => 'any'])->assertCreated()->json('flow.id');
        $b = $this->postJson('/api/v1/baileys/flows', ['number_id' => $this->number->id, 'name' => 'Welcome 2', 'trigger_type' => 'any'])->json('flow.id');

        $this->postJson("/api/v1/baileys/flows/$a/activate")->assertOk();
        $this->postJson("/api/v1/baileys/flows/$b/activate")->assertStatus(422)->assertJsonPath('message', 'Another active flow already answers first messages on this number.');
        $this->assertSame('any', BaileysFlow::find($a)->trigger_type);
    }
}
