<?php

namespace App\Mcp\OAuth;

use App\Http\Controllers\Controller;
use App\Models\McpOAuthClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** RFC 7591 dynamic client registration (public clients, PKCE only). */
class ClientRegistrationController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $uris = $request->input('redirect_uris');
        if (! is_array($uris) || $uris === [] || count($uris) > 10) {
            return $this->error('invalid_redirect_uri', 'redirect_uris must be a non-empty array.');
        }
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! self::validRedirect($uri)) {
                return $this->error('invalid_redirect_uri', 'Redirect URIs must be https, or http on localhost / 127.0.0.1.');
            }
        }

        $name = $request->input('client_name');
        $name = is_string($name) && trim($name) !== '' ? Str::limit(trim($name), 150, '') : 'AI app';

        $client = McpOAuthClient::create([
            'client_id'     => Str::random(32),
            'name'          => $name,
            'redirect_uris' => array_values($uris),
            'created_ip'    => $request->ip(),
        ]);

        return response()->json([
            'client_id'                  => $client->client_id,
            'client_name'                => $client->name,
            'redirect_uris'              => $client->redirect_uris,
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    public static function validRedirect(string $uri): bool
    {
        $p = parse_url($uri);
        if ($p === false || empty($p['scheme']) || empty($p['host']) || isset($p['fragment']) || isset($p['user'])) {
            return false;
        }
        $scheme = strtolower($p['scheme']);
        $host = strtolower($p['host']);
        if ($scheme === 'https') {
            return true;
        }
        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true);
    }

    private function error(string $code, string $desc): JsonResponse
    {
        return response()->json(['error' => $code, 'error_description' => $desc], 400);
    }
}
