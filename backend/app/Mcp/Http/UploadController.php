<?php

namespace App\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Mcp\Registry\StagedUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** PUT /api/v1/mcp-uploads/{token} — where the AI app sends the bytes of a file it got from request_file_upload. The token is the credential. */
class UploadController extends Controller
{
    public function store(Request $request, string $token): JsonResponse
    {
        $file = $request->file('file');   // multipart (curl -F file=@x.png) or a raw body (curl -T x.png)
        $bytes = $file ? (string) file_get_contents($file->getRealPath()) : $request->getContent();
        $name = $file?->getClientOriginalName() ?: $request->header('X-File-Name') ?: $request->query('name');
        [$result, $status, $error] = StagedUpload::receive($token, $bytes, $name);

        return $error
            ? response()->json(['message' => $error], $status)
            : response()->json(['ok' => true] + $result + ['next' => 'Now pass this as files {"file": "upload:' . $token . '"} to the action that takes a file.']);
    }
}
