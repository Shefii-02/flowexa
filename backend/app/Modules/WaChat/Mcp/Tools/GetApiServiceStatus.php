<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class GetApiServiceStatus extends ApiServiceTool
{
    protected string $name = 'get_api_service_status';

    protected string $description = 'Status of your WA Chat API Service (WhatsApp OTP, Utility and Invoice Share APIs): whether it is on, its access rules (allowed domains / IPs, rate limits, signature), how many Auth / Utility / Invoice APIs are set up, the credits each delivered message costs and the wallet balance. Never shows the API token or signing secret.';

    protected array $permissions = ['wa_chat.api_keys.view'];

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $service = \App\Modules\WaChat\Models\WaOtpService::where('company_id', $user->company_id)->first();
        $configs = \App\Modules\WaChat\Models\WaApiConfig::where('company_id', $user->company_id)->selectRaw('kind, COUNT(*) as total, SUM(is_active) as active')->groupBy('kind')->get()
            ->mapWithKeys(fn ($r) => [$r->kind => ['total' => (int) $r->total, 'active' => (int) $r->active]])->all();
        $company = $user->company;
        $billing = app(\App\Modules\WaChat\Services\WaChatBilling::class);
        $wallet = \App\Models\Wallet::where('company_id', $user->company_id)->value('balance');

        return $this->shapeService($service) + [
            'apis'                    => $configs,
            'billed'                  => $billing->bills($company),
            'credits_per_message'     => $billing->bills($company) ? $billing->creditsPerMessage($company) : 0,
            'wallet_balance'          => $wallet !== null ? (int) $wallet : null,
            'note'                    => 'Each delivered API / test message costs the credits above; normal chat messages are free.',
        ];
    }

    protected function summarize(array $result): ?string
    {
        return ($result['active'] ?? false) ? 'service on' : 'service off';
    }
}
