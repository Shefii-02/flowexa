<?php

namespace App\Mcp\Registry;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Runs one portal API route as a user, THROUGH THE REAL ROUTER: route model binding and every route middleware (module gate, screen gate,
 * permission, plan limit, company active, validation) behave exactly as for the web app. Only the JWT login step is replaced, because
 * mcp.auth has already authenticated the connection. Nothing here knows about a specific screen.
 */
class PortalApi
{
    /** @return array{0:int,1:?array} [HTTP status, decoded JSON body (null when the route did not answer JSON)] */
    public static function call(User $user, string $method, string $path, array $data = [], array $files = []): array
    {
        $method = strtoupper($method);
        $router = app('router');
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        if ($files) {   // a file upload goes as an ordinary form post, like the portal's own upload
            $request = Request::create($path, $method, $data, [], $files, ['HTTP_ACCEPT' => 'application/json']);
        } else {
            $request = $method === 'GET'
                ? Request::create($path, 'GET', $data, [], [], $server)
                : Request::create($path, $method, [], [], [], $server, json_encode($data, JSON_UNESCAPED_UNICODE));
        }
        $request->setUserResolver(fn () => $user);

        $previousRequest = app('request');
        $previousUser = Auth::user();
        $previousAlias = $router->getMiddleware()['jwt.auth'] ?? null;
        $router->aliasMiddleware('jwt.auth', PassThroughAuth::class);
        Auth::setUser($user);
        app()->instance('request', $request);
        try {
            $response = $router->dispatchToRoute($request);
        } catch (HttpExceptionInterface $e) {   // no such route / method
            return [$e->getStatusCode(), ['message' => $e->getMessage() ?: 'Not found.']];
        } finally {
            app()->instance('request', $previousRequest);
            $previousAlias ? $router->aliasMiddleware('jwt.auth', $previousAlias) : null;
            $previousUser ? Auth::setUser($previousUser) : Auth::forgetGuards();
        }

        $body = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), is_array($body) ? $body : null];
    }
}
