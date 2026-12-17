<?php

namespace App\Modules\WaChat\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive(false)]
class GetExportFile extends WaChatTool
{
    protected string $name = 'get_export_file';

    protected string $description = 'Get the download link and row count of a finished WA Chat export (export id from export_wa_data or list_export_history). The file holds customer phone numbers: share the link only with people who may see them.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['reports.manage'];

    public function schema(JsonSchema $schema): array
    {
        return ['export_id' => $schema->integer()->description('The export id.')->required()];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $data = $request->validate(['export_id' => ['required', 'integer']]);
        [$status, $body] = $this->viaController($user, \App\Modules\WaChat\Http\Controllers\WaExportController::class, 'download', [], 'GET', ['id' => (int) $data['export_id']]);
        if ($status >= 400) {
            return Response::error('That export is not ready or does not exist.');
        }

        return ['export_id' => (int) $data['export_id'], 'file_url' => $body['file_url'] ?? null, 'rows' => $body['row_count'] ?? null];
    }

    protected function summarize(array $result): ?string
    {
        return 'export file link given';
    }
}
