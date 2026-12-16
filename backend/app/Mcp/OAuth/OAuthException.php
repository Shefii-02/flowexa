<?php

namespace App\Mcp\OAuth;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An OAuth error (RFC 6749 §5.2). Renders as {error, error_description} with status 400.
 * $redirectable is true only once the client and redirect_uri have both been validated,
 * so the authorize endpoint knows whether it may send the error back to the client.
 */
class OAuthException extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly string $description, public readonly bool $redirectable = false)
    {
        parent::__construct($description);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->error, 'error_description' => $this->description], 400)
            ->header('Cache-Control', 'no-store');
    }

    /** Expected client mistakes, not server faults: keep them out of the error log. */
    public function report(): bool { return true; }
}
