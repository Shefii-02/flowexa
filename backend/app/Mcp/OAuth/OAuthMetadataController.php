<?php

namespace App\Mcp\OAuth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class OAuthMetadataController extends Controller
{
    public const SCOPES = ['teamzo.read', 'teamzo.write', 'teamzo.send', 'teamzo.delete'];

    private function base(): string
    {
        return rtrim(config('app.url'), '/');
    }

    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource'              => $this->base() . '/mcp',
            'authorization_servers' => [$this->base()],
            'scopes_supported'      => self::SCOPES,
        ]);
    }

    public function authorizationServer(): JsonResponse
    {
        $b = $this->base();
        return response()->json([
            'issuer'                                => $b,
            'authorization_endpoint'                => $b . '/oauth/authorize',
            'token_endpoint'                        => $b . '/oauth/token',
            'registration_endpoint'                 => $b . '/oauth/register',
            'revocation_endpoint'                   => $b . '/oauth/revoke',
            'response_types_supported'              => ['code'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported'                      => self::SCOPES,
        ]);
    }
}
