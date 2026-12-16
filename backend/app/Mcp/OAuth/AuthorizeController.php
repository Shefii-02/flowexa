<?php

namespace App\Mcp\OAuth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** GET /oauth/authorize — validates, then hands the user to the SPA consent page (which signs them in with its own JWT). */
class AuthorizeController extends Controller
{
    public function __invoke(Request $request, McpOAuthService $oauth): RedirectResponse|Response
    {
        $q = $request->query();
        try {
            $oauth->validateAuthorizeRequest($q);
        } catch (OAuthException $e) {
            if (! $e->redirectable) {
                // Never redirect to an unvalidated URI; never echo request input back.
                return response("Invalid authorization request: {$e->description}", 400)
                    ->header('Content-Type', 'text/plain; charset=UTF-8')->header('Cache-Control', 'no-store');
            }
            $params = ['error' => $e->error, 'error_description' => $e->description];
            if (is_string($q['state'] ?? null) && $q['state'] !== '') $params['state'] = $q['state'];
            return redirect()->away(self::appendQuery($q['redirect_uri'], $params));
        }

        return redirect()->away(rtrim((string) config('app.frontend_url'), '/') . '/connect/authorize?' . http_build_query($q));
    }

    public static function appendQuery(string $uri, array $params): string
    {
        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params);
    }
}
