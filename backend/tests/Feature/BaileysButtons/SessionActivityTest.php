<?php

namespace Tests\Feature\BaileysButtons;

use App\Models\Company;
use App\Models\User;
use App\Modules\BaileysButtons\Models\BaileysActivityLog;
use Illuminate\Support\Facades\Http;

class SessionActivityTest extends BaileysTestCase
{
    public function test_connect_disconnect_and_channel_switch_write_activity_rows(): void
    {
        Company::flushEventListeners();   // CompanyObserver wants the roles tables; irrelevant here
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k']);
        Http::fake(['gw.test/*' => Http::response(['ok' => true], 201)]);
        $c = $this->makeCompany(['wa_channel' => 'cloud', 'baileys_session_id' => null]);
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $c->id]);
        $this->actingAs($u);

        $this->postJson('/api/v1/baileys/session')->assertCreated();
        $this->putJson('/api/v1/baileys/channel', ['channel' => 'baileys'])->assertOk();
        $this->deleteJson('/api/v1/baileys/session')->assertOk();

        $rows = BaileysActivityLog::orderBy('id')->get();
        $this->assertSame(['session.connected', 'channel.switched', 'session.disconnected'], $rows->pluck('type')->all());
        $this->assertSame([$c->id, 7], [$rows[0]->company_id, $rows[0]->user_id]);
    }

    public function test_status_includes_the_linked_phone_number_and_name(): void
    {
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k']);
        Http::fake(['gw.test/sessions/c1' => Http::response(['ok' => true, 'state' => 'open', 'qr' => null, 'phone' => '919876543210', 'name' => 'Asha Shop'])]);
        $c = $this->makeCompany();
        $this->withoutMiddleware();
        $u = new User(); $u->forceFill(['id' => 7, 'company_id' => $c->id]);
        $this->actingAs($u);

        $this->getJson('/api/v1/baileys/session')->assertOk()->assertJsonPath('phone', '919876543210')->assertJsonPath('name', 'Asha Shop')->assertJsonPath('state', 'open');
    }
}
