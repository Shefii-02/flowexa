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
class GetApiServiceLogs extends ApiServiceTool
{
    protected string $name = 'get_api_service_logs';

    protected string $description = 'Recent WA Chat API Service log entries (each OTP / utility / invoice send, verify or failure) with the action, time, source domain / IP and response time. Phone numbers are partly hidden. Filter by action, date range or WhatsApp number.';

    protected array $permissions = ['wa_chat.api_keys.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'action'     => $schema->string()->description('Only this action, e.g. sent, verified, failed.'),
            'session_id' => $schema->string()->description('Only this WhatsApp session.'),
            'from'       => $schema->string()->description('From date, YYYY-MM-DD.'),
            'to'         => $schema->string()->description('To date, YYYY-MM-DD.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $f = $request->validate(['action' => ['nullable', 'string', 'max:40'], 'session_id' => ['nullable', 'string', 'max:100'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $pg = $this->page($request);
        $service = \App\Modules\WaChat\Models\WaOtpService::where('company_id', $user->company_id)->first();
        if (!$service) {
            return ['items' => [], 'next_cursor' => null, 'total' => 0];
        }
        $q = \App\Modules\WaChat\Models\WaOtpLog::where('service_id', $service->id)
            ->when($f['action'] ?? null, fn ($x, $v) => $x->where('action', $v))
            ->when($f['session_id'] ?? null, fn ($x, $v) => $x->where('session_id', $v))
            ->when($f['from'] ?? null, fn ($x, $v) => $x->whereDate('created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($x, $v) => $x->whereDate('created_at', '<=', $v))
            ->orderByDesc('created_at')->orderByDesc('id');
        $p = $q->paginate($pg['per_page'], ['*'], 'page', $pg['page']);

        return $this->paginated($p, fn ($l) => [
            'id' => $l->id, 'at' => $l->created_at?->toIso8601String(), 'action' => $l->action, 'phone' => $this->maskPhone($l->phone),
            'api_id' => $l->config_id, 'session_id' => $l->session_id, 'domain' => $l->domain, 'ip' => $l->ip_address, 'response_ms' => $l->response_ms,
        ]);
    }
}
