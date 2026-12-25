<?php

namespace Tests\Unit;

use App\Modules\Flow\Support\BaileysGatewayClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BaileysGatewayClientTest extends TestCase
{
    public function test_posts_cloud_payload_with_api_key_and_returns_mode(): void
    {
        config(['services.baileys_gateway.url' => 'http://gw.test', 'services.baileys_gateway.key' => 'k1']);
        Http::fake(['gw.test/*' => Http::response(['ok' => true, 'messageId' => 'M1', 'mode' => 'text'], 200)]);
        $payload = ['type' => 'interactive', 'interactive' => ['type' => 'button']];

        $r = app(BaileysGatewayClient::class)->sendInteractive('c7', '9198', $payload);

        $this->assertSame(['ok' => true, 'messageId' => 'M1', 'mode' => 'text', 'error' => null], $r);
        Http::assertSent(fn ($req) => $req->url() === 'http://gw.test/sessions/c7/send/interactive'
            && $req->header('X-API-Key')[0] === 'k1' && $req['payload'] === $payload && $req['to'] === '9198');
    }

    public function test_gateway_error_is_reported_not_thrown(): void
    {
        config(['services.baileys_gateway.url' => 'http://gw.test']);
        Http::fake(['gw.test/*' => Http::response(['ok' => false, 'error' => 'session not open'], 409)]);
        $r = app(BaileysGatewayClient::class)->sendText('c7', '9198', 'hi');
        $this->assertFalse($r['ok']);
        $this->assertSame('session not open', $r['error']);
    }
}
