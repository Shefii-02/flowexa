<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\Company;
use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNode;
use Illuminate\Support\Facades\Http;

class FlowCrudTest extends BaileysTestCase
{
    private $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k']);
        $this->company = $this->makeCompany();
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
        return BaileysFlow::create(['company_id' => $companyId ?? $this->company->id, 'name' => 'F']);
    }

    public function test_creates_and_lists_only_own_flows(): void
    {
        $other = $this->makeCompany(['baileys_session_id' => 'c2']);
        $this->flow($other->id);
        $this->postJson('/api/v1/baileys/flows', ['name' => 'Menu', 'trigger_keywords' => ['hi', 'menu']])->assertCreated()->assertJsonPath('flow.name', 'Menu');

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
        $id = $this->postJson('/api/v1/baileys/flows', ['name' => 'Menu'])->json('flow.id');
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
}
