<?php

namespace App\Support;

use App\Models\User;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Throwable;

/**
 * Who was signed in when something went wrong — so an error row can say which company and which staff member hit it. The logger runs after the request
 * has failed, when `auth('api')` may not answer, so every route to the person is tried in turn, ending with the login token itself. Never throws.
 */
class ErrorActor
{
    public static function user(): ?User
    {
        $tries = [
            fn () => auth('api')->user(),
            fn () => auth()->user(),
            fn () => request()?->user(),
            fn () => JWTAuth::user(),
            fn () => request()?->bearerToken() ? JWTAuth::parseToken()->authenticate() : null,   // the token on the request, read directly
        ];
        foreach ($tries as $try) {
            try { $u = $try(); if ($u instanceof User) { return $u; } } catch (Throwable) { /* try the next way */ }
        }
        return null;
    }
}
