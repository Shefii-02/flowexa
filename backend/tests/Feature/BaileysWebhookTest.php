<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Modules\Flow\Support\BaileysGatewayClient;
use App\Modules\Webhook\DTOs\InboundMessageDTO;
use App\Modules\Webhook\Services\WebhookService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BaileysWebhookTest extends TestCase
{
    private function sign(string $raw): string { return 'sha256=' . hash_hmac('sha256', $raw, 'sekret'); }

    private function hook(array $body, ?string $sig = null)
    {
        $raw = json_encode($body);
        return $this->call('POST', '/api/v1/webhook/baileys', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => $sig ?? $this->sign($raw)], $raw);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.baileys_gateway.webhook_secret' => 'sekret']);
        Schema::create('companies', function (Blueprint $t) {
            $t->id(); $t->string('name')->default('Co'); $t->string('wa_channel')->default('cloud'); $t->string('baileys_session_id')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        (require base_path('database/migrations/2027_01_13_000001_create_baileys_buttons_tables.php'))->up();
        (require base_path('database/migrations/2027_01_14_000001_create_baileys_numbers.php'))->up();
        (require base_path('database/migrations/2027_01_15_000001_create_baileys_chats.php'))->up();
        (require base_path('database/migrations/2027_01_16_000001_add_trigger_type_to_baileys_flows.php'))->up();   // the webhook now asks the Flow Chat Button router first
    }

    public function test_bad_signature_is_rejected(): void
    {
        $this->hook(['type' => 'reply'], 'sha256=nope')->assertStatus(401);
    }

    public function test_reply_for_a_baileys_company_reaches_the_flow_as_a_button_reply(): void
    {
        $c = new Company(); $c->forceFill(['name' => 'Co', 'wa_channel' => 'baileys', 'baileys_session_id' => 'c1'])->save();
        $seen = null;
        $this->app->instance(WebhookService::class, new class($seen) extends WebhookService {
            public function __construct(public &$seen) {}
            public function handleInbound(Company $company, InboundMessageDTO $dto, ?string $receivedOnPhoneNumberId = null): void { $this->seen = [$company->id, $dto]; }
        });

        $this->hook(['type' => 'reply', 'session' => 'c1', 'chatId' => '919876543210@s.whatsapp.net', 'messageId' => 'M9', 'buttonId' => 'today', 'title' => 'Today', 'via' => 'native'])
            ->assertOk();

        $this->assertSame($c->id, $seen[0]);
        $this->assertSame(['919876543210', 'M9', 'interactive', 'button_reply', 'today', 'Today'],
            [$seen[1]->phone, $seen[1]->messageId, $seen[1]->type, $seen[1]->interactiveType, $seen[1]->replyId, $seen[1]->replyTitle]);
    }

    public function test_unknown_session_and_status_events_are_acknowledged_without_touching_the_flow(): void
    {
        $this->app->instance(WebhookService::class, new class extends WebhookService {
            public function __construct() {}
            public function handleInbound(Company $company, InboundMessageDTO $dto, ?string $receivedOnPhoneNumberId = null): void { throw new \RuntimeException('must not be called'); }
        });
        $this->hook(['type' => 'reply', 'session' => 'nope', 'chatId' => '1@s.whatsapp.net', 'messageId' => 'x', 'buttonId' => 'a', 'title' => 'A'])->assertOk();
        $this->hook(['type' => 'status', 'session' => 'c1', 'state' => 'open'])->assertOk();
    }

    public function test_dispatch_uses_the_gateway_not_meta_for_a_baileys_company(): void
    {
        Http::fake();
        $client = new class extends BaileysGatewayClient {
            public array $calls = [];
            public function sendInteractive(string $sessionId, string $to, array $cloudPayload): array { $this->calls[] = [$sessionId, $to]; return ['ok' => true, 'messageId' => 'M1', 'mode' => 'native', 'error' => null]; }
        };
        $this->app->instance(BaileysGatewayClient::class, $client);
        $c = new Company(); $c->forceFill(['wa_channel' => 'baileys', 'baileys_session_id' => 'c1']);
        $m = new \ReflectionMethod(WebhookService::class, 'dispatch'); $m->setAccessible(true);
        $svc = (new \ReflectionClass(WebhookService::class))->newInstanceWithoutConstructor();

        $m->invoke($svc, $c, ['messaging_product' => 'whatsapp', 'to' => '9198', 'type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => 'Hi']]]);

        $this->assertSame([['c1', '9198']], $client->calls);
        Http::assertNothingSent();
    }
}
