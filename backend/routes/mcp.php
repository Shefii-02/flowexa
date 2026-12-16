<?php

use App\Mcp\OAuth\AuthorizeController;
use App\Mcp\OAuth\ClientRegistrationController;
use App\Mcp\OAuth\OAuthMetadataController;
use App\Mcp\OAuth\TokenController;
use App\Mcp\TeamzoServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;

/*
| Teamzo MCP connector — root-level routes (no /api prefix, no jwt.auth).
| /mcp itself is the TeamzoServer behind mcp.auth (bearer token, every policy re-checked per request) and throttle:mcp.
*/

// Discovery
Route::get('/.well-known/oauth-protected-resource', [OAuthMetadataController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [OAuthMetadataController::class, 'authorizationServer']);

// Dynamic client registration
Route::post('/oauth/register', [ClientRegistrationController::class, 'register'])->middleware('throttle:10,1');

// Authorization code flow (PKCE). Consent itself happens in the SPA via /api/v1/oauth/{client,approve,deny}.
Route::get('/oauth/authorize', AuthorizeController::class)->middleware('throttle:60,1');
Route::post('/oauth/token', [TokenController::class, 'token'])->middleware('throttle:60,1');
Route::post('/oauth/revoke', [TokenController::class, 'revoke'])->middleware('throttle:60,1');

// The MCP server. mcp.auth sets its own WWW-Authenticate on 401, so the package's realm-style header is dropped.
Mcp::web('/mcp', TeamzoServer::class)
    ->middleware(['mcp.auth', 'throttle:mcp'])
    ->withoutMiddleware(AddWwwAuthenticateHeader::class);
