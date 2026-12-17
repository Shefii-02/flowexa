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
class ListApiConfigs extends ApiServiceTool
{
    protected string $name = 'list_api_configs';

    protected string $description = 'List the named APIs in your WA Chat API Service: Auth OTP, Utility and Invoice Share, with the WhatsApp number each sends from and its usage (total, last 30 days, last used). Filter by kind.';

    protected array $permissions = ['wa_chat.api_keys.view'];

    public function schema(JsonSchema $schema): array
    {
        return ['kind' => $schema->string()->enum(['auth', 'utility', 'invoice'])->description('Only this kind of API.')];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['kind' => ['nullable', 'in:auth,utility,invoice']]);
        $rows = \App\Modules\WaChat\Models\WaApiConfig::where('company_id', $user->company_id)
            ->when($data['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->with('prebuiltTemplate:id,name')->orderBy('kind')->orderBy('sort_order')->orderBy('name')->limit(100)->get();
        $stats = \App\Modules\WaChat\Models\WaOtpLog::where('company_id', $user->company_id)->whereIn('config_id', $rows->pluck('id'))
            ->selectRaw('config_id, COUNT(*) as total, MAX(created_at) as last_used, SUM(created_at >= ?) as last30', [now()->subDays(30)])->groupBy('config_id')->get()->keyBy('config_id');

        return ['items' => $rows->map(fn ($c) => [
            'id' => $c->id, 'kind' => $c->kind, 'name' => $c->name, 'active' => (bool) $c->is_active, 'session_id' => $c->session_id,
            'template' => $c->prebuiltTemplate?->name, 'total_sent' => (int) ($stats[$c->id]->total ?? 0),
            'last_30_days' => (int) ($stats[$c->id]->last30 ?? 0), 'last_used_at' => $stats[$c->id]->last_used ?? null,
        ])->values()->all()];
    }
}
