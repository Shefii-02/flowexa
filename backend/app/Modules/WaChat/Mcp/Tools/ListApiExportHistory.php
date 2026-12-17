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
class ListApiExportHistory extends ApiServiceTool
{
    protected string $name = 'list_export_history';

    protected string $description = 'The WA Chat Data Export history: past chat, contact and group exports with their type, status, row count, who ran them and when.';

    protected array $permissions = ['reports.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [...$this->pageSchema($schema)];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $pg = $this->page($request);
        $p = \App\Modules\WaChat\Models\WaExportJob::where('company_id', $user->company_id)->with('creator:id,name')->orderByDesc('created_at')->paginate($pg['per_page'], ['*'], 'page', $pg['page']);

        return $this->paginated($p, fn ($j) => [
            'id' => $j->id, 'type' => $j->export_type, 'status' => $j->status, 'rows' => $j->row_count, 'session_id' => $j->session_id,
            'by' => $j->creator?->name, 'at' => $j->created_at?->toIso8601String(), 'error' => $j->error_message,
        ]);
    }
}
