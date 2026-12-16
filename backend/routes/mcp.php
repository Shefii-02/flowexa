<?php

use App\Mcp\OAuth\ClientRegistrationController;
use App\Mcp\OAuth\OAuthMetadataController;
use Illuminate\Support\Facades\Route;

/*
| Teamzo MCP connector — root-level routes (no /api prefix, no jwt.auth).
| Later tasks add /oauth/authorize, /oauth/token, /oauth/revoke and /mcp here.
*/

// Discovery
Route::get('/.well-known/oauth-protected-resource', [OAuthMetadataController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [OAuthMetadataController::class, 'authorizationServer']);

// Dynamic client registration
Route::post('/oauth/register', [ClientRegistrationController::class, 'register'])->middleware('throttle:10,1');
