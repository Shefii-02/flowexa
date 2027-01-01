<?php

namespace App\Mcp\Tools;

use App\Mcp\Registry\StagedUpload;
use App\Mcp\TeamzoTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/** Lets the AI app hand Teamzo a file that has no public link (a template header image on the person's computer) — no manual step for the person. */
class RequestFileUpload extends TeamzoTool
{
    protected string $name = 'request_file_upload';

    protected string $description = 'Get a one-time upload URL for a file that is NOT at a public link, e.g. an image on the person\'s computer for a WhatsApp template header, a document for a message, or a video. Then: (1) PUT the file to upload_url (for example `curl -T ./banner.jpg <upload_url>`), (2) pass files {"file": "<file_reference>"} to the action that takes a file (run_item_action, e.g. upload_header_media on wa_cloud.templates). The link is valid 15 minutes, for this person only, up to 16 MB. If the file already has a public https link, skip this and pass the link instead.';

    protected string $scope = 'teamzo.write';

    protected bool $alwaysOn = true;

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): array
    {
        $u = StagedUpload::issue($user);

        return [
            'upload_url' => $u['url'], 'method' => 'PUT', 'expires_in' => $u['expires_in'], 'max_mb' => 16,
            'file_reference' => $u['reference'],
            'curl_example' => "curl -T ./your-file.jpg -H \"X-File-Name: your-file.jpg\" \"{$u['url']}\"",
            'use_as' => 'After the upload succeeds, pass files {"file": "' . $u['reference'] . '"} to the action that takes a file.',
        ];
    }

    protected function summarize(array $result): ?string
    {
        return 'upload link issued';
    }
}
