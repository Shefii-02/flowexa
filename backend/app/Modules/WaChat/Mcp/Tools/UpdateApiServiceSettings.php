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
class UpdateApiServiceSettings extends ApiServiceTool
{
    protected string $name = 'update_api_service_settings';

    protected string $description = 'Change the WA Chat API Service settings: switch it on or off, allowed domains and IPs, whether curl / server-to-server calls are allowed, required signature, and rate limits. Only the fields you give are changed. The API token and signing secret are never shown or changed here.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['wa_chat.api_keys.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'is_active'          => $schema->boolean()->description('Switch the whole API service on or off.'),
            'allowed_domains'    => $schema->array()->items($schema->string())->description('Websites allowed to call the API (replaces the list).'),
            'allowed_ips'        => $schema->array()->items($schema->string())->description('Allowed IPs or ranges like 203.0.113.0/24 (replaces the list; empty = any).'),
            'allow_non_browser'  => $schema->boolean()->description('Allow curl / Postman / server-to-server calls.'),
            'require_signature'  => $schema->boolean()->description('Require signed requests.'),
            'rate_per_minute'    => $schema->integer()->min(0)->max(10000)->description('Requests per minute, 0 = unlimited.'),
            'max_per_phone_hour' => $schema->integer()->min(0)->max(1000)->description('Messages per phone per hour, 0 = unlimited.'),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $input = array_intersect_key($request->all(), array_flip(['is_active', 'allowed_domains', 'allowed_ips', 'allow_non_browser', 'require_signature', 'rate_per_minute', 'max_per_phone_hour']));
        if (!$input) {
            return Response::error('Give at least one setting to change.');
        }
        [$status, $body] = $this->viaPortal($user, 'storeOrUpdate', $input);
        if ($status >= 400) {
            return Response::error((string) ($body['message'] ?? 'The settings could not be saved.'));
        }

        return $this->shapeService(\App\Modules\WaChat\Models\WaOtpService::where('company_id', $user->company_id)->first()) + ['saved' => true];
    }

    protected function summarize(array $result): ?string
    {
        return 'API service settings changed';
    }
}
