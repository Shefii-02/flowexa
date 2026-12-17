<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsDestructive(false)]
class GetWaChatAuditLog extends WaChatTool
{
    protected string $name = 'get_wa_chat_audit_log';

    protected string $description = 'The WA Chat Audit Log: what happened on your WhatsApp numbers (connects, disconnects, errors, failed sends, setting changes), newest first. Filter by severity (info, warning, error). Use it to answer "why did number X disconnect?" or "any errors today?".';

    protected array $permissions = ['wa_chat.sessions.view'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'severity' => $schema->string()->enum(['info', 'warning', 'error'])->description('Only this severity.'),
            ...$this->pageSchema($schema),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $f = $request->validate(['severity' => ['nullable', 'in:info,warning,error']]);
        $company = $this->company($user);
        if ($company instanceof Response) {
            return $company;
        }
        $pg = $this->page($request);
        $limit = $pg['per_page'];
        $offset = ($pg['page'] - 1) * $limit;

        $allowed = $user->allowedAccountIds('wa_session');
        $names = $allowed === null ? null : $this->inbox()->visibleSessions($user)->pluck('session_name')->all();
        try {
            // a limited staff member must not page through other numbers' rows, so read a wider window and filter before slicing
            $res = app(\App\Modules\WaChat\Services\WaChatTokenService::class)->gatewayAudit($company, $f['severity'] ?? null, $names === null ? $limit : 200, $names === null ? $offset : 0);
        } catch (\Throwable) {
            return Response::error('The WhatsApp gateway could not be reached, so the audit log is unavailable right now.');
        }
        $rows = (array) ($res['data'] ?? []);
        if ($names !== null) {
            $rows = array_values(array_filter($rows, fn ($r) => in_array($r['sessionId'] ?? $r['session'] ?? null, $names, true)));
            $total = count($rows);
            $rows = array_slice($rows, $offset, $limit);
        } else {
            $total = (int) ($res['total'] ?? count($rows));
        }

        return [
            'total' => $total,
            'items' => array_map(function ($r) {
                $keep = [];
                foreach ((array) $r as $k => $v) {
                    if (is_scalar($v) || $v === null) { $keep[$k] = is_string($v) ? mb_strimwidth($v, 0, 300, '…') : $v; }
                }
                return $keep;
            }, $rows),
            'next_cursor' => $offset + $limit < $total ? base64_encode((string) ($pg['page'] + 1)) : null,
            'partial' => ((int) ($res['unreachable_sessions'] ?? 0)) > 0,
        ];
    }
}
