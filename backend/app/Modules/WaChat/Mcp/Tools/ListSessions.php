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
class ListSessions extends WaChatTool
{
    protected string $name = 'list_sessions';

    protected string $description = 'List your WhatsApp Chat numbers (sessions) with their live connection status (connected or disconnected). Use the id with the other WhatsApp tools.';

    protected array $permissions = ['wa_chat.sessions.view'];

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        $sessions = $this->inbox()->visibleSessions($user);

        return $this->gateway(function () use ($company, $sessions) {
            $live = [];
            try {
                $rows = $this->gatewayCall($company, 'GET', 'sessions', [], [], 8);
                foreach ((array) ($rows['data'] ?? $rows) as $r) {
                    if (is_array($r) && ($k = $r['id'] ?? $r['name'] ?? $r['sessionId'] ?? null)) { $live[(string) $k] = strtolower((string) ($r['status'] ?? 'unknown')); }
                }
            } catch (\App\Modules\WaChat\Exceptions\WaChatGatewayException) {
                // the gateway being slow must not hide the list: fall back to the last known status
            }
            $up = ['ready', 'connected', 'working', 'authenticated'];

            return ['items' => $sessions->map(function ($s) use ($live, $up) {
                $status = $live[$s->session_name] ?? strtolower((string) $s->status);
                return [
                    'id' => $s->id, 'name' => $s->display_name ?: $s->session_name, 'phone' => $s->phone,
                    'status' => $status, 'connected' => in_array($status, $up, true), 'live' => isset($live[$s->session_name]),
                ];
            })->values()->all()];
        });
    }

    protected function summarize(array $result): ?string
    {
        $c = count(array_filter($result['items'] ?? [], fn ($i) => $i['connected']));
        return $c . ' of ' . count($result['items'] ?? []) . ' connected';
    }
}
