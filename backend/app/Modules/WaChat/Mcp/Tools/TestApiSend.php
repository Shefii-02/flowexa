<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive(false)]
#[IsOpenWorld]
class TestApiSend extends ApiServiceTool
{
    protected string $name = 'test_api_send';

    protected string $description = 'Run the API Service "Test Send": send a test OTP message to a phone number through one of your Auth OTP APIs, exactly like the dashboard test. It sends a real WhatsApp message and costs wallet credits per delivered message. The OTP code itself is not returned.';

    protected string $scope = 'teamzo.send';

    protected array $permissions = ['wa_chat.api_keys.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'phone'     => $schema->string()->description('Recipient phone with country code, e.g. 919800000001.')->required(),
            'api'       => $schema->string()->max(100)->description('Name of the Auth OTP API to test (from list_api_configs). Default: the first one.'),
            'variables' => $schema->object()->description('Values for the template\'s extra {{variables}}, if it has any.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:25'], 'api' => ['nullable', 'string', 'max:100'], 'variables' => ['nullable', 'array']]);
        $digits = preg_replace('/\D+/', '', $data['phone']);
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return Response::error('Enter the phone number with its country code, 7 to 15 digits.');
        }
        [$status, $body] = $this->viaPortal($user, 'testSend', array_filter(['phone' => $digits, 'service' => $data['api'] ?? null, 'variables' => $data['variables'] ?? null], fn ($v) => $v !== null));
        if ($status >= 400 || !($body['success'] ?? false)) {
            return Response::error((string) ($body['error'] ?? $body['message'] ?? 'The test message was not sent.'));
        }

        return ['sent' => true, 'phone' => $this->maskPhone($digits), 'response_ms' => $body['ms'] ?? null, 'note' => 'Delivered messages are charged to the wallet.'];
    }

    protected function summarize(array $result): ?string
    {
        return 'test sent to ' . ($result['phone'] ?? '?');
    }
}
