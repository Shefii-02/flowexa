<?php

namespace App\Mcp\OAuth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /oauth/token and POST /oauth/revoke. Public clients (no secret); accepts form-encoded or JSON bodies. */
class TokenController extends Controller
{
    public function token(Request $request, McpOAuthService $oauth): JsonResponse
    {
        try {
            $grantType = $request->input('grant_type');
            $tokens = match ($grantType) {
                'authorization_code' => $oauth->exchangeCode(
                    ...$this->strings($request, ['code', 'client_id', 'redirect_uri', 'code_verifier']),
                ),
                'refresh_token' => $oauth->refresh(...$this->strings($request, ['refresh_token', 'client_id'])),
                default => throw new OAuthException('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.'),
            };
            return response()->json($tokens)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
        } catch (OAuthException $e) {
            return $e->render();
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['error' => 'server_error', 'error_description' => 'Something went wrong.'], 500)->header('Cache-Control', 'no-store');
        }
    }

    public function revoke(Request $request, McpOAuthService $oauth): JsonResponse
    {
        try {
            $token = $request->input('token');
            if (! is_string($token) || $token === '') {
                return (new OAuthException('invalid_request', 'token is required.'))->render();
            }
            $clientId = $request->input('client_id');
            $oauth->revoke($token, is_string($clientId) && $clientId !== '' ? $clientId : null);
            return response()->json([], 200)->header('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['error' => 'server_error', 'error_description' => 'Something went wrong.'], 500);
        }
    }

    /** @return string[] the named fields, all required non-empty strings */
    private function strings(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $request->input($k);
            if (! is_string($v) || $v === '') {
                throw new OAuthException('invalid_request', "{$k} is required.");
            }
            $out[] = $v;
        }
        return $out;
    }
}
